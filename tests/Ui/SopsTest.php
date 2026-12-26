<?php

use STS\Keep\Tests\Support\SopsProject;
use STS\Keep\Ui\Request;
use STS\Keep\Ui\Site;

beforeEach(function () {
    if (SopsProject::missing()) {
        $this->markTestSkipped('sops and age are not installed.');
    }

    $this->project = new SopsProject;
    $site = new Site($this->project->keep(), 'the-token', '127.0.0.1:4000', fn () => null);
    $this->ask = function (string $action, array $data = []) use ($site) {
        $response = $site->handle(new Request('POST', "/api/{$action}", [
            'host' => '127.0.0.1:4000', 'x-keep-token' => 'the-token', 'content-type' => 'application/json',
        ], json_encode($data + ['key' => 'API_KEY', 'environment' => 'staging'])));

        return [$response->status, json_decode($response->body, true)];
    };
    $this->open = fn () => ($this->ask)('open')[1];
    $this->save = fn (string $value, string $was) => ($this->ask)('set', ['value' => $value, 'was' => $was])[0];
});

it('notices another save, even before anyone commits', function () {
    expect(($this->save)('first', 'none'))->toBe(200);
    $was = ($this->open)()['was'];

    expect(($this->save)('second', $was))->toBe(200)
        ->and(($this->save)('third', $was))->toBe(409)
        ->and(($this->ask)('reveal')[1]['value'])->toBe('second');
});

it('shows a value that was never committed', function () {
    ($this->save)('first', 'none');

    expect(array_column(($this->open)()['versions'], 'id'))->toBe(['uncommitted'])
        ->and(($this->ask)('delete', ['was' => ($this->open)()['was']])[0])->toBe(200)
        ->and(($this->open)()['was'])->toBe('none');
});

it('restores a value from a commit', function () {
    ($this->save)('first', 'none');
    $this->project->commit();
    ($this->save)('second', ($this->open)()['was']);
    $open = ($this->open)();

    expect(($this->ask)('restore', ['version' => $open['versions'][1]['id'], 'mark' => $open['versions'][1]['mark'], 'was' => $open['was']])[0])->toBe(200)
        ->and(($this->ask)('reveal')[1]['value'])->toBe('first');
});

it('notices that a committed value was deleted, and can still bring it back', function () {
    ($this->save)('first', 'none');
    $this->project->commit();
    $was = ($this->open)()['was'];
    ($this->ask)('delete', ['was' => $was]);
    $open = ($this->open)();

    expect(($this->save)('second', $was))->toBe(409)
        ->and($open['was'])->toBe('none')
        ->and(($this->ask)('restore', ['version' => $open['versions'][0]['id'], 'mark' => $open['versions'][0]['mark'], 'was' => 'none'])[0])->toBe(200)
        ->and(($this->ask)('reveal')[1]['value'])->toBe('first');
});
