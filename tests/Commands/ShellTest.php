<?php

use STS\Keep\Shell\Completer;
use STS\Keep\Shell\Lines;
use STS\Keep\Tests\Support\Console;

beforeEach(function () {
    $this->console = new Console(projectDirectory(['keys' => ['DB_HOST' => (object) [], 'DB_PASSWORD' => (object) [], 'MAIL_FROM' => (object) []]]));
    $this->store = fn (string $environment) => $this->console->stores->store($environment);
    $this->shell = fn (array $lines, string $options = '--env=local', array $keys = []) => $this->console->run("shell {$options}", stdin: implode("\n", $lines)."\n", keys: $keys);
});

afterEach(function () {
    expect(getenv('KEEP_ENV'))->toBeFalse();
});

describe('a session', function () {
    it('uses the chosen environment for every command', function () {
        ($this->store)('local')->set('DB_HOST', 'one');
        ($this->store)('staging')->set('DB_HOST', 'two');

        expect(($this->shell)(['get DB_HOST --reveal', 'use staging', 'get DB_HOST --reveal', 'get DB_HOST --env=local --reveal']))->toBe(0)
            ->and($this->console->out)->toBe("one\ntwo\none\n");
    });

    it('asks which environment to start with', function () {
        ($this->store)('local')->set('DB_HOST', 'one');

        expect(($this->shell)(['get DB_HOST --reveal'], '', ["\n"]))->toBe(0)
            ->and($this->console->out)->toBe("one\n");
    });

    it('takes a value the usual way', function () {
        ($this->shell)(['set DB_PASSWORD'], keys: [...str_split('hunter2'), "\n"]);

        expect(($this->store)('local')->read())->toBe(['DB_PASSWORD' => 'hunter2']);
    });

    it('keeps going when something is wrong', function (string $line, string $says) {
        ($this->store)('local')->set('DB_HOST', 'one');

        expect(($this->shell)([$line, 'get DB_HOST --reveal']))->toBe(0)
            ->and($this->console->err)->toContain($says)
            ->and($this->console->out)->toBe("one\n");
    })->with([
        'a failing command' => ['get NOPE', 'NOPE'],
        'an unknown command' => ['frobnicate', 'frobnicate'],
        'an unknown environment' => ['use nowhere', 'nowhere'],
        'an unknown option' => ['get DB_HOST --nope', '--nope'],
        'a shell in the shell' => ['shell', 'already'],
    ]);

    it('notices a changed keep.json', function () {
        $this->console->run('set DB_PASSWORD --env=staging', stdin: 'x');
        ($this->shell)(['set BRAND_NEW --blank', 'delete BRAND_NEW --everywhere --yes', 'set DB_HOST --blank']);

        expect($this->console->project()->keys())->not->toHaveKey('BRAND_NEW');
    });

    it('stops at exit and ignores blank lines', function (string $exit) {
        ($this->shell)(['', '   ', $exit, 'set DB_HOST --blank']);

        expect(($this->store)('local')->read())->toBe([]);
    })->with(['exit', 'quit']);

    it('lists what it can do', function () {
        ($this->shell)(['help']);

        expect($this->console->out)->toContain('use')->toContain('exit')->toContain('Set a value')->not->toContain('_complete')->not->toContain('Set up Keep');
    });

    it('does not let the options of one command change the next', function (string $line) {
        ($this->store)('local')->set('DB_HOST', 'one');
        ($this->shell)([$line, 'get DB_HOST --reveal', 'get NOPE'], '--env=local --ansi');
        $after = [$this->console->out, $this->console->err];
        ($this->shell)(['get DB_HOST --reveal', 'get NOPE'], '--env=local --ansi');

        expect($after[0])->toEndWith($this->console->out)
            ->and($after[1])->toEndWith(substr($this->console->err, (int) strrpos(rtrim($this->console->err), "\n")))
            ->and($after[1])->toContain('NOPE');
    })->with(['get DB_HOST -q', 'get DB_HOST --silent', 'get DB_HOST --no-ansi', 'get DB_HOST -vvv']);

    it('keeps its colors after a command without them', function () {
        ($this->shell)(['get DB_HOST --no-ansi', 'help'], '--env=local --ansi');

        expect($this->console->out)->toContain("\e[");
    });

    it('explains one command', function () {
        ($this->shell)(['help set']);

        expect($this->console->out)->toContain('--blank');
    });

    it('needs someone to type', function () {
        expect($this->console->run('shell --env=local', stdin: 'status'))->toBe(1)
            ->and($this->console->err)->toContain('terminal');
    });

    it('does not start outside a project or in an unknown environment', function () {
        expect(($this->shell)(['status'], '--env=nowhere'))->toBe(1)
            ->and($this->console->err)->toContain('nowhere');
    });
});

it('completes what you type', function (string $line, array $expected) {
    $completer = new Completer($this->console->keep());

    expect($completer->complete($line))->toBe($expected);
})->with([
    'a command' => ['sta', ['status']],
    'the environment to use' => ['use prod', ['production', 'production-us', 'production-ca']],
    'a key' => ['get DB_', ['DB_HOST', 'DB_PASSWORD']],
    'an option' => ['get DB_HOST --rev', ['--reveal']],
    'an option value' => ['get DB_HOST --env=st', ['--env=staging']],
    'an option value after a space' => ['get DB_HOST --env st', ['staging']],
    'the environments to compare' => ['diff local st', ['staging']],
    'an environment to copy to' => ['copy DB_HOST --to=lo', ['--to=local']],
    'nothing' => ['get NOPE', []],
    'an open quote' => ['get "DB_', []],
]);

it('completes the file to import', function () {
    touch($this->console->directory.'/.env.shared');

    expect((new Completer($this->console->keep()))->complete("import {$this->console->directory}/.env.s"))->toBe(["{$this->console->directory}/.env.shared"]);
});

it('completes nothing in a broken project', function () {
    file_put_contents($this->console->directory.'/keep.json', '{');

    expect((new Completer($this->console->keep()))->complete('get D'))->toBe([]);
});

it('offers every key after a space', function () {
    expect((new Completer($this->console->keep()))->complete('get '))->toBe(['DB_HOST', 'DB_PASSWORD', 'MAIL_FROM']);
});

it('keeps a value out of the history when someone types it after the key', function (string $line, bool $remembers) {
    expect(Lines::remembers($line))->toBe($remembers);
})->with([
    ['get DB_HOST', true],
    ['get DB_HOST --reveal', true],
    ['diff local staging', true],
    ['run -- php artisan serve', true],
    ['set DB_HOST hunter2', false],
    ['se DB_HOST hunter2', false],
    ["set\tDB_HOST\thunter2", false],
    ['"set" DB_HOST hunter2', false],
    ['--env=staging set DB_HOST hunter2', false],
    ['set DB_HOST=hunter2', false],
    ['set DB_HOST "hunter2"', false],
    ['set DB_HOST -hunter2', false],
    ['set DB_HOST --Hunter2', false],
    ['set DB_HOST --password', false],
    ['-v set DB_HOST hunter2', false],
    ['--no-ansi set DB_HOST hunter2', false],
    ['--env staging set DB_HOST hunter2', false],
    ['s"e"t DB_HOST hunter2', false],
    ['SET DB_HOST hunter2', false],
    ['"\x73et" DB_HOST hunter2', false],
    ['"se\164" DB_HOST hunter2', false],
    'a quote in the wrong place' => ['"set DB_HOST hunter2"', false],
]);
