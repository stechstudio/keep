<?php

declare(strict_types=1);

namespace STS\Keep\Tests\Support;

use STS\Keep\EnvironmentDefinition;
use STS\Keep\Project;
use STS\Keep\Stores\Store;
use STS\Keep\Stores\StoreFactory;

final class MemoryStores implements StoreFactory
{
    /** @var array<string, MemoryStore> */
    public array $stores = [];

    /** @var array<string, MemoryStore> */
    public array $withDefaultLogin = [];

    public function make(Project $project, EnvironmentDefinition $environment, bool $defaultLogin = false): Store
    {
        return $defaultLogin
            ? $this->withDefaultLogin[$environment->name] ?? $this->store($environment->name)
            : $this->store($environment->name);
    }

    public ?string $account = null;

    public ?string $needs = null;

    public function accountId(string $app, string $region): ?string
    {
        return $this->account;
    }

    public function needs(string $store): ?string
    {
        return $this->needs;
    }

    public function store(string $environment): MemoryStore
    {
        return $this->stores[$environment] ??= new MemoryStore;
    }
}
