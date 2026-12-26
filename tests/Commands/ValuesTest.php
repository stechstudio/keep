<?php

use STS\Keep\Tests\Support\Console;

beforeEach(function () {
    $this->console = new Console(projectDirectory());
    $this->store = fn (string $environment) => $this->console->stores->store($environment);
});

afterEach(fn () => putenv('KEEP_ENV'));

it('will not change the settings of a key the project already has', function () {
    $this->console->run('set A --env=local', stdin: 'x');
    $before = file_get_contents($this->console->directory.'/keep.json');

    foreach (['--plain', '--optional', '--only=local'] as $option) {
        expect($this->console->run("set A --env=local {$option}", stdin: 'y'))->toBe(1)
            ->and($this->console->err)->toContain('every environment')->toContain('keep.json');
    }

    expect(file_get_contents($this->console->directory.'/keep.json'))->toBe($before)
        ->and(($this->store)('local')->read())->toBe(['A' => 'x']);
});

it('sets a value from standard input', function () {
    expect($this->console->run('set STRIPE_SECRET --env=local', stdin: "sk_test_1\n"))->toBe(0)
        ->and(($this->store)('local')->read())->toBe(['STRIPE_SECRET' => 'sk_test_1'])
        ->and($this->console->project()->keys())->toHaveKey('STRIPE_SECRET')
        ->and($this->console->out.$this->console->err)->not->toContain('sk_test_1');
});

it('keeps every line but the final break', function () {
    $this->console->run('set PEM --env=local', stdin: "a\nb\n\n");

    expect(($this->store)('local')->read())->toBe(['PEM' => "a\nb\n"]);
});

it('asks for the value when someone is there', function () {
    expect($this->console->run('set TOKEN --env=local', keys: ['a', 'b', "\n"]))->toBe(0)
        ->and(($this->store)('local')->read())->toBe(['TOKEN' => 'ab']);
});

it('refuses empty input so a broken script cannot blank a secret', function () {
    ($this->store)('local')->set('A', 'good');

    expect($this->console->run('set A --env=local', stdin: ''))->toBe(1)
        ->and($this->console->err)->toContain('--blank')
        ->and(($this->store)('local')->read())->toBe(['A' => 'good']);
});

it('sets a blank on request', function () {
    expect($this->console->run('set A --env=local --blank'))->toBe(0)
        ->and(($this->store)('local')->read())->toBe(['A' => '']);
});

it('refuses a value given as an argument', function () {
    expect($this->console->run('set A hunter2 --env=local'))->toBe(1)
        ->and($this->console->err)->toContain('standard input')->not->toContain('hunter2')
        ->and(($this->store)('local')->read())->toBe([]);
});

it('records rules for the key', function () {
    $this->console->run('set APP_NAME --env=local --plain --optional --only=local --only=staging', stdin: 'x');
    $rule = $this->console->project()->keys()['APP_NAME'];

    expect([$rule->plain, $rule->optional, $rule->only])->toBe([true, true, ['local', 'staging']]);

    $this->console->run('set APP_NAME --env=local', stdin: 'y');

    expect($this->console->project()->keys()['APP_NAME']->plain)->toBeTrue();
});

it('refuses names that PHP or Keep use themselves', function (string $name) {
    expect($this->console->run("set {$name} --env=local", stdin: 'x'))->toBe(1)
        ->and($this->console->err)->toContain('itself')
        ->and(($this->store)('local')->read())->toBe([]);
})->with(['argv', 'KEEP_ENV']);

it('checks the rules before storing anything', function () {
    expect($this->console->run('set A --env=local --only=nowhere', stdin: 'x'))->toBe(1)
        ->and($this->console->run('set BAD-KEY --env=local', stdin: 'x'))->toBe(1)
        ->and(($this->store)('local')->read())->toBe([]);
});

it('finds the environment in KEEP_ENV, and complains without one', function () {
    expect($this->console->run('set A', stdin: 'x'))->toBe(1)
        ->and($this->console->err)->toContain('--env');

    putenv('KEEP_ENV=staging');

    expect($this->console->run('set A', stdin: 'x'))->toBe(0)
        ->and(($this->store)('staging')->read())->toBe(['A' => 'x']);
});

it('guards a protected environment', function () {
    expect($this->console->run('set A --env=production-us', stdin: 'x'))->toBe(1)
        ->and($this->console->err)->toContain('--yes')
        ->and(($this->store)('production-us')->read())->toBe([])
        ->and($this->console->run('set A --env=production-us --yes', stdin: 'x'))->toBe(0)
        ->and(($this->store)('production-us')->read())->toBe(['A' => 'x']);
});

it('accepts the typed name of a protected environment', function () {
    ($this->store)('production')->set('A', 'x');

    expect($this->console->run('delete A --env=production', keys: [...str_split('production'), "\n"]))->toBe(0)
        ->and(($this->store)('production')->read())->toBe([]);
});

it('masks a value until asked to reveal it', function () {
    ($this->store)('local')->set('A', 'hunter2 <info>');

    expect($this->console->run('get A --env=local'))->toBe(0)
        ->and($this->console->out)->not->toContain('hunter2')
        ->and($this->console->run('get A --env=local --reveal'))->toBe(0)
        ->and($this->console->out)->toBe("hunter2 <info>\n");
});

it('guards revealing a protected value', function () {
    ($this->store)('production')->set('A', 'hunter2');

    expect($this->console->run('get A --env=production-us --reveal'))->toBe(1)
        ->and($this->console->run('show --env=production-us --reveal'))->toBe(1)
        ->and($this->console->out.$this->console->err)->not->toContain('hunter2')
        ->and($this->console->run('get A --env=production-us --reveal --yes'))->toBe(0)
        ->and($this->console->out)->toBe("hunter2\n");
});

it('says when there is no value', function () {
    expect($this->console->run('get NOPE --env=local'))->toBe(1)
        ->and($this->console->err)->toContain('NOPE');
});

it('lists an environment with its sources, masked', function () {
    $this->console->run('set APP_NAME --env=production --plain --yes', stdin: 'Acme');
    ($this->store)('production-us')->set('DB_PASSWORD', 'hunter2');

    expect($this->console->run('show --env=production-us'))->toBe(0)
        ->and($this->console->out)->toContain('Acme')->toContain('DB_PASSWORD')->toContain('production-us')->not->toContain('hunter2');
});

it('prints clean JSON, with values only when revealed', function () {
    ($this->store)('local')->set('A', 'hunter2');

    $this->console->run('show --env=local --json');
    expect(json_decode($this->console->out, true))->toBe(['A' => ['from' => 'local', 'plain' => false]]);

    $this->console->run('show --env=local --json --reveal');
    expect(json_decode($this->console->out, true))->toBe(['A' => ['from' => 'local', 'plain' => false, 'value' => 'hunter2']]);
});

it('deletes here and keeps the name', function () {
    $this->console->run('set A --env=local', stdin: 'x');

    expect($this->console->run('delete A --env=local'))->toBe(0)
        ->and(($this->store)('local')->read())->toBe([])
        ->and($this->console->project()->keys())->toHaveKey('A');
});

it('deletes everywhere only with confirmation', function () {
    $this->console->run('set A --env=local', stdin: 'x');
    $this->console->run('set A --env=staging', stdin: 'x');

    expect($this->console->run('delete A --everywhere'))->toBe(1)
        ->and(($this->store)('local')->read())->toBe(['A' => 'x'])
        ->and($this->console->run('delete A --everywhere --yes'))->toBe(0)
        ->and(($this->store)('staging')->read())->toBe([])
        ->and($this->console->project()->keys())->toBe([]);
});

it('reports the environments it could not delete from', function () {
    $this->console->run('set A --env=local', stdin: 'x');
    ($this->store)('staging')->locked = true;

    expect($this->console->run('delete A --everywhere --yes'))->toBe(1)
        ->and($this->console->err)->toContain('staging')
        ->and($this->console->project()->keys())->toHaveKey('A');
});
