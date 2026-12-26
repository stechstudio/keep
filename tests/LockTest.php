<?php

use STS\Keep\Exceptions\StoreFailed;
use STS\Keep\Lock;
use Symfony\Component\Process\Process;

it('makes other processes wait, and lets its own work nest', function () {
    $directory = temporaryDirectory();
    $wait = 'require $argv[1]; STS\Keep\Lock::on($argv[2], fn () => print("got it"));';
    $other = new Process([PHP_BINARY, '-r', $wait, '--', dirname(__DIR__).'/vendor/autoload.php', $directory]);

    $result = Lock::on($directory, function () use ($directory, $other) {
        $other->start();
        usleep(400_000);

        return Lock::on($directory, fn () => $other->getOutput());
    });

    $other->wait();

    expect($result)->toBe('')
        ->and($other->getOutput())->toBe('got it')
        ->and(scandir($directory))->toBe(['.', '..']);
});

it('lets go when the work fails', function () {
    $directory = temporaryDirectory();

    expect(fn () => Lock::on($directory, fn () => throw new StoreFailed('No.')))->toThrow(StoreFailed::class, 'No.')
        ->and(Lock::on($directory, fn () => 'again'))->toBe('again');

    $handle = fopen($directory, 'r');
    expect(flock($handle, LOCK_EX | LOCK_NB))->toBeTrue();
});
