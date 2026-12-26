<?php

use STS\Keep\EnvironmentDefinition;
use STS\Keep\Exceptions\LoginExpired;
use STS\Keep\Keep;
use STS\Keep\Project;
use STS\Keep\Stores\Store;
use STS\Keep\Stores\StoreFactory;
use STS\Keep\Tests\Support\Console;
use STS\Keep\Tests\Support\FakeCloud;
use STS\Keep\Ui\Request;
use STS\Keep\Ui\Site;

beforeEach(function () {
    $this->console = new Console(projectDirectory([
        'environments' => [
            'staging' => (object) [],
            'production' => ['protected' => true, 'deployable' => false],
            'production-us' => ['extends' => 'production'],
        ],
        'keys' => ['API_KEY' => (object) [], 'APP_URL' => ['plain' => true], 'DEBUG_TOKEN' => ['optional' => true]],
    ]));
    $this->store = fn (string $environment) => $this->console->stores->store($environment);
    $this->log = [];
    $this->site = new Site($this->console->keep(), 'the-token', '127.0.0.1:4000', function (string $line) {
        $this->log[] = $line;
    });

    $this->request = fn (string $method, string $path, array $headers = [], string $body = '') => $this->site->handle(
        new Request($method, $path, $headers + ['host' => '127.0.0.1:4000'], $body)
    );

    $this->ask = function (string $action, array $data = []) {
        $response = ($this->request)('POST', "/api/{$action}", ['x-keep-token' => 'the-token', 'content-type' => 'application/json'], json_encode((object) $data));

        return [$response->status, json_decode($response->body, true)];
    };

    $this->was = fn (string $key, string $environment) => ($this->ask)('open', ['key' => $key, 'environment' => $environment])[1]['was'];

    // What the page sends to restore a version, counted from the newest.
    $this->marks = function (string $key, string $environment, int $version) {
        $opened = ($this->ask)('open', ['key' => $key, 'environment' => $environment])[1];

        return ['was' => $opened['was'], 'mark' => $opened['versions'][$version]['mark']];
    };

    // What the page sends to delete a key everywhere.
    $this->everywhere = fn (string $key) => ['key' => $key, 'confirm' => $key, 'was' => ($this->ask)('holders', ['key' => $key])[1]['was']];
});

describe('who gets an answer', function () {
    it('serves the page to anyone who can reach it, because it holds no secrets', function (string $path, string $type) {
        $response = ($this->request)('GET', $path);

        expect($response->status)->toBe(200)
            ->and($response->type)->toStartWith($type)
            ->and($response->toBytes())->toContain("default-src 'none'", 'Cache-Control: no-store', "frame-ancestors 'none'");
    })->with([
        ['/', 'text/html'],
        ['/app.css', 'text/css'],
        ['/app.js', 'text/javascript'],
        ['/lib.js', 'text/javascript'],
        ['/panel.js', 'text/javascript'],
        ['/icon.svg', 'image/svg+xml'],
    ]);

    it('has nothing else', function (string $path) {
        expect(($this->request)('GET', $path)->status)->toBe(404);
    })->with(['/keep.json', '/../keep.json', '/index.html/', '/app.php']);

    it('refuses another host, so a website cannot reach it through DNS', function (string $path) {
        expect(($this->request)('GET', $path, ['host' => 'evil.example:4000'])->status)->toBe(403);
    })->with(['/', '/api/overview']);

    it('refuses to act without the token', function (array $headers) {
        ($this->store)('staging')->set('API_KEY', 'sk-123');

        $response = ($this->request)('POST', '/api/reveal', $headers + ['content-type' => 'application/json'], '{"key":"API_KEY","environment":"staging"}');

        expect($response->status)->toBe(401)
            ->and($response->body)->not->toContain('sk-123');
    })->with([[[]], [['x-keep-token' => '']], [['x-keep-token' => 'the-toke']], [['authorization' => 'the-token']]]);

    it('proves that it is still the same Keep, so the page never sends a value to another program', function () {
        $nonce = '0b8f3c1e-7f0a-4a53-9d53-0a5a3b1f7c11';
        $response = ($this->request)('GET', '/hello', ['x-keep-nonce' => $nonce]);

        expect($response->status)->toBe(200)
            ->and($response->body)->toBe(hash_hmac('sha256', "keep-ui:{$nonce}", 'the-token'));
    });

    it('proves nothing about any other text', function (array $headers) {
        expect(($this->request)('GET', '/hello', $headers)->status)->toBe(400);
    })->with([[[]], [['x-keep-nonce' => 'anything']], [['x-keep-nonce' => "0b8f3c1e-7f0a-4a53-9d53-0a5a3b1f7c11\n"]]]);

    it('stops when keep.json becomes another project', function (array $change) {
        ($this->store)('staging')->set('API_KEY', 'sk-123');
        file_put_contents($this->console->directory.'/keep.json', json_encode(projectData($change)));

        [$status, $answer] = ($this->ask)('reveal', ['key' => 'API_KEY', 'environment' => 'staging']);

        expect($status)->toBe(409)
            ->and($answer['message'])->toContain('another project')
            ->and($answer)->not->toHaveKey('value');
    })->with([[['app' => 'other']], [['store' => 'aws-secrets-manager']]]);

    it('stops when an environment moves to another place, because the page was opened for the old one', function (array $settings) {
        file_put_contents($this->console->directory.'/keep.json', json_encode(projectData(['environments' => [
            'staging' => $settings,
            'production' => ['protected' => true, 'deployable' => false],
            'production-us' => ['extends' => 'production'],
        ]])));

        [$status, $answer] = ($this->ask)('set', ['key' => 'API_KEY', 'environment' => 'staging', 'value' => 'x', 'confirm' => 'staging', 'was' => 'none']);

        expect($status)->toBe(409)
            ->and($answer['message'])->toContain('[staging]', 'keep ui')
            ->and(($this->store)('staging')->read())->toBe([]);
    })->with([
        'another region' => [['region' => 'eu-west-1']],
        'another account' => [['account' => '999999999999']],
        'another parent' => [['extends' => 'production']],
    ]);

    it('keeps working when someone adds or removes an environment, or protects one', function () {
        file_put_contents($this->console->directory.'/keep.json', json_encode(projectData(['environments' => [
            'staging' => ['protected' => true],
            'new' => (object) [],
        ]])));

        expect(array_column(($this->ask)('overview')[1]['environments'], 'protected', 'name'))->toBe(['staging' => true, 'new' => false]);
    });

    it('stops when an environment moves that was added after the page was opened', function () {
        $with = fn (array $settings) => file_put_contents($this->console->directory.'/keep.json', json_encode(projectData(['environments' => ['staging' => (object) [], 'new' => (object) $settings]])));
        $with([]);
        $was = ($this->was)('API_KEY', 'new');
        $with(['region' => 'eu-west-1']);

        [$status, $answer] = ($this->ask)('set', ['key' => 'API_KEY', 'environment' => 'new', 'value' => 'x', 'was' => $was]);

        expect($status)->toBe(409)
            ->and($answer['message'])->toContain('[new]', 'keep ui')
            ->and(($this->store)('new')->read())->toBe([]);
    });

    it('only acts on a POST that sends JSON', function (string $method, string $type, string $body, int $status) {
        $response = ($this->request)($method, '/api/overview', ['x-keep-token' => 'the-token', 'content-type' => $type], $body);

        expect($response->status)->toBe($status);
    })->with([
        ['GET', 'application/json', '', 405],
        ['POST', 'text/plain', '{}', 400],
        ['POST', 'application/json', '{', 400],
        ['POST', 'application/json', '[1]', 400],
    ]);

    it('refuses an action it does not know', function () {
        expect(($this->ask)('explode')[0])->toBe(404);
    });

    it('refuses a request with a missing or wrong field', function (array $data) {
        expect(($this->ask)('reveal', $data)[0])->toBe(400);
    })->with([[[]], [['key' => 'API_KEY']], [['key' => ['API_KEY'], 'environment' => 'staging']]]);
});

describe('the overview', function () {
    it('lists environments, keys and states, but no values', function () {
        ($this->store)('staging')->set('API_KEY', 'sk-staging');
        ($this->store)('staging')->set('EXTRA', 'sk-extra');
        ($this->store)('production')->set('API_KEY', 'sk-production');
        ($this->store)('staging')->set('APP_URL', 'https://staging.example');

        [$status, $overview] = ($this->ask)('overview');

        expect($status)->toBe(200)
            ->and($overview['app'])->toBe('acme')
            ->and($overview['environments'][1])->toBe(['name' => 'production', 'parent' => null, 'protected' => true, 'deployable' => false, 'locked' => null])
            ->and($overview['environments'][2]['parent'])->toBe('production')
            ->and($overview['keys'][0])->toBe([
                'name' => 'API_KEY', 'listed' => true, 'plain' => false, 'optional' => false, 'only' => [],
                'states' => ['staging' => 'set', 'production' => 'set', 'production-us' => 'inherited'],
            ])
            ->and($overview['keys'][1]['states']['production-us'])->toBe('missing')
            ->and(array_column($overview['keys'], 'listed', 'name'))->toBe(['API_KEY' => true, 'APP_URL' => true, 'DEBUG_TOKEN' => true, 'EXTRA' => false])
            ->and(json_encode($overview))->not->toContain('sk-', 'staging.example');
    });

    it('says why an environment is locked', function () {
        ($this->store)('production')->locked = true;

        [, $overview] = ($this->ask)('overview');

        expect($overview['environments'][1]['locked'])->toBe("This login can't open it.")
            ->and($overview['keys'][0]['states'])->toBe(['staging' => 'missing', 'production' => 'locked', 'production-us' => 'locked']);
    });

    it('notices a change to keep.json', function () {
        ($this->ask)('overview');
        $this->console->run('set NEW_ONE --env=staging', 'value');

        expect(array_column(($this->ask)('overview')[1]['keys'], 'name'))->toContain('NEW_ONE');
    });
});

describe('looking at one value', function () {
    it('opens a key without sending its value', function () {
        ($this->store)('staging')->set('API_KEY', 'sk-first');
        ($this->store)('staging')->set('API_KEY', 'sk-second');

        [$status, $opened] = ($this->ask)('open', ['key' => 'API_KEY', 'environment' => 'staging']);

        expect($status)->toBe(200)
            ->and(array_column($opened['versions'], 'id'))->toBe(['2', '1'])
            ->and($opened['versions'][0]['changed_by'])->toBe('tester')
            ->and($opened['versions'][0]['readable'])->toBeTrue()
            ->and($opened['delete_warning'])->toBe('Gone for good.')
            ->and(json_encode($opened))->not->toContain('sk-');
    });

    it('opens a key that has no value of its own', function () {
        expect(($this->ask)('open', ['key' => 'API_KEY', 'environment' => 'staging']))->toMatchArray([0 => 200])
            ->and(($this->ask)('open', ['key' => 'API_KEY', 'environment' => 'staging'])[1]['versions'])->toBe([]);
    });

    it('says where the value is now, because the table may be out of date', function () {
        $state = fn (string $key) => ($this->ask)('open', ['key' => $key, 'environment' => 'production-us'])[1]['state'];
        ($this->store)('production')->set('API_KEY', 'shared');
        ($this->store)('production-us')->set('APP_URL', 'own');

        expect([$state('API_KEY'), $state('APP_URL'), $state('DEBUG_TOKEN')])->toBe(['inherited', 'set', 'none']);

        ($this->store)('production')->locked = true;

        expect([$state('API_KEY'), $state('APP_URL')])->toBe(['locked', 'set']);
    });

    it('reveals the value, or where it comes from', function () {
        ($this->store)('staging')->set('API_KEY', 'sk-staging');
        ($this->store)('production')->set('API_KEY', 'sk-production');

        expect(($this->ask)('reveal', ['key' => 'API_KEY', 'environment' => 'staging'])[1])->toBe(['value' => 'sk-staging', 'from' => 'staging'])
            ->and(($this->ask)('reveal', ['key' => 'API_KEY', 'environment' => 'production-us', 'confirm' => 'production-us'])[1])
            ->toBe(['value' => 'sk-production', 'from' => 'production']);
    });

    it('reveals an earlier value', function () {
        ($this->store)('staging')->set('API_KEY', 'sk-first');
        ($this->store)('staging')->set('API_KEY', 'sk-second');

        expect(($this->ask)('reveal', ['key' => 'API_KEY', 'environment' => 'staging', 'version' => '1'])[1]['value'])->toBe('sk-first')
            ->and(($this->ask)('reveal', ['key' => 'API_KEY', 'environment' => 'staging', 'version' => '9'])[0])->toBe(422);
    });
});

describe('changing a value', function () {
    it('sets a value', function () {
        [$status, $done] = ($this->ask)('set', ['key' => 'API_KEY', 'environment' => 'staging', 'value' => "line one\nline two ✓", 'was' => ($this->was)('API_KEY', 'staging')]);

        expect([$status, $done])->toBe([200, ['note' => null, 'project_changed' => false]])
            ->and(($this->store)('staging')->read()['API_KEY'])->toBe("line one\nline two ✓")
            ->and($this->log)->toBe(['Set [API_KEY] in [staging].']);
    });

    it('adds a new key with its rule', function () {
        [$status, $done] = ($this->ask)('set', [
            'key' => 'NEW_URL', 'environment' => 'staging', 'value' => 'x', 'was' => ($this->was)('NEW_URL', 'staging'),
            'rule' => ['plain' => true, 'optional' => false, 'only' => ['staging']],
        ]);

        expect([$status, $done['project_changed']])->toBe([200, true])
            ->and($this->console->project()->keys()['NEW_URL']->toArray())->toBe(['plain' => true, 'only' => ['staging']]);
    });

    it('does not add a key that someone else added in the meantime, because their settings may show the value', function () {
        $was = ($this->was)('API_TOKEN', 'staging');
        $this->console->run('set API_TOKEN --env=production --plain --yes', 'theirs');

        [$status, $answer] = ($this->ask)('set', [
            'key' => 'API_TOKEN', 'environment' => 'staging', 'value' => 'mine', 'was' => $was, 'rule' => ['plain' => false],
        ]);

        expect([$status, $answer['reason']])->toBe([409, 'changed'])
            ->and($answer['message'])->toContain('API_TOKEN')
            ->and(($this->store)('staging')->read())->toBe([])
            ->and($this->log)->toBe([]);
    });

    it('does not save a value where commands would show it, unless the page knew that', function (string $action, array $data) {
        ($this->store)('staging')->set('API_KEY', 'old');
        ($this->store)('staging')->set('API_KEY', 'current');
        $data += ['key' => 'API_KEY', 'environment' => 'staging'];
        $opened = ($this->ask)('open', $data)[1];
        $data += ['was' => $opened['was'], 'mark' => $opened['versions'][1]['mark']];
        ($this->ask)('rule', ['key' => 'API_KEY', 'plain' => true, 'was' => ['plain' => false]]);

        [$status, $answer] = ($this->ask)($action, $data + ['plain' => $opened['plain']]);

        expect([$opened['plain'], $status, $answer['reason']])->toBe([false, 409, 'changed'])
            ->and($answer['message'])->toContain('[API_KEY]', "isn't a secret")
            ->and(($this->store)('staging')->read())->toBe(['API_KEY' => 'current'])
            ->and(($this->ask)('open', $data)[1]['plain'])->toBeTrue()
            ->and(($this->ask)($action, $data + ['plain' => true])[0])->toBe(200);
    })->with([
        ['set', ['value' => 'new']],
        ['restore', ['version' => '1']],
    ]);

    it('does not replace a value that is already there with a new key of the same name', function () {
        ($this->store)('staging')->set('API_KEY', 'theirs');

        [$status, $answer] = ($this->ask)('set', ['key' => 'API_KEY', 'environment' => 'staging', 'value' => 'mine', 'was' => ($this->was)('OTHER', 'staging')]);

        expect([$status, $answer['reason']])->toBe([409, 'changed'])
            ->and(($this->store)('staging')->read()['API_KEY'])->toBe('theirs');
    });

    it('stops when someone else changed the value in the meantime', function (string $action, array $data) {
        ($this->store)('staging')->set('API_KEY', 'old');
        ($this->store)('staging')->set('API_KEY', 'mine');
        $marks = ($this->marks)('API_KEY', 'staging', 1);
        ($this->store)('staging')->set('API_KEY', 'theirs');

        [$status, $answer] = ($this->ask)($action, $data + ['key' => 'API_KEY', 'environment' => 'staging', ...$marks]);

        expect([$status, $answer['reason']])->toBe([409, 'changed'])
            ->and($answer['message'])->not->toContain('theirs')
            ->and(($this->store)('staging')->read()['API_KEY'])->toBe('theirs')
            ->and($this->log)->toBe([]);
    })->with([
        ['set', ['value' => 'new']],
        ['delete', []],
        ['restore', ['version' => '1']],
    ]);

    it('lets nobody else in this project save between the check and the change', function (string $action, array $data) {
        ($this->store)('staging')->set('API_KEY', 'old');
        ($this->store)('staging')->set('API_KEY', 'mine');
        $marks = ($this->marks)('API_KEY', 'staging', 1);
        $free = [];
        ($this->store)('staging')->onUse = function () use (&$free) {
            $folder = fopen($this->console->directory, 'r');
            $free[] = flock($folder, LOCK_EX | LOCK_NB);
            fclose($folder);
        };

        expect(($this->ask)($action, $data + ['key' => 'API_KEY', 'environment' => 'staging', ...$marks])[0])->toBe(200)
            ->and($free)->not->toBeEmpty()->not->toContain(true);
    })->with([
        ['set', ['value' => 'new']],
        ['delete', []],
        ['restore', ['version' => '1']],
    ]);

    it('stops when the shared value changed that this environment uses', function () {
        ($this->store)('production')->set('API_KEY', 'old');
        $was = ($this->was)('API_KEY', 'production-us');
        ($this->store)('production')->set('API_KEY', 'theirs');
        $data = ['key' => 'API_KEY', 'environment' => 'production-us', 'value' => 'mine', 'confirm' => 'production-us'];

        expect(($this->ask)('set', $data + ['was' => $was])[0])->toBe(409)
            ->and(($this->ask)('set', $data + ['was' => ($this->was)('API_KEY', 'production-us')])[0])->toBe(200);
    });

    it('stops when an environment got a value of its own, even the same one', function () {
        ($this->store)('production')->set('API_KEY', 'same');
        $was = ($this->was)('API_KEY', 'production-us');
        ($this->store)('production-us')->set('API_KEY', 'same');

        expect(($this->ask)('delete', ['key' => 'API_KEY', 'environment' => 'production-us', 'confirm' => 'production-us', 'was' => $was])[0])->toBe(409);
    });

    it('can add a key to an environment when the shared one is locked', function () {
        ($this->store)('production')->locked = true;

        expect(($this->ask)('set', ['key' => 'NEW_ONE', 'environment' => 'production-us', 'value' => 'x', 'confirm' => 'production-us', 'was' => ($this->was)('NEW_ONE', 'production-us')])[0])->toBe(200);
    });

    it('asks before it adds a key when the shared environment is locked, because it cannot look there', function () {
        ($this->store)('production')->locked = true;
        $data = ['key' => 'NEW_ONE', 'environment' => 'production-us', 'value' => 'x', 'confirm' => 'production-us', 'rule' => ['plain' => false]];

        [$status, $answer] = ($this->ask)('set', $data + ['was' => 'none']);

        expect([$status, $answer['reason']])->toBe([409, 'locked'])
            ->and($answer['message'])->toContain('[production]', '[NEW_ONE]')
            ->and(($this->store)('production-us')->read())->toBe([])
            ->and(($this->ask)('set', $data + ['was' => 'locked'])[0])->toBe(200);
    });

    it('stops when the shared value got locked in the meantime, instead of calling it deleted', function () {
        ($this->store)('production')->set('API_KEY', 'shared');
        $was = ($this->was)('API_KEY', 'production-us');
        ($this->store)('production')->locked = true;

        expect(($this->ask)('set', ['key' => 'API_KEY', 'environment' => 'production-us', 'value' => 'x', 'confirm' => 'production-us', 'was' => $was])[0])->toBe(409)
            ->and(($this->ask)('set', ['key' => 'API_KEY', 'environment' => 'production-us', 'value' => 'x', 'confirm' => 'production-us', 'was' => 'none'])[0])->toBe(409);
    });

    it('sets a blank value only when told to', function () {
        $data = ['key' => 'API_KEY', 'environment' => 'staging', 'value' => '', 'was' => ($this->was)('API_KEY', 'staging')];

        expect(($this->ask)('set', $data)[0])->toBe(422)
            ->and(($this->store)('staging')->read())->toBe([])
            ->and(($this->ask)('set', $data + ['blank' => true])[0])->toBe(200)
            ->and(($this->store)('staging')->read())->toBe(['API_KEY' => '']);
    });

    it('deletes a value', function () {
        ($this->store)('staging')->set('API_KEY', 'x');

        expect(($this->ask)('delete', ['key' => 'API_KEY', 'environment' => 'staging', 'was' => ($this->was)('API_KEY', 'staging')])[0])->toBe(200)
            ->and(($this->store)('staging')->read())->toBe([])
            ->and($this->log)->toBe(['Deleted [API_KEY] from [staging].']);
    });

    it('restores an earlier value', function () {
        ($this->store)('staging')->set('API_KEY', 'first');
        ($this->store)('staging')->set('API_KEY', 'second');

        expect(($this->ask)('restore', ['key' => 'API_KEY', 'environment' => 'staging', 'version' => '1', ...($this->marks)('API_KEY', 'staging', 1)])[0])->toBe(200)
            ->and(($this->store)('staging')->read())->toBe(['API_KEY' => 'first']);
    });

    it('does not restore another value that got the same version number', function () {
        ($this->store)('staging')->set('API_KEY', 'first');
        ($this->store)('staging')->set('API_KEY', 'second');
        $marks = ($this->marks)('API_KEY', 'staging', 1);
        ($this->store)('staging')->delete('API_KEY');
        ($this->store)('staging')->set('API_KEY', 'another first');
        ($this->store)('staging')->set('API_KEY', 'second');

        [$status, $answer] = ($this->ask)('restore', ['key' => 'API_KEY', 'environment' => 'staging', 'version' => '1', ...$marks]);

        expect([$status, $answer['reason']])->toBe([409, null])
            ->and($answer['message'])->toContain('[1]', '[API_KEY]')
            ->and(($this->store)('staging')->read())->toBe(['API_KEY' => 'second']);
    });

    it('needs the name of a protected environment', function (string $action, array $data, ?string $typed) {
        ($this->store)('production')->set('API_KEY', 'sk-first');
        ($this->store)('production')->set('API_KEY', 'sk-second');
        $data += ['key' => 'API_KEY', 'environment' => 'production', ...($this->marks)('API_KEY', 'production', 1)];

        [$status, $answer] = ($this->ask)($action, $data + ($typed === null ? [] : ['confirm' => $typed]));

        expect([$status, $answer['reason']])->toBe([422, 'confirm'])
            ->and(json_encode($answer))->not->toContain('sk-')
            ->and(($this->store)('production')->read())->toBe(['API_KEY' => 'sk-second'])
            ->and(($this->ask)($action, $data + ['confirm' => 'production'])[0])->toBe(200);
    })->with([
        'reveal' => ['reveal', []],
        'reveal an earlier value' => ['reveal', ['version' => '1']],
        'set' => ['set', ['value' => 'new']],
        'delete' => ['delete', []],
        'restore' => ['restore', ['version' => '1']],
    ])->with([null, 'staging', 'Production']);
});

describe('a key everywhere', function () {
    it('changes what keep.json says about it', function () {
        [$status, $done] = ($this->ask)('rule', ['key' => 'APP_URL', 'plain' => false, 'optional' => true, 'only' => ['staging'], 'was' => ['plain' => true]]);

        expect([$status, $done['project_changed']])->toBe([200, true])
            ->and($this->console->project()->keys()['APP_URL']->toArray())->toBe(['optional' => true, 'only' => ['staging']]);
    });

    it('adds a key to keep.json that was only stored', function () {
        expect(($this->ask)('rule', ['key' => 'EXTRA', 'plain' => true, 'was' => null])[0])->toBe(200)
            ->and($this->console->project()->keys()['EXTRA']->plain)->toBeTrue();
    });

    it('stops when someone else changed the settings in the meantime', function (string $key, ?array $was) {
        [$status, $answer] = ($this->ask)('rule', ['key' => $key, 'plain' => false, 'optional' => true, 'was' => $was]);

        expect([$status, $answer['reason']])->toBe([409, 'changed'])
            ->and($this->console->project()->keys())->not->toHaveKey('GONE')
            ->and($this->console->project()->keys()['APP_URL']->toArray())->toBe(['plain' => true])
            ->and($this->log)->toBe([]);
    })->with([
        'changed' => ['APP_URL', ['plain' => true, 'optional' => false, 'only' => ['staging']]],
        'listed by now' => ['APP_URL', null],
        'not listed any more' => ['GONE', ['plain' => true]],
    ]);

    it('tells apart environments whose names look like equal numbers', function () {
        file_put_contents($this->console->directory.'/keep.json', json_encode(projectData([
            'environments' => ['e1' => (object) [], '1e1' => (object) [], '10' => (object) []],
            'keys' => ['APP_URL' => ['only' => ['10']]],
        ])));

        expect(($this->ask)('rule', ['key' => 'APP_URL', 'only' => ['e1'], 'was' => ['only' => ['1e1']]])[0])->toBe(409)
            ->and($this->console->project()->keys()['APP_URL']->only)->toBe(['10']);
    });

    it('refuses an environment that does not exist', function () {
        expect(($this->ask)('rule', ['key' => 'APP_URL', 'plain' => false, 'optional' => true, 'only' => ['nowhere'], 'was' => ['plain' => true]])[0])->toBe(422);
    });

    it('deletes it from every environment after its name is typed', function () {
        ($this->store)('staging')->set('API_KEY', 'x');
        ($this->store)('production')->set('API_KEY', 'x');

        [$status, $answer] = ($this->ask)('forget', ['key' => 'API_KEY', 'confirm' => 'production']);
        expect([$status, $answer['reason']])->toBe([422, 'confirm']);

        [$status, $done] = ($this->ask)('forget', ($this->everywhere)('API_KEY'));

        expect([$status, $done['locked']])->toBe([200, []])
            ->and(($this->store)('staging')->read() + ($this->store)('production')->read())->toBe([])
            ->and($this->console->project()->keys())->not->toHaveKey('API_KEY');
    });

    it('names the environments it could not delete it from', function () {
        ($this->store)('staging')->set('API_KEY', 'x');
        ($this->store)('production')->locked = true;

        expect(($this->ask)('forget', ($this->everywhere)('API_KEY'))[1]['locked'])->toBe(['production'])
            ->and($this->console->project()->keys())->toHaveKey('API_KEY');
    });

    it('does not delete a value everywhere that someone saved in the meantime', function (?string $before) {
        ($this->store)('staging')->set('API_KEY', 'x');
        $before === null || ($this->store)('production')->set('API_KEY', $before);
        $data = ($this->everywhere)('API_KEY');
        ($this->store)('production')->set('API_KEY', 'theirs');

        [$status, $answer] = ($this->ask)('forget', $data);

        expect([$status, $answer['reason']])->toBe([409, 'changed'])
            ->and($answer['message'])->toContain('[API_KEY]', '[production]')->not->toContain('theirs')->not->toContain('staging')
            ->and(($this->store)('staging')->read() + ($this->store)('production')->read())->toBe(['API_KEY' => 'x'])
            ->and(($this->store)('production')->read())->toBe(['API_KEY' => 'theirs'])
            ->and(($this->ask)('forget', ($this->everywhere)('API_KEY'))[0])->toBe(200);
    })->with(['a replaced value' => ['old'], 'a new value' => [null]]);

    it('still deletes the rest when an environment got locked in the meantime', function () {
        ($this->store)('staging')->set('API_KEY', 'x');
        ($this->store)('production')->set('API_KEY', 'x');
        $data = ($this->everywhere)('API_KEY');
        ($this->store)('production')->locked = true;

        [$status, $done] = ($this->ask)('forget', $data);

        expect([$status, $done['locked'] ?? null])->toBe([200, ['production']])
            ->and(($this->store)('staging')->read())->toBe([]);
    });

    it('does not delete a value everywhere that nobody could see before', function () {
        ($this->store)('production')->set('API_KEY', 'x');
        ($this->store)('production')->locked = true;
        $data = ($this->everywhere)('API_KEY');
        ($this->store)('production')->locked = false;

        expect(($this->ask)('forget', $data)[0])->toBe(409)
            ->and(($this->store)('production')->read())->toBe(['API_KEY' => 'x']);
    });
});

describe('when something is wrong', function () {
    it('passes on what Keep says', function () {
        ($this->store)('staging')->failure = new LoginExpired('Sign in again.');

        expect(($this->ask)('open', ['key' => 'API_KEY', 'environment' => 'staging']))->toBe([422, ['message' => 'Sign in again.', 'reason' => null]]);
    });

    it('never sends the details of a bug to the page', function () {
        $broken = new Site(new Keep($this->console->directory, new class implements StoreFactory
        {
            public function make(Project $project, EnvironmentDefinition $environment, bool $defaultLogin = false): Store
            {
                throw new TypeError('sk-secret');
            }

            public function accountId(string $app, string $region): ?string
            {
                return null;
            }

            public function needs(string $store): ?string
            {
                return null;
            }
        }, FakeCloud::unreachable()), 'the-token', '127.0.0.1:4000', function (string $line) {
            $this->log[] = $line;
        });

        $response = $broken->handle(new Request('POST', '/api/overview', ['host' => '127.0.0.1:4000', 'x-keep-token' => 'the-token', 'content-type' => 'application/json'], '{}'));

        expect($response->status)->toBe(500)
            ->and($response->body)->not->toContain('sk-secret')
            ->and($this->log[0])->toContain('TypeError', basename(__FILE__))
            ->and($this->log[0])->not->toContain('sk-secret');
    });
});

it('marks a value in a way nobody can check a guess against', function () {
    ($this->store)('staging')->set('API_KEY', 'sk-123');

    $again = new Site($this->console->keep(), 'the-token', '127.0.0.1:4000', fn () => null);
    $answer = $again->handle(new Request('POST', '/api/open', ['host' => '127.0.0.1:4000', 'x-keep-token' => 'the-token', 'content-type' => 'application/json'], '{"key":"API_KEY","environment":"staging"}'));

    expect(($this->was)('API_KEY', 'staging'))->toHaveLength(64)
        ->not->toBe(hash_hmac('sha256', "staging\0API_KEY\0sk-123", 'the-token'))
        ->not->toBe(json_decode($answer->body, true)['was']);
});

it('marks the same value differently in each place, so the marks never show which are equal', function () {
    ($this->store)('staging')->set('API_KEY', 'same');
    ($this->store)('staging')->set('OTHER', 'same');
    ($this->store)('production')->set('API_KEY', 'same');

    expect(array_unique([($this->was)('API_KEY', 'staging'), ($this->was)('OTHER', 'staging'), ($this->was)('API_KEY', 'production')]))->toHaveCount(3);
});
