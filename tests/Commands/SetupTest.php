<?php

use STS\Keep\Exceptions\LoginExpired;
use STS\Keep\Tests\Support\Console;

describe('init', function () {
    beforeEach(function () {
        $this->directory = temporaryDirectory().'/Acme Shop';
        mkdir($this->directory);
        file_put_contents($this->directory.'/composer.json', '{"name": "laravel/laravel"}');
        $this->console = new Console($this->directory);
        $this->data = fn () => json_decode(file_get_contents($this->directory.'/keep.json'), true);
    });

    afterEach(fn () => putenv('AWS_REGION'));

    it('works from options alone', function () {
        $this->console->stores->account = '123456789012';

        expect($this->console->run('init --app=acme --store=aws-ssm --region=us-east-1'))->toBe(0)
            ->and(($this->data)())->toBe([
                'app' => 'acme',
                'store' => 'aws-ssm',
                'region' => 'us-east-1',
                'account' => '123456789012',
                'environments' => ['local' => [], 'staging' => [], 'production' => ['protected' => true]],
                'keys' => [],
            ])
            ->and($this->console->err)->toContain('access:template')->not->toContain('composer require');
    });

    it('says what is missing when nobody can answer', function (string $options, string $says) {
        expect($this->console->run("init {$options}"))->toBe(1)
            ->and($this->console->err)->toContain($says)
            ->and(is_file($this->directory.'/keep.json'))->toBeFalse();
    })->with([
        ['--store=aws-ssm --region=us-east-1', '--app'],
        ['--app=acme --region=us-east-1', '--store'],
        ['--app=acme --store=aws-ssm', '--region'],
        ['--app=acme --store=vault --region=us-east-1', 'aws-secrets-manager'],
        ['--app=aws-thing --store=aws-ssm --region=us-east-1', 'aws-thing'],
        ['--app=acme --store=aws-ssm --region=us-east-1 --environments=Prod!', 'Prod!'],
    ]);

    it('suggests the folder name and never the one in composer.json', function () {
        putenv('AWS_REGION=eu-west-1');

        expect($this->console->run('init', keys: ["\n", "\n", "\n", "\n"]))->toBe(0)
            ->and(($this->data)()['app'])->toBe('acme-shop')
            ->and(($this->data)()['store'])->toBe('aws-ssm')
            ->and(($this->data)()['region'])->toBe('eu-west-1');
    });

    it('leaves the account out when nobody is signed in, and says so', function () {
        expect($this->console->run('init --app=acme --store=aws-ssm --region=us-east-1 --environments=local,production-us'))->toBe(0)
            ->and(($this->data)())->not->toHaveKey('account')
            ->and(($this->data)()['environments'])->toBe(['local' => [], 'production-us' => ['protected' => true]])
            ->and($this->console->err)->toContain('account');
    });

    it('states what Secrets Manager costs and how to install the AWS SDK', function () {
        $this->console->stores->needs = 'composer require aws/aws-sdk-php';

        expect($this->console->run('init --app=acme --store=aws-secrets-manager --region=us-east-1'))->toBe(0)
            ->and($this->console->err)->toContain('$0.40')->toContain('composer require aws/aws-sdk-php');
    });

    it('does not overwrite a project', function () {
        file_put_contents($this->directory.'/keep.json', '{}');

        expect($this->console->run('init --app=acme --store=aws-ssm --region=us-east-1'))->toBe(1)
            ->and(file_get_contents($this->directory.'/keep.json'))->toBe('{}');
    });
});

describe('doctor', function () {
    beforeEach(function () {
        $this->console = new Console(projectDirectory());
    });

    it('shows what this machine can open', function () {
        expect($this->console->run('doctor'))->toBe(0)
            ->and($this->console->out)->toContain('production-ca')->toContain('open');
    });

    it('shows them all even when KEEP_ENV names one', function () {
        setVariable('KEEP_ENV', 'local');

        try {
            $this->console->run('doctor');
        } finally {
            setVariable('KEEP_ENV', null);
        }

        expect($this->console->out)->toContain('production-ca');
    });

    it('shows how to fix what it cannot open', function () {
        $this->console->stores->store('staging')->locked = true;
        $this->console->stores->store('production')->failure = new LoginExpired('Run: aws login --profile x');

        expect($this->console->run('doctor --json'))->toBe(1)
            ->and(json_decode($this->console->out, true))->toBe([
                'local' => ['access' => 'open'],
                'staging' => ['access' => 'locked', 'reason' => "This login can't open it."],
                'production' => ['access' => 'signed out', 'reason' => 'Run: aws login --profile x'],
                'production-us' => ['access' => 'open'],
                'production-ca' => ['access' => 'open'],
            ])
            ->and($this->console->run('doctor'))->toBe(1)
            ->and($this->console->err)->toContain('aws login --profile x')
            ->and($this->console->run('doctor --env=local'))->toBe(0);
    });
});

describe('access:template', function () {
    it('prints one template for each region', function () {
        $console = new Console(projectDirectory());

        expect($console->run('access:template'))->toBe(1)
            ->and($console->err)->toContain('--region=us-east-1')->toContain('--region=ca-central-1')
            ->and($console->run('access:template --region=ca-central-1'))->toBe(0)
            ->and($console->out)->toContain('keep-acme-production-ca-read')->not->toContain('keep-acme-production-us-read')
            ->and($console->err)->toContain('aws cloudformation deploy')->toContain('CAPABILITY_NAMED_IAM')
            ->and($console->run('access:template --region=eu-west-1'))->toBe(1);
    });

    it('does not ask when there is only one', function () {
        $console = new Console(projectDirectory(['environments' => ['local' => (object) []]]));

        expect($console->run('access:template'))->toBe(0)
            ->and(json_decode($console->out, true))->toHaveKey('Resources');
    });
});
