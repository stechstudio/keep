<?php

declare(strict_types=1);

namespace STS\Keep\Stores;

use STS\Keep\EnvironmentDefinition;
use STS\Keep\Project;

/** Opens whichever store the project's keep.json names. */
final readonly class ProjectStoreFactory implements StoreFactory
{
    public function __construct(
        private AwsStoreFactory $aws = new AwsStoreFactory,
        private SopsStoreFactory $sops = new SopsStoreFactory,
    ) {}

    public function make(Project $project, EnvironmentDefinition $environment, bool $defaultLogin = false): Store
    {
        return $this->for($project->store)->make($project, $environment, $defaultLogin);
    }

    public function accountId(string $app, string $region): ?string
    {
        return $this->aws->accountId($app, $region);
    }

    public function needs(string $store): ?string
    {
        return $this->for($store)->needs($store);
    }

    private function for(string $store): StoreFactory
    {
        return $store === 'sops' ? $this->sops : $this->aws;
    }
}
