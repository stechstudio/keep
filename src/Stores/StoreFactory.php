<?php

declare(strict_types=1);

namespace STS\Keep\Stores;

use STS\Keep\EnvironmentDefinition;
use STS\Keep\Project;

interface StoreFactory
{
    /** @param bool $defaultLogin use this machine's default login instead of the environment's own */
    public function make(Project $project, EnvironmentDefinition $environment, bool $defaultLogin = false): Store;
}
