<?php

use Symfony\Component\Process\Process;

it('runs as a program', function () {
    $process = new Process([PHP_BINARY, dirname(__DIR__).'/bin/keep', '--version']);
    $process->run();

    expect($process->getExitCode())->toBe(0)
        ->and($process->getOutput())->toStartWith('Keep ')
        ->and($process->getErrorOutput())->toBe('');
});
