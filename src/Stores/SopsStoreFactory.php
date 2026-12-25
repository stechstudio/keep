<?php

declare(strict_types=1);

namespace STS\Keep\Stores;

use STS\Keep\EnvironmentDefinition;
use STS\Keep\Machine;
use STS\Keep\Project;
use STS\Keep\Stores\Sops\Key;
use STS\Keep\Stores\Sops\Program;

/** Opens an environment's SOPS files with the key this machine uses for it. */
final readonly class SopsStoreFactory implements StoreFactory
{
    public function __construct(private Key $key = new Key) {}

    public function make(Project $project, EnvironmentDefinition $environment, bool $defaultLogin = false): Store
    {
        return new SopsStore($project->directory, $environment->name, fn () => $this->key->for(Machine::load($project->app), $environment));
    }

    public function accountId(string $app, string $region): ?string
    {
        return null;
    }

    public function needs(string $store): ?string
    {
        return Program::find() === null ? 'vendor/bin/keep sops:install' : null;
    }
}
