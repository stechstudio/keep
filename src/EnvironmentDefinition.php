<?php

declare(strict_types=1);

namespace STS\Keep;

use STS\Keep\Cloud\Link;

/** One environment's settings, with everything it takes from its parent filled in. The Laravel Cloud link is never taken from a parent. */
final readonly class EnvironmentDefinition
{
    public function __construct(
        public string $name,
        public ?string $parent = null,
        public bool $protected = false,
        public bool $deployable = true,
        public ?string $region = null,
        public ?string $account = null,
        public ?Link $cloud = null,
    ) {}
}
