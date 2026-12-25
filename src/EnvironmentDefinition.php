<?php

declare(strict_types=1);

namespace STS\Keep;

/** One environment's settings, with everything it takes from its parent filled in. */
final readonly class EnvironmentDefinition
{
    public function __construct(
        public string $name,
        public ?string $parent = null,
        public bool $protected = false,
        public bool $deployable = true,
        public ?string $region = null,
        public ?string $account = null,
    ) {}
}
