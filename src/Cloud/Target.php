<?php

declare(strict_types=1);

namespace STS\Keep\Cloud;

use SensitiveParameter;

/** An environment found on Laravel Cloud, with a login that can open it. */
final readonly class Target
{
    /** @param string $name says exactly which app and environment this is */
    public function __construct(public string $id, #[SensitiveParameter] public string $token, public string $name) {}
}
