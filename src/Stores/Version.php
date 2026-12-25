<?php

declare(strict_types=1);

namespace STS\Keep\Stores;

use DateTimeImmutable;

/** One earlier or current value of a key. */
final readonly class Version
{
    public function __construct(
        public string $id,
        public ?string $value,
        public ?DateTimeImmutable $changedAt = null,
        public ?string $changedBy = null,
    ) {}
}
