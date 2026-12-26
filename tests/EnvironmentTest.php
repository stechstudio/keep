<?php

use STS\Keep\Exceptions\KeyNotFound;
use STS\Keep\Exceptions\Locked;
use STS\Keep\Exceptions\UnwritableValue;
use STS\Keep\ImportPlan;
use STS\Keep\Keep;
use STS\Keep\KeyRule;
use STS\Keep\Tests\Support\FakeCloud;
use STS\Keep\Tests\Support\MemoryStore;
use STS\Keep\Tests\Support\MemoryStores;

beforeEach(function () {
    $this->directory = projectDirectory(['keys' => ['A' => (object) [], 'B' => (object) [], 'DEBUG' => ['optional' => true]]]);
    $this->stores = new MemoryStores;
    $this->keep = new Keep($this->directory, $this->stores, FakeCloud::unreachable());
});

it('uses the child value before the parent value and says where each came from', function () {
    $this->stores->store('production')->set('A', 'shared');
    $this->stores->store('production')->set('B', 'shared');
    $this->stores->store('production-us')->set('B', 'own');

    $us = $this->keep->environment('production-us');

    expect(array_map(fn ($value) => [$value->value, $value->from], $us->values()))
        ->toBe(['A' => ['shared', 'production'], 'B' => ['own', 'production-us']])
        ->and($us->names())->toBe(['A' => 'production', 'B' => 'production-us'])
        ->and($us->missingFrom($us->names()))->toBe([]);
});

it('lists required keys that have no value here or in the parent', function () {
    $this->stores->store('production')->set('A', 'shared');

    expect($this->keep->environment('production-us')->missingFrom($this->keep->environment('production-us')->names()))->toBe(['B'])
        ->and($this->keep->environment('staging')->missingFrom($this->keep->environment('staging')->names()))->toBe(['A', 'B'])
        ->and($this->keep->environment('production')->missingFrom($this->keep->environment('production')->names()))->toBe([]);
});

it('counts a blank value as set', function () {
    $this->stores->store('local')->set('A', '');
    $this->stores->store('local')->set('B', 'x');

    expect($this->keep->environment('local')->missingFrom($this->keep->environment('local')->names()))->toBe([]);
});

it('never reports a locked environment as missing its keys', function (string $locked) {
    $this->stores->store($locked)->locked = true;

    expect(fn () => $this->keep->environment('production-us')->missingFrom($this->keep->environment('production-us')->names()))->toThrow(Locked::class)
        ->and(fn () => $this->keep->environment('production-us')->values())->toThrow(Locked::class);
})->with(['production', 'production-us']);

it('tries the default login for names, but not for values', function () {
    $this->stores->store('staging')->locked = true;
    $this->stores->withDefaultLogin['staging'] = $names = new MemoryStore;
    $names->set('A', 'hidden');

    $staging = $this->keep->environment('staging');

    expect($staging->missingFrom($staging->names()))->toBe(['B'])
        ->and(fn () => $staging->values())->toThrow(Locked::class);
});

it('names stored keys that the project does not list', function () {
    $this->stores->store('local')->set('STRAY', 'x');

    expect($this->keep->environment('local')->undeclared())->toBe(['STRAY']);
});

it('adds a new name to the project when it is first set', function () {
    $this->keep->environment('local')->set('NEW_KEY', 'x');

    expect((new Keep($this->directory, $this->stores, FakeCloud::unreachable()))->project()->keys())->toHaveKey('NEW_KEY');
});

it('does not add a name when the store refuses the value', function () {
    $this->stores->store('local')->locked = true;

    expect(fn () => $this->keep->environment('local')->set('NEW_KEY', 'x'))->toThrow(Locked::class)
        ->and($this->keep->project()->keys())->not->toHaveKey('NEW_KEY');
});

it('does not store a secret when keep.json started to say that commands may show it', function (string $key, Closure $save) {
    $local = $this->keep->environment('local');
    $this->keep->project();
    (new Keep($this->directory, $this->stores, FakeCloud::unreachable()))->project()->changeKey(new KeyRule($key, plain: true));

    expect(fn () => $save($local, $key))->toThrow(UnwritableValue::class, "[{$key}] isn't a secret any more")
        ->and($this->stores->store('local')->names())->toBe([]);
})->with(['a listed key' => 'A', 'a new key' => 'NEW'])->with([
    'set' => [fn ($local, $key) => $local->set($key, 'hunter2')],
    'import' => [fn ($local, $key) => ImportPlan::make([$key => 'hunter2'], [], 'local', false)->apply($local)],
]);

it('waits for its turn before it changes a value', function (string $change, string ...$with) {
    $store = $this->stores->store('local');
    $store->set('A', 'old');
    $free = [];
    $store->onUse = function () use (&$free) {
        $folder = fopen($this->directory, 'r');
        $free[] = flock($folder, LOCK_EX | LOCK_NB);
        fclose($folder);
    };

    $this->keep->environment('local')->{$change}(...$with);

    expect($free)->not->toBeEmpty()->not->toContain(true);
})->with([
    ['set', 'A', 'new'],
    ['restore', 'A', '1'],
    ['delete', 'A'],
]);

it('points to the parent when deleting a value that lives there', function () {
    $this->stores->store('production')->set('A', 'shared');

    $this->keep->environment('production-us')->delete('A');
})->throws(KeyNotFound::class, 'production]');

it('deletes a key everywhere, and keeps the name if one environment was locked', function () {
    $this->stores->store('local')->set('A', '1');
    $this->stores->store('staging')->set('A', '2');
    $this->stores->store('staging')->locked = true;

    expect($this->keep->deleteEverywhere('A'))->toBe(['staging'])
        ->and($this->keep->project()->keys())->toHaveKey('A');

    $this->stores->store('staging')->locked = false;

    expect($this->keep->deleteEverywhere('A'))->toBe([])
        ->and($this->keep->project()->keys())->not->toHaveKey('A')
        ->and($this->stores->store('local')->names())->toBe([])
        ->and($this->stores->store('staging')->names())->toBe([]);
});

it('refuses to delete a key everywhere when nobody knows it', function () {
    $this->keep->deleteEverywhere('TYPO');
})->throws(KeyNotFound::class, 'TYPO');

it('refuses a value that is not text', function () {
    expect(fn () => $this->keep->environment('local')->set('A', "\xff\xfe"))->toThrow(UnwritableValue::class, '[A]')
        ->and($this->stores->store('local')->names())->toBe([]);
});
