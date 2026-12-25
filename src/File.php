<?php

declare(strict_types=1);

namespace STS\Keep;

use STS\Keep\Exceptions\StoreFailed;

/** Files that are always whole: the new content replaces the old in one step. */
final class File
{
    /** @param int|null $mode null keeps the permissions a file has */
    public static function write(string $path, string $content, ?int $mode = null): void
    {
        $path = self::target($path);
        $temporary = self::stage($path, $content, $mode);

        if (! @rename($temporary, $path)) {
            unlink($temporary);

            throw self::failed($path);
        }
    }

    /**
     * Writes all of these files. If one fails, the others are put back.
     *
     * @param  array<string, string>  $files  content by path
     */
    public static function writeAll(array $files): void
    {
        $temporaries = [];
        $before = [];

        try {
            // Most problems, such as a full disk, show up here, before anything has changed.
            foreach ($files as $path => $content) {
                $path = self::target($path);
                $temporaries[$path] = self::stage($path, $content);
            }

            foreach ($temporaries as $path => $temporary) {
                $old = is_file($path) ? @file_get_contents($path) : null;

                if ($old === false || ! @rename($temporary, $path)) {
                    throw self::failed($path);
                }

                $before[$path] = $old;
            }
        } catch (StoreFailed $e) {
            $stuck = array_keys(array_filter($before, fn (?string $old, string $path) => ! self::putBack($path, $old), ARRAY_FILTER_USE_BOTH));

            throw $stuck === [] ? $e : new StoreFailed("{$e->getMessage()} These files have already changed. Bring them back from git: ".implode(', ', $stuck), previous: $e);
        } finally {
            array_map(unlink(...), array_filter($temporaries, is_file(...)));
        }
    }

    /** @return string a file with the new content, next to the old one */
    private static function stage(string $path, string $content, ?int $mode = null): string
    {
        $directory = dirname($path);
        $temporary = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        $mode ??= is_file($path) ? fileperms($path) & 0777 : 0666 & ~umask();

        if ((! is_dir($directory) && ! @mkdir($directory, recursive: true) && ! is_dir($directory))
            || @file_put_contents($temporary, $content) !== strlen($content)
            || ! @chmod($temporary, $mode)) {
            @unlink($temporary);

            throw self::failed($path);
        }

        return $temporary;
    }

    private static function putBack(string $path, ?string $content): bool
    {
        if ($content === null) {
            return @unlink($path);
        }

        try {
            self::write($path, $content);

            return true;
        } catch (StoreFailed) {
            return false;
        }
    }

    /** Writes through a link, so the link stays. */
    private static function target(string $path): string
    {
        return is_link($path) ? (realpath($path) ?: $path) : $path;
    }

    private static function failed(string $path): StoreFailed
    {
        return new StoreFailed("Can't write to [{$path}].");
    }
}
