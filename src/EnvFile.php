<?php

declare(strict_types=1);

namespace STS\Keep;

use Dotenv\Dotenv;
use Dotenv\Exception\ExceptionInterface;
use STS\Keep\Exceptions\UnwritableValue;

/** Reads and writes .env content with the same library Laravel uses to load it. */
final class EnvFile
{
    /** @return array<string, string> */
    public static function parse(string $content): array
    {
        try {
            $values = Dotenv::parse($content);
        } catch (ExceptionInterface) {
            // The library quotes the broken line, which may hold a secret. Don't pass it on.
            throw new UnwritableValue('This is not a valid .env file. Look for spaces outside quotes or a missing closing quote.');
        }

        return array_filter($values, is_string(...));
    }

    /** @param array<string, string> $values */
    public static function render(array $values): string
    {
        $content = '';

        foreach ($values as $key => $value) {
            $content .= self::line($key, $value);
        }

        // Each line reads back correctly on its own. Make sure they do together.
        if (self::parse($content) !== $values) {
            throw new UnwritableValue("These values can't be written to a .env file without changing them.");
        }

        return $content;
    }

    /**
     * Add the values a file doesn't have yet. Lines already there win, unless named in $take.
     *
     * @param  array<string, string>  $values
     * @param  list<string>  $take
     * @return array{content: string, added: list<string>, differs: list<string>}
     */
    public static function merge(string $existing, array $values, array $take = []): array
    {
        $present = self::parse($existing);
        $replace = array_intersect_key($values, array_flip($take), $present);
        $added = array_diff_key($values, $present);
        $differs = array_diff_assoc(array_intersect_key($values, $present), $present, $replace);

        $content = '';

        foreach (self::entries($existing) as $entry) {
            $key = preg_match('/^\s*(?:export\s+)?[\'"]?([\w.]+)[\'"]?\s*=/', $entry, $match) === 1 ? $match[1] : '';
            $content .= isset($replace[$key]) ? self::line($key, $replace[$key]) : $entry;
        }

        if ($added !== [] && $content !== '' && ! str_ends_with($content, "\n")) {
            $content .= "\n";
        }

        $content .= self::render($added);
        $result = self::parse($content);
        $wrong = array_keys(array_diff_assoc($replace + $added, $result) + array_diff_key($present, $result));

        if ($wrong !== []) {
            throw new UnwritableValue('Laravel would not read these correctly after the change: '.implode(', ', $wrong).'. Look for a quote without a partner, then try again.');
        }

        return [
            'content' => $content,
            'added' => array_keys($added),
            'differs' => array_keys($differs),
        ];
    }

    /** Put the content in place in one step. A link is replaced, not followed. */
    public static function write(string $path, string $content): void
    {
        $temporary = dirname($path).'/.keep-'.bin2hex(random_bytes(8));
        $mask = umask(0077);

        try {
            $written = @file_put_contents($temporary, $content) === strlen($content) && @rename($temporary, $path);
        } finally {
            umask($mask);

            if (is_file($temporary)) {
                unlink($temporary);
            }
        }

        if (! $written) {
            throw new UnwritableValue("Can't write to [{$path}]. Nothing was changed.");
        }
    }

    private static function line(string $key, string $value): string
    {
        $line = $key.'='.self::quote($value)."\n";

        if (! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0") || self::parse($line) !== [$key => $value]) {
            throw new UnwritableValue("The value of [{$key}] can't be written to a .env file without changing it.");
        }

        return $line;
    }

    private static function quote(string $value): string
    {
        if (preg_match('/^[A-Za-z0-9_.,:;\/@%+=~-]*$/D', $value) === 1) {
            return $value;
        }

        return '"'.strtr($value, ['\\' => '\\\\', '"' => '\\"', '$' => '\\$', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t']).'"';
    }

    /**
     * Split a file into entries, line breaks included, keeping a quoted value that spans lines in one piece.
     *
     * @return list<string>
     */
    private static function entries(string $content): array
    {
        $entries = [];
        $open = false;

        // The same line endings the library knows: \r\n, \n and \r.
        foreach (preg_split('/(?<=\n)|(?<=\r)(?!\n)/', $content, flags: PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
            $quotes = substr_count(str_replace(['\\\\', '\\"'], '', $line), '"');

            if ($open) {
                $entries[count($entries) - 1] .= $line;
                $open = $quotes === 0;

                continue;
            }

            $entries[] = $line;
            $open = $quotes === 1 && preg_match('/^[^#]*?="/', $line) === 1;
        }

        return $entries;
    }
}
