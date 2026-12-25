<?php

use STS\Keep\EnvironmentDefinition;
use STS\Keep\Exceptions\InvalidProject;
use STS\Keep\Exceptions\Locked;
use STS\Keep\Project;
use STS\Keep\Stores\Aws\Session;
use STS\Keep\Stores\AwsStoreFactory;
use STS\Keep\Stores\ParameterStore;
use STS\Keep\Tests\Support\FakeAws;

beforeEach(function () {
    $this->home = temporaryDirectory();
    $this->before = array_map(getenv(...), $names = ['AWS_CONFIG_FILE', 'AWS_SHARED_CREDENTIALS_FILE', 'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY']);
    $this->names = $names;
    putenv("AWS_CONFIG_FILE={$this->home}/config");
    putenv("AWS_SHARED_CREDENTIALS_FILE={$this->home}/credentials");
    // A named profile must win over keys that happen to be in the environment.
    putenv('AWS_ACCESS_KEY_ID=from-environment');
    putenv('AWS_SECRET_ACCESS_KEY=x');
});

afterEach(fn () => array_map(fn ($name, $value) => putenv($value === false ? $name : "{$name}={$value}"), $this->names, $this->before));

it('signs in with a named profile from either AWS file', function (string $file, string $content) {
    file_put_contents("{$this->home}/{$file}", $content);

    $credentials = (new Session('us-east-1', 'acme-production', null))->ssm()->getCredentials()->wait();

    expect($credentials->getAccessKeyId())->toBe('from-profile');
})->with([
    'keys in credentials' => ['credentials', "[acme-production]\naws_access_key_id=from-profile\naws_secret_access_key=x\n"],
    'keys in config' => ['config', "[profile acme-production]\naws_access_key_id=from-profile\naws_secret_access_key=x\n"],
    'a program in config' => ['config', "[profile acme-production]\ncredential_process=echo '{\"Version\":1,\"AccessKeyId\":\"from-profile\",\"SecretAccessKey\":\"x\"}'\n"],
]);

it('uses one login for every AWS service, so the checked account is the one it reads', function () {
    $session = new Session('us-east-1', null, null);
    $key = fn ($client) => $client->getCredentials()->wait()->getAccessKeyId();

    expect($key($session->ssm()))->toBe('from-environment');
    putenv('AWS_ACCESS_KEY_ID=someone-else');

    expect($key($session->ssm()))->toBe('from-environment')
        ->and($key($session->secretsManager()))->toBe('from-environment');
});

it('checks the account again when the login changes', function () {
    $aws = new FakeAws([['Account' => '111111111111'], ['Account' => '222222222222']]);
    $session = $aws->session(account: '111111111111');

    $session->verifyAccount();
    $session->verifyAccount();
    expect($aws->operations())->toBe(['GetCallerIdentity']);

    $aws->accessKey = 'another';
    expect(fn () => $session->verifyAccount())->toThrow(Locked::class, '222222222222');
});

it('suggests the right way to sign in', function (string $config, ?string $profile, string $says) {
    file_put_contents("{$this->home}/config", $config);

    expect((new Session('us-east-1', $profile, null))->howToSignIn())->toContain($says);
})->with([
    'single sign-on' => ["[profile p]\nsso_session=acme\n", 'p', 'aws sso login --profile p'],
    'older single sign-on' => ["[profile p]\nsso_start_url=https://acme.example\n", 'p', 'aws sso login --profile p'],
    'anything else' => ["[profile p]\nlogin_session=x\n", 'p', 'aws login --profile p'],
    'no profile' => ['', null, 'aws login'],
]);

it('still suggests a sign-in when the AWS config file is unusable', function () {
    mkdir("{$this->home}/config");

    expect((new Session('us-east-1', 'p', null))->howToSignIn())->toBe('Run: aws login --profile p');
});

it('picks the login for each environment from the personal file', function () {
    $previous = getenv('XDG_CONFIG_HOME');
    putenv("XDG_CONFIG_HOME={$this->home}");
    mkdir("{$this->home}/keep");
    file_put_contents("{$this->home}/keep/acme.json", json_encode(['logins' => [
        'default' => ['aws_profile' => 'acme-dev'],
        'production' => ['aws_profile' => 'acme-production'],
    ]]));

    $project = Project::find(projectDirectory());
    $factory = new AwsStoreFactory;
    $profile = fn (string $environment, bool $default = false) => $factory->session($project, $project->environment($environment), $default)->profile;

    expect($profile('local'))->toBe('acme-dev')
        ->and($profile('production-ca'))->toBe('acme-production')
        ->and($profile('production-ca', true))->toBe('acme-dev')
        ->and($factory->session($project, $project->environment('production-ca'))->region)->toBe('ca-central-1')
        ->and($factory->session($project, $project->environment('production')))->toBe($factory->session($project, $project->environment('production-us')))
        ->and($factory->make($project, $project->environment('local')))->toBeInstanceOf(ParameterStore::class);

    putenv($previous === false ? 'XDG_CONFIG_HOME' : "XDG_CONFIG_HOME={$previous}");
});

it('needs a region', function () {
    (new AwsStoreFactory)->session(Project::find(projectDirectory()), new EnvironmentDefinition('local'));
})->throws(InvalidProject::class, 'region');
