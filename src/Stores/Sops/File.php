<?php

declare(strict_types=1);

namespace STS\Keep\Stores\Sops;

use STS\Keep\Exceptions\StoreFailed;

/** Files that are always whole: the new content replaces the old in one step. */
final class File
{
    public static function write(string $path, string $content, int $mode = 0644): void
    {
        $directory = dirname($path);
        $temporary = $path.'.'.bin2hex(random_bytes(4)).'.tmp';

        if ((! is_dir($directory) && ! @mkdir($directory, recursive: true) && ! is_dir($directory))
            || @file_put_contents($temporary, $content) === false
            || ! @chmod($temporary, $mode)
            || ! @rename($temporary, $path)) {
            @unlink($temporary);

            throw new StoreFailed("Can't write to [{$path}].");
        }
    }
}
