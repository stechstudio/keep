<?php

use STS\Keep\Exceptions\InvalidProject;
use STS\Keep\Machine;
use STS\Keep\Project;

beforeEach(function () {
    $this->config = temporaryDirectory();
    putenv('XDG_CONFIG_HOME='.$this->config);
    $this->project = Project::find(projectDirectory());
});

afterEach(fn () => putenv('XDG_CONFIG_HOME'));

function writeLogins(string $config, string $json): void
{
    mkdir($config.'/keep');
    file_put_contents($config.'/keep/acme.json', $json);
}

it('falls back from the environment to its parent to the default login', function () {
    writeLogins($this->config, (string) json_encode(['logins' => [
        'default' => ['aws_profile' => 'acme-dev'],
        'production' => ['aws_profile' => 'acme-production'],
        'production-ca' => ['aws_profile' => 'acme-canada'],
    ]]));
    $machine = Machine::load('acme');

    expect($machine->profileFor($this->project->environment('local')))->toBe('acme-dev')
        ->and($machine->profileFor($this->project->environment('production-us')))->toBe('acme-production')
        ->and($machine->profileFor($this->project->environment('production-ca')))->toBe('acme-canada')
        ->and($machine->defaultProfile())->toBe('acme-dev');
});

it('reads where a SOPS key is', function () {
    writeLogins($this->config, (string) json_encode(['logins' => [
        'default' => ['key_file' => '~/keys/dev.txt'],
        'production' => ['key_command' => 'op read op://vault/key'],
    ]]));
    $machine = Machine::load('acme');

    expect($machine->loginFor($this->project->environment('local')))->toBe(['key_file' => '~/keys/dev.txt'])
        ->and($machine->loginFor($this->project->environment('production-us')))->toBe(['key_command' => 'op read op://vault/key'])
        ->and($machine->profileFor($this->project->environment('local')))->toBeNull();
});

it('uses no named login without a file', function () {
    $machine = Machine::load('acme');

    expect($machine->profileFor($this->project->environment('production')))->toBeNull()
        ->and($machine->defaultProfile())->toBeNull();
});

it('looks in the home folder by default', function () {
    putenv('XDG_CONFIG_HOME');

    expect(Machine::path('acme'))->toBe(getenv('HOME').'/.config/keep/acme.json');
});

it('says which file is broken', function (string $json) {
    writeLogins($this->config, $json);

    Machine::load('acme');
})->with(['{', '{"logins": "x"}', '{"logins": {"default": "acme-dev"}}', '{"logins": {"default": {"aws_profile": 5}}}', '{"logins": {"default": {"key": "AGE-SECRET-KEY-1"}}}', '{"logins": {"default": {}}}'])
    ->throws(InvalidProject::class, 'keep/acme.json');
