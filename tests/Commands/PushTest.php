<?php

use STS\Keep\Exceptions\InvalidProject;
use STS\Keep\Project;
use STS\Keep\Tests\Support\Console;
use STS\Keep\Tests\Support\FakeCloud;

beforeEach(function () {
    $this->cloud = new FakeCloud(['SAME' => 'same', 'CHANGED' => 'old-value', 'BY_HAND' => 'theirs']);
    $this->console = new Console(
        projectDirectory([
            'environments' => [
                'staging' => (object) [],
                'production' => ['protected' => true, 'cloud' => ['app' => 'acme', 'environment' => 'production']],
                'production-eu' => ['extends' => 'production'],
            ],
            'keys' => ['SAME' => (object) []],
        ]),
        cloud: $this->cloud->client(),
    );
    $this->store = $this->console->stores->store('production');
    $this->store->set('SAME', 'same');
    $this->store->set('CHANGED', 'new-value');
    $this->store->set('ADDED', "two\nlines");
});

afterEach(fn () => setVariable('LARAVEL_CLOUD_TOKEN', null));

describe('sending', function () {
    it('sends what is new or different and leaves the rest alone', function () {
        expect($this->console->run('push --env=production --yes'))->toBe(0)
            ->and($this->cloud->variables())->toBe(['SAME' => 'same', 'CHANGED' => 'new-value', 'BY_HAND' => 'theirs', 'ADDED' => "two\nlines"])
            ->and($this->cloud->changesSent())->toHaveCount(1)
            ->and($this->cloud->changesSent()[0]['body'])->toBe(['method' => 'set', 'variables' => [
                ['key' => 'CHANGED', 'value' => 'new-value'],
                ['key' => 'ADDED', 'value' => "two\nlines"],
            ]])
            ->and($this->console->out)->toBe("Add ADDED\nChange CHANGED\n")
            ->and($this->console->err)->toContain('BY_HAND')->toContain('--prune')->toContain('Deploy');
    });

    it('never prints a value', function () {
        $this->console->run('push --env=production --yes --prune');

        expect($this->console->out.$this->console->err)->not->toContain('new-value')->not->toContain('old-value')->not->toContain('theirs');
    });

    it('says exactly where the values go before it sends them', function () {
        $this->console->run('push --env=production --dry-run');

        expect($this->console->err)->toContain('Acme Shop (app-2)')->toContain('production (app-2-production)');
    });

    it('sends nothing on a dry run', function () {
        expect($this->console->run('push --env=production --dry-run'))->toBe(0)
            ->and($this->console->out)->toBe("Add ADDED\nChange CHANGED\n")
            ->and($this->cloud->changesSent())->toBe([]);
    });

    it('does nothing the second time', function () {
        $this->console->run('push --env=production --yes');

        expect($this->console->run('push --env=production'))->toBe(0)
            ->and($this->console->out)->toBe('')
            ->and($this->console->err)->toContain('already')
            ->and($this->cloud->changesSent())->toHaveCount(1);
    });

    it('never needs more room halfway than before or after', function () {
        $has = ['SHRINKS' => str_repeat('x', 14_000)];
        $this->cloud->change(['variables' => ['app-2-production' => $has]]);
        $this->store->set('SHRINKS', 'x');

        for ($i = 1000; $i < 2100; $i++) {
            $this->store->set("KEY_{$i}", 'value');
        }

        expect($this->console->run('push --env=production --yes'))->toBe(0)
            ->and($this->cloud->changesSent())->toHaveCount(2);

        foreach ($this->cloud->changesSent() as $change) {
            $has = array_column($change['body']['variables'], 'value', 'key') + $has;

            expect(strlen(implode('', array_keys($has)).implode('', $has)) + count($has))->toBeLessThan(25_000);
        }
    });

    it('sends blank values', function () {
        $this->store->set('BLANK', '');

        expect($this->console->run('push --env=production --yes'))->toBe(0)
            ->and($this->cloud->variables()['BLANK'])->toBe('');
    });
});

describe('asking first', function () {
    it('asks before it changes a protected environment', function () {
        expect($this->console->run('push --env=production'))->toBe(1)
            ->and($this->console->err)->toContain('--yes')
            ->and($this->cloud->changesSent())->toBe([])
            ->and($this->console->run('push --env=production', keys: [...str_split('production'), "\n"]))->toBe(0)
            ->and($this->cloud->changesSent())->toHaveCount(1);
    });

    it('removes what only Cloud has when told to, after asking', function () {
        expect($this->console->run('push --env=production --prune'))->toBe(1)
            ->and($this->console->out)->toContain('Remove BY_HAND')
            ->and($this->cloud->changesSent())->toBe([])
            ->and($this->console->run('push --env=production --prune --yes'))->toBe(0)
            ->and($this->cloud->variables())->not->toHaveKey('BY_HAND')->toHaveKey('ADDED');
    });

    it('asks before it removes something even when the environment is not protected', function () {
        $data = projectData(['environments' => ['staging' => ['cloud' => ['app' => 'Acme Shop', 'environment' => 'production']]]]);
        file_put_contents($this->console->directory.'/keep.json', json_encode($data));

        expect($this->console->run('push --env=staging --prune'))->toBe(1)
            ->and($this->console->err)->toContain('--yes')
            ->and($this->console->run('push --env=staging'))->toBe(0)
            ->and($this->console->err)->toContain('BY_HAND');
    });
});

describe('stopping', function () {
    afterEach(function () {
        expect($this->cloud->changesSent())->toBe([]);
    });

    it('refuses to guess between two environments with the same name', function () {
        $app = FakeCloud::app('app-2', 'Acme Shop', 'acme');
        $app['environments'][0]['slug'] = 'production';
        $this->cloud->change(['organizations' => ['good-token' => [$app]]]);

        expect($this->console->run('push --env=production --yes'))->toBe(1)
            ->and($this->console->err)->toContain('app-2-main')->toContain('app-2-production');
    });

    it('stops when a required key has no value', function () {
        $this->store->delete('SAME');

        expect($this->console->run('push --env=production --yes'))->toBe(1)
            ->and($this->console->err)->toContain('SAME');
    });

    it('never takes an ID for a name, or a name for an ID', function (array $cloud, string $says) {
        // Anyone can choose a slug that looks like the ID of another app or environment.
        $lookalike = FakeCloud::app('app-2', 'Acme Shop', 'app-9');
        $lookalike['environments'][1]['slug'] = 'env-9';
        $this->cloud->change(['organizations' => ['good-token' => [$lookalike]]]);
        file_put_contents($this->console->directory.'/keep.json', json_encode(projectData(['environments' => ['staging' => ['cloud' => $cloud]]])));

        expect($this->console->run('push --env=staging --yes'))->toBe(1)
            ->and($this->console->err)->toContain($says);
    })->with([
        'the ID of an app nobody can see' => [['app_id' => 'app-9', 'environment' => 'main'], 'app-9'],
        'the ID of an environment that is gone' => [['app_id' => 'app-2', 'environment_id' => 'env-9'], 'env-9'],
        'an ID where a name belongs' => [['app' => 'app-2', 'environment' => 'main'], 'app_id'],
        'an ID where the name of an environment belongs' => [['app_id' => 'app-2', 'environment' => 'app-2-main'], 'environment_id'],
    ]);

    it('stops when it would not fit', function () {
        $this->store->set('BIG', str_repeat('x', 24_990));

        expect($this->console->run('push --env=production --yes --prune'))->toBe(1)
            ->and($this->console->err)->toContain('25,000')->not->toContain('first');
    });

    it('stops when it would only fit after removing something, because adding comes first', function (string $options) {
        $this->cloud->change(['variables' => ['app-2-production' => ['BY_HAND' => str_repeat('x', 13_000)]]]);
        $this->store->set('BIG', str_repeat('y', 13_000));

        expect($this->console->run("push --env=production --yes {$options}"))->toBe(1)
            ->and($this->console->err)->toContain('25,000')->toContain('BY_HAND')->toContain('first');
    })->with(['', '--prune']);

    it('explains how to connect an environment, and does not inherit the connection', function () {
        expect($this->console->run('push --env=production-eu --yes'))->toBe(1)
            ->and($this->console->err)->toContain('"cloud"')->toContain('production-eu');
    });

    it('explains how to sign in', function () {
        setVariable('LARAVEL_CLOUD_TOKEN', null);

        expect($this->console->run('push --env=production --yes'))->toBe(1)
            ->and($this->console->err)->toContain('LARAVEL_CLOUD_TOKEN')->toContain('cloud auth');
    });

    it('says when the token is refused', function () {
        setVariable('LARAVEL_CLOUD_TOKEN', 'stale-token');

        expect($this->console->run('push --env=production --yes'))->toBe(1)
            ->and($this->console->err)->toContain('refused')->not->toContain('stale-token');
    });

    it('names what it could not find', function (array $cloud, string $says) {
        file_put_contents($this->console->directory.'/keep.json', json_encode(projectData(['environments' => ['staging' => ['cloud' => $cloud]]])));

        expect($this->console->run('push --env=staging'))->toBe(1)
            ->and($this->console->err)->toContain($says);
    })->with([
        'the app' => [['app' => 'nope', 'environment' => 'production'], '[nope]'],
        'the environment' => [['app' => 'acme', 'environment' => 'nope'], 'main (app-2-main), production (app-2-production)'],
    ]);

    it('says what went wrong at the other end', function (int $status, array|string $body, string $says, array $headers = []) {
        $this->cloud->answer('GET /api/applications', $status, $body, ...$headers);

        expect($this->console->run('push --env=production --yes'))->toBe(1)
            ->and($this->console->err)->toContain($says);
    })->with([
        'too many requests' => [429, [], '30 seconds', ['Retry-After: 30']],
        'an outage' => [503, '<html>', '503'],
        'something else than JSON' => [200, '<html>', 'expect'],
        'a redirect' => [302, [], '302', ['Location: http://127.0.0.1:1/']],
        'a next page somewhere else' => [200, ['data' => [], 'links' => ['next' => 'https://example.com/api/applications']], 'expect'],
    ]);

    it('says when it cannot connect', function () {
        $console = new Console($this->console->directory, $this->console->stores);

        expect($console->run('push --env=production --yes'))->toBe(1)
            ->and($console->err)->toContain("Couldn't reach Laravel Cloud");
    });
});

describe('checking', function () {
    it('names the keys Cloud stored differently', function () {
        $this->store->set('PADDED', ' padded ');
        $this->cloud->change(['trims' => true]);

        expect($this->console->run('push --env=production --yes'))->toBe(1)
            ->and($this->console->err)->toContain('PADDED')->not->toContain('ADDED,')->not->toContain('padded ');
    });

    it('removes nothing until the new values arrived intact', function () {
        $this->store->set('PADDED', ' padded ');
        $this->cloud->change(['trims' => true]);

        expect($this->console->run('push --env=production --yes --prune'))->toBe(1)
            ->and($this->console->err)->toContain('PADDED')
            ->and($this->cloud->variables())->toHaveKey('BY_HAND');
    });

    it('notices when Cloud loses something it was not told to remove', function (?string $now) {
        $this->cloud->change(['spoils' => ['BY_HAND' => $now]]);

        expect($this->console->run('push --env=production --yes'))->toBe(1)
            ->and($this->console->err)->toContain('no longer has the same value for: BY_HAND')->not->toContain('theirs');
    })->with(['gone' => [null], 'changed' => ['spoiled']]);

    it('does not take a missing value for a blank one', function () {
        $this->store->set('SAME', '');
        $this->cloud->answer('GET /api/environments/app-2-production', 200, ['data' => ['attributes' => ['environment_variables' => [['key' => 'SAME']]]]]);

        expect($this->console->run('push --env=production --yes'))->toBe(1)
            ->and($this->console->err)->toContain('expect');
    });

    it('does not guess when Cloud names a key twice', function () {
        $this->cloud->answer('GET /api/environments/app-2-production', 200, ['data' => ['attributes' => ['environment_variables' => [
            ['key' => 'SAME', 'value' => 'other'], ['key' => 'SAME', 'value' => 'same'],
        ]]]]);

        expect($this->console->run('push --env=production --yes'))->toBe(1)
            ->and($this->console->err)->toContain('expect')
            ->and($this->cloud->changesSent())->toBe([]);
    });

    it('names the keys Cloud was told to remove but still has', function () {
        $this->cloud->change(['keeps' => true]);

        expect($this->console->run('push --env=production --yes --prune'))->toBe(1)
            ->and($this->console->err)->toContain('still has: BY_HAND')->not->toContain('theirs');
    });

    it('names the keys Cloud refuses, without its message', function () {
        $this->cloud->answer('POST /api/environments/app-2-production/variables', 422, [
            'message' => 'new-value is bad', 'errors' => ['variables.0.value' => ['new-value is bad']],
        ]);

        expect($this->console->run('push --env=production --yes'))->toBe(1)
            ->and($this->console->err)->toContain('CHANGED')->not->toContain('ADDED')->not->toContain('new-value');
    });
});

describe('the login', function () {
    beforeEach(function () {
        setVariable('LARAVEL_CLOUD_TOKEN', null);
        $this->file = getenv('HOME').'/.config/cloud/config.json';
        @mkdir(dirname($this->file), recursive: true);
        $this->login = fn (string ...$tokens) => file_put_contents($this->file, json_encode(['api_tokens' => $tokens]));
    });

    afterEach(fn () => unlink($this->file));

    it('uses the one from the cloud program that can see the app', function () {
        ($this->login)('other-token', 'good-token');

        expect($this->console->run('push --env=production --yes'))->toBe(0)
            ->and($this->cloud->changesSent()[0]['token'])->toBe('good-token');
    });

    it('does not trust a name while one login is refused, because that one may see another app with it', function () {
        ($this->login)('good-token', 'stale-token');

        expect($this->console->run('push --env=production --yes'))->toBe(1)
            ->and($this->console->err)->toContain('cloud auth')->toContain('app_id')->not->toContain('-token')
            ->and($this->cloud->changesSent())->toBe([]);
    });

    it('trusts an ID even when another login is refused', function () {
        ($this->login)('stale-token', 'good-token');
        file_put_contents($this->console->directory.'/keep.json', json_encode(projectData(['environments' => ['production' => ['cloud' => ['app_id' => 'app-2', 'environment_id' => 'app-2-production']]]])));

        expect($this->console->run('push --env=production --yes'))->toBe(0)
            ->and($this->cloud->changesSent()[0]['token'])->toBe('good-token');
    });

    it('asks which app when two organizations have one with that name', function () {
        ($this->login)('good-token', 'second-token');
        $this->cloud->change(['organizations' => [
            'good-token' => [FakeCloud::app('app-2', 'Acme Shop', 'acme')],
            'second-token' => [FakeCloud::app('app-9', 'Acme', 'acme')],
        ]]);

        expect($this->console->run('push --env=production --yes'))->toBe(1)
            ->and($this->console->err)->toContain('app-2')->toContain('app-9')
            ->and($this->cloud->changesSent())->toBe([]);
    });

    it('accepts two logins that see the same app', function () {
        ($this->login)('good-token', 'second-token');
        $this->cloud->change(['organizations' => [
            'good-token' => [FakeCloud::app('app-2', 'Acme Shop', 'acme')],
            'second-token' => [FakeCloud::app('app-2', 'Acme Shop', 'acme')],
        ]]);

        expect($this->console->run('push --env=production --yes'))->toBe(0);
    });

    it('explains a file it cannot read', function () {
        file_put_contents($this->file, '{"api_tokens": "x"}');

        expect($this->console->run('push --env=production --yes'))->toBe(1)
            ->and($this->console->err)->toContain('cloud/config.json');
    });
});

it('checks the settings in keep.json', function (mixed $cloud) {
    Project::find(projectDirectory(['environments' => ['local' => ['cloud' => $cloud]]]));
})->with([
    'text' => ['acme'],
    'no environment' => [['app' => 'acme']],
    'a number' => [['app' => 'acme', 'environment' => 5]],
    'a name and an ID' => [['app' => 'acme', 'app_id' => 'app-2', 'environment' => 'production']],
    'two environments' => [['app' => 'acme', 'environment' => 'production', 'environment_id' => 'env-2']],
    'a blank ID' => [['app' => 'acme', 'environment_id' => '']],
])->throws(InvalidProject::class, 'cloud');
