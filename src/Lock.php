<?php

declare(strict_types=1);

namespace STS\Keep;

use Closure;
use STS\Keep\Exceptions\StoreFailed;

/** Lets one Keep at a time change the files of a project. */
final class Lock
{
    /** @var array<string, true> folders this process has locked */
    private static array $held = [];

    /**
     * Waits for its turn, then does the work. The folder itself is locked, so no lock file is left behind.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function on(string $directory, Closure $work): mixed
    {
        $directory = realpath($directory) ?: $directory;

        // Windows can't lock a folder.
        if (isset(self::$held[$directory]) || PHP_OS_FAMILY === 'Windows') {
            return $work();
        }

        $handle = @fopen($directory, 'r');

        if ($handle === false || ! flock($handle, LOCK_EX)) {
            throw new StoreFailed("Can't lock [{$directory}], so nothing was changed.");
        }

        self::$held[$directory] = true;

        try {
            return $work();
        } finally {
            unset(self::$held[$directory]);
            // Programs started meanwhile share the lock, so closing it here wouldn't be enough.
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
