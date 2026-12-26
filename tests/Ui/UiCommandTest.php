<?php

use STS\Keep\Tests\Support\Console;
use Symfony\Component\Process\Process;

/** Starts the real command and waits for it to print its address. */
function startUi(string $directory, string $options, array $environment = []): array
{
    $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/bin/keep', 'ui', ...array_filter(explode(' ', $options))], $directory, $environment, timeout: 20);
    $process->start();
    $process->waitUntil(fn () => preg_match('~http://\S+~', $process->getOutput()) === 1);
    preg_match('~(http://127\.0\.0\.1:\d+)/#([A-Za-z0-9_-]+)~', $process->getOutput(), $address);

    return [$process, $address[1] ?? '', $address[2] ?? ''];
}

function askUi(string $address, string $token): string|false
{
    return @file_get_contents("{$address}/api/overview", false, stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\nX-Keep-Token: {$token}",
        'content' => '{}',
    ]]));
}

it('serves the project until you press Ctrl+C', function () {
    [$process, $address, $token] = startUi(projectDirectory(['store' => 'sops', 'environments' => ['local' => (object) []], 'keys' => ['API_KEY' => (object) []]]), '--no-open');

    expect(strlen($token))->toBeGreaterThanOrEqual(43)
        ->and(file_get_contents($address))->toContain('<!doctype html>')
        ->and(askUi($address, 'wrong'))->toBeFalse()
        ->and(json_decode(askUi($address, $token), true)['keys'][0]['states'])->toBe(['local' => 'missing']);

    $process->signal(SIGINT);

    expect($process->wait())->toBe(0);
});

it('uses a new token each time', function () {
    $directory = projectDirectory(['store' => 'sops', 'environments' => ['local' => (object) []]]);
    [$one, , $first] = startUi($directory, '--no-open');
    [$two, , $second] = startUi($directory, '--no-open');
    $one->stop();
    $two->stop();

    expect($first)->not->toBe($second);
});

it('opens the browser without putting the token in a command other people can see', function () {
    $programs = temporaryDirectory();
    file_put_contents("{$programs}/open", "#!/bin/sh\necho \"\$@\" > '{$programs}/arguments'\ncp -p \"\$1\" '{$programs}/page'\n");
    chmod("{$programs}/open", 0700);

    [$process, $address, $token] = startUi(
        projectDirectory(['store' => 'sops', 'environments' => ['local' => (object) []]]),
        '',
        ['PATH' => "{$programs}:".getenv('PATH')],
    );

    for ($i = 0; $i < 100 && ! is_file("{$programs}/page"); $i++) {
        usleep(20_000);
    }

    $file = trim(file_get_contents("{$programs}/arguments"));

    expect($file)->not->toContain($token)
        ->and(file_get_contents("{$programs}/page"))->toContain("{$address}/#{$token}")
        ->and(fileperms("{$programs}/page") & 0777)->toBe(0600);

    $process->signal(SIGINT);
    $process->wait();

    expect(is_file($file))->toBeFalse();
})->skip(PHP_OS_FAMILY !== 'Darwin', 'Keep only opens the browser itself on macOS.');

it('explains what is wrong before it starts', function (string $options, array $project, string $says) {
    $console = new Console($project === [] ? temporaryDirectory() : projectDirectory($project));

    expect($console->run("ui --no-open {$options}"))->toBe(1)
        ->and($console->err)->toContain($says);
})->with([
    'no project' => ['', [], 'keep init'],
    'a port that is not a number' => ['--port=http', ['app' => 'acme'], 'Choose a port'],
    'a port that does not exist' => ['--port=70000', ['app' => 'acme'], 'Choose a port'],
]);
