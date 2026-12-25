<?php

declare(strict_types=1);

namespace STS\Keep\Stores;

use STS\Keep\EnvironmentDefinition;
use STS\Keep\Project;

interface StoreFactory
{
    /** @param bool $defaultLogin use this machine's default login instead of the environment's own */
    public function make(Project $project, EnvironmentDefinition $environment, bool $defaultLogin = false): Store;

    /** The account this machine's default login belongs to, or null if nobody is signed in. */
    public function accountId(string $app, string $region): ?string;

    /** What to run before this store can work, or null if nothing is missing. */
    public function needs(string $store): ?string;
}
