<?php

declare(strict_types=1);

namespace STS\Keep;

final readonly class Value
{
    /** @param string $from the environment that holds it, which may be the parent */
    public function __construct(
        public string $key,
        public string $value,
        public string $from,
    ) {}
}
