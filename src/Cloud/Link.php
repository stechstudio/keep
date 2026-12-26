<?php

declare(strict_types=1);

namespace STS\Keep\Cloud;

/** The Laravel Cloud environment that keep.json connects an environment to. */
final readonly class Link
{
    public function __construct(public Reference $app, public Reference $environment) {}
}
