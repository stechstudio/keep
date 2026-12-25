<?php

use STS\Keep\Exceptions\StoreFailed;
use STS\Keep\File;

it('replaces several files, or none of them', function () {
    $directory = temporaryDirectory();
    file_put_contents($directory.'/a', 'old');
    mkdir($directory.'/in-the-way');

    expect(fn () => File::writeAll([$directory.'/a' => 'new', $directory.'/b' => 'new', $directory.'/in-the-way' => 'new']))
        ->toThrow(StoreFailed::class, 'in-the-way')
        ->and(file_get_contents($directory.'/a'))->toBe('old')
        ->and(scandir($directory))->toBe(['.', '..', 'a', 'in-the-way']);

    File::writeAll([$directory.'/a' => 'new', $directory.'/deep/b' => 'new']);

    expect(file_get_contents($directory.'/a').file_get_contents($directory.'/deep/b'))->toBe('newnew')
        ->and(scandir($directory))->toBe(['.', '..', 'a', 'deep', 'in-the-way']);
});
