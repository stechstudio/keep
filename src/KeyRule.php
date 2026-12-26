<?php

declare(strict_types=1);

namespace STS\Keep;

use STS\Keep\Exceptions\InvalidProject;

/** A name the app expects, and where it expects it. */
final readonly class KeyRule
{
    /** @param list<string> $only */
    public function __construct(
        public string $name,
        public bool $plain = false,
        public bool $optional = false,
        public array $only = [],
    ) {
        if (self::reserved($name)) {
            throw new InvalidProject("[{$name}] can't be used as a key, because PHP or Keep uses that name itself.");
        }

        if (! self::validName($name)) {
            throw new InvalidProject("[{$name}] can't be used as a key. Use letters, numbers and underscores, and don't start with a number.");
        }
    }

    public static function validName(string $name): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) === 1 && ! self::reserved($name);
    }

    /** PHP sets the first two itself and Keep sets the last, so an app might never see their value. */
    public static function reserved(string $name): bool
    {
        return in_array(strtolower($name), ['argc', 'argv', 'keep_env'], true);
    }

    public function requiredIn(EnvironmentDefinition $environment): bool
    {
        if (! $environment->deployable || $this->optional) {
            return false;
        }

        return $this->only === []
            || in_array($environment->name, $this->only, true)
            || in_array($environment->parent, $this->only, true);
    }

    /** @return array<string, bool|list<string>> */
    public function toArray(): array
    {
        return array_filter([
            'plain' => $this->plain,
            'optional' => $this->optional,
            'only' => $this->only,
        ]);
    }
}
