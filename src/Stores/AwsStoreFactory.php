<?php

declare(strict_types=1);

namespace STS\Keep\Stores;

use STS\Keep\EnvironmentDefinition;
use STS\Keep\Exceptions\StoreFailed;
use STS\Keep\Project;

final class AwsStoreFactory implements StoreFactory
{
    public function make(Project $project, EnvironmentDefinition $environment, bool $defaultLogin = false): Store
    {
        throw new StoreFailed("The store [{$project->store}] is not built yet.");
    }
}
