<?php

declare(strict_types=1);

namespace STS\Keep\Stores\Aws;

use STS\Keep\Exceptions\UnwritableValue;

/** AWS can't store an empty value, so a marker stands in for it. */
final class Blank
{
    public const MARKER = '__keep_blank__';

    public static function encode(string $key, string $value): string
    {
        return match ($value) {
            self::MARKER => throw new UnwritableValue("The value for [{$key}] is the text Keep uses to mark a blank. Choose another."),
            '' => self::MARKER,
            default => $value,
        };
    }

    public static function decode(string $value): string
    {
        return $value === self::MARKER ? '' : $value;
    }
}
