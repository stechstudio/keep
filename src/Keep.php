<?php

declare(strict_types=1);

namespace STS\Keep;

use STS\Keep\Cloud\Client;
use STS\Keep\Exceptions\KeyNotFound;
use STS\Keep\Exceptions\Locked;
use STS\Keep\Exceptions\LoginExpired;
use STS\Keep\Stores\StoreFactory;

/** A project and its environments. */
final class Keep
{
    private ?Project $project = null;

    /** @var array<string, Environment> */
    private array $environments = [];

    public function __construct(
        public readonly string $directory,
        public readonly StoreFactory $stores,
        public readonly Client $cloud,
    ) {}

    public function project(): Project
    {
        return $this->project ??= Project::find($this->directory);
    }

    public function environment(string $name): Environment
    {
        if (isset($this->environments[$name])) {
            return $this->environments[$name];
        }

        $definition = $this->project()->environment($name);
        $parent = $definition->parent === null ? null : $this->environment($definition->parent);

        return $this->environments[$name] = new Environment($definition, $parent, $this->project(), $this->stores);
    }

    /** @return list<Environment> */
    public function environments(): array
    {
        return array_map($this->environment(...), array_keys($this->project()->environments()));
    }

    /**
     * Deletes a key from every environment, then from keep.json.
     *
     * @return list<string> environments this login couldn't open; keep.json still lists the key if there are any
     */
    public function deleteEverywhere(string $key): array
    {
        $deleted = false;
        $locked = [];

        foreach ($this->environments() as $environment) {
            try {
                $deleted = $environment->deleteOwn($key) || $deleted;
            } catch (Locked|LoginExpired) {
                $locked[] = $environment->name();
            }
        }

        if ($locked !== []) {
            return $locked;
        }

        $listed = isset($this->project()->keys()[$key]);

        if (! $deleted && ! $listed) {
            throw new KeyNotFound("[{$key}] has no value in any environment.");
        }

        if ($listed) {
            $this->project()->removeKey($key);
        }

        return [];
    }
}
