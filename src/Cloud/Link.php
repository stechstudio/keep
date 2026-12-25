<?php

declare(strict_types=1);

namespace STS\Keep\Cloud;

/** The Laravel Cloud environment that keep.json connects an environment to. */
final readonly class Link
{
    /**
     * @param  string  $app  a name, slug or ID
     * @param  string  $environment  a name, slug or ID
     */
    public function __construct(public string $app, public string $environment) {}
}
