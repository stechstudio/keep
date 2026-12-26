<?php

use STS\Keep\Tests\Support\Console;

beforeEach(function () {
    $this->console = new Console(projectDirectory(['keys' => [
        'A' => (object) [],
        'B' => (object) [],
        'DEBUG' => ['optional' => true],
        'PROD_ONLY' => ['only' => ['production']],
    ]]));
    $this->store = fn (string $environment) => $this->console->stores->store($environment);
    $this->json = fn () => json_decode($this->console->out, true, flags: JSON_THROW_ON_ERROR);
});

afterEach(fn () => putenv('KEEP_ENV'));

describe('status', function () {
    it('shows every key in every environment', function () {
        ($this->store)('local')->set('A', '1');
        ($this->store)('production')->set('A', '1');
        ($this->store)('production-ca')->set('A', '2');
        ($this->store)('staging')->locked = true;

        expect($this->console->run('status --json'))->toBe(0)
            ->and(($this->json)())->toBe([
                'A' => ['local' => 'set', 'staging' => 'locked', 'production' => 'set', 'production-us' => 'inherited', 'production-ca' => 'set'],
                'B' => ['local' => 'missing', 'staging' => 'locked', 'production' => 'unset', 'production-us' => 'missing', 'production-ca' => 'missing'],
                'DEBUG' => ['local' => 'unset', 'staging' => 'locked', 'production' => 'unset', 'production-us' => 'unset', 'production-ca' => 'unset'],
                'PROD_ONLY' => ['local' => 'unset', 'staging' => 'locked', 'production' => 'unset', 'production-us' => 'missing', 'production-ca' => 'missing'],
            ])
            ->and($this->console->err)->toContain('staging');
    });

    it('prints a table and points out names that keep.json does not list', function () {
        ($this->store)('local')->set('STRAY', 'hunter2');

        expect($this->console->run('status'))->toBe(0)
            ->and($this->console->out)->toContain('STRAY')->toContain('missing')->not->toContain('hunter2')
            ->and($this->console->err)->toContain('STRAY');
    });
});

describe('check', function () {
    it('names each missing key and fails', function () {
        ($this->store)('local')->set('A', '1');

        expect($this->console->run('check --env=local'))->toBe(1)
            ->and($this->console->err)->toContain('[local]')->toContain('B')->not->toContain('PROD_ONLY');
    });

    it('fails for a name that would stop the export', function (string $key) {
        foreach (['A', 'B', $key] as $name) {
            ($this->store)('local')->set($name, '1');
        }

        expect($this->console->run('check --env=local'))->toBe(1)
            ->and($this->console->err)->toContain("[{$key}] in [local]");
    })->with(['A-B', '123', 'argv']);

    it('covers every deployable environment by default', function () {
        foreach (['local', 'staging', 'production'] as $environment) {
            ($this->store)($environment)->set('A', '1');
            ($this->store)($environment)->set('B', '1');
        }

        expect($this->console->run('check'))->toBe(1)
            ->and($this->console->err)->toContain('[production-us]')->toContain('[production-ca]')->toContain('PROD_ONLY')
            ->not->toContain('[local]');

        ($this->store)('production')->set('PROD_ONLY', '1');

        expect($this->console->run('check'))->toBe(0);
    });

    it('fails when an environment is locked, and still checks the rest', function () {
        ($this->store)('local')->locked = true;

        expect($this->console->run('check'))->toBe(1)
            ->and($this->console->err)->toContain('[local]')->toContain('[staging]')
            ->and($this->console->run('check --env=local'))->toBe(1);
    });

    it('refuses an environment that is never deployed', function () {
        expect($this->console->run('check --env=production'))->toBe(1)
            ->and($this->console->err)->toContain('deployable');
    });
});

describe('diff', function () {
    it('compares two environments without showing values', function () {
        foreach (['A' => 'same', 'B' => 'hunter2', 'STAGING_ONLY' => 'x'] as $key => $value) {
            ($this->store)('staging')->set($key, $value);
        }
        foreach (['A' => 'same', 'B' => 'hunter3', 'PROD_ONLY' => 'x'] as $key => $value) {
            ($this->store)('production')->set($key, $value);
        }

        expect($this->console->run('diff staging production-us --json'))->toBe(0)
            ->and(($this->json)())->toBe([
                'A' => 'same',
                'B' => 'different',
                'PROD_ONLY' => 'only in production-us',
                'STAGING_ONLY' => 'only in staging',
            ])
            ->and($this->console->run('diff staging production-us'))->toBe(0)
            ->and($this->console->out)->toContain('different')->not->toContain('hunter');
    });
});

describe('copy', function () {
    it('copies the value an environment really uses', function () {
        ($this->store)('staging')->set('A', 'shared');

        expect($this->console->run('copy A --from=staging --to=local'))->toBe(0)
            ->and(($this->store)('local')->read())->toBe(['A' => 'shared']);

        ($this->store)('production')->set('B', 'from parent');

        expect($this->console->run('copy B --from=production-us --to=local --yes'))->toBe(0)
            ->and(($this->store)('local')->read()['B'])->toBe('from parent');
    });

    it('guards a protected environment on either side', function () {
        ($this->store)('local')->set('A', '1');
        ($this->store)('production')->set('B', '2');

        expect($this->console->run('copy A --from=local --to=production'))->toBe(1)
            ->and($this->console->run('copy B --from=production --to=local'))->toBe(1)
            ->and(($this->store)('production')->names())->toBe(['B'])
            ->and(($this->store)('local')->names())->toBe(['A']);
    });

    it('needs both environments and a value', function () {
        expect($this->console->run('copy A --from=local'))->toBe(1)
            ->and($this->console->err)->toContain('--to')
            ->and($this->console->run('copy A --from=local --to=staging'))->toBe(1)
            ->and($this->console->err)->toContain('[A]');
    });
});

describe('history and restore', function () {
    it('lists earlier values, hidden until asked', function () {
        ($this->store)('local')->set('A', 'hunter1');
        ($this->store)('local')->set('A', 'hunter2');

        expect($this->console->run('history A --env=local'))->toBe(0)
            ->and($this->console->out)->toContain('tester')->not->toContain('hunter')
            ->and($this->console->run('history A --env=local --json --reveal'))->toBe(0)
            ->and(array_column(($this->json)(), 'value', 'version'))->toBe([2 => 'hunter2', 1 => 'hunter1']);

        $this->console->run('history A --env=local --json');
        expect(($this->json)()[0])->toHaveKeys(['version', 'changed_at', 'changed_by', 'deleted'])->not->toHaveKey('value')
            ->and(($this->json)()[0]['deleted'])->toBeFalse()
            ->and($this->console->err)->toBe('');
    });

    it('guards revealing protected history', function () {
        ($this->store)('production')->set('A', 'hunter1');

        expect($this->console->run('history A --env=production --reveal'))->toBe(1)
            ->and($this->console->out)->toBe('');
    });

    it('says when the history is in the parent', function () {
        ($this->store)('production')->set('A', '1');

        expect($this->console->run('history A --env=production-us'))->toBe(1)
            ->and($this->console->err)->toContain('[production]');
    });

    it('brings back an earlier value', function () {
        ($this->store)('local')->set('A', 'one');
        ($this->store)('local')->set('A', 'two');

        expect($this->console->run('restore A 1 --env=local'))->toBe(0)
            ->and(($this->store)('local')->read())->toBe(['A' => 'one']);
    });

    it('refuses an unknown version, and guards a protected environment', function () {
        ($this->store)('production')->set('A', 'one');

        expect($this->console->run('restore A 9 --env=production --yes'))->toBe(1)
            ->and($this->console->err)->toContain('9')
            ->and($this->console->run('restore A 1 --env=production'))->toBe(1)
            ->and($this->console->err)->toContain('--yes');
    });
});
