<?php

declare(strict_types=1);

namespace STS\Keep\Cloud;

/** How keep.json points at an app or environment in Laravel Cloud. */
final readonly class Reference
{
    /** @param bool $isId whether this is an ID, and not a name or slug, which anyone can choose */
    public function __construct(public string $value, public bool $isId = false) {}

    public function describe(): string
    {
        return $this->isId ? "with the ID [{$this->value}]" : "named [{$this->value}]";
    }
}
