<?php

declare(strict_types=1);

namespace STS\Keep;

use STS\Keep\Exceptions\KeepException;
use STS\Keep\Exceptions\KeyNotFound;
use STS\Keep\Exceptions\Locked;
use STS\Keep\Exceptions\LoginExpired;
use STS\Keep\Exceptions\UnwritableValue;
use STS\Keep\Stores\Store;
use STS\Keep\Stores\StoreFactory;
use STS\Keep\Stores\Version;

/** One environment's values, on top of its parent's. */
final class Environment
{
    private ?Store $store = null;

    public function __construct(
        public readonly EnvironmentDefinition $definition,
        public readonly ?self $parent,
        private readonly Project $project,
        private readonly StoreFactory $stores,
    ) {}

    public function name(): string
    {
        return $this->definition->name;
    }

    /** @return array<string, Value> */
    public function values(): array
    {
        $values = $this->parent?->values() ?? [];

        foreach ($this->store()->read($this->expected()) as $key => $value) {
            $values[$key] = new Value($key, $value, $this->name());
        }

        ksort($values);

        return $values;
    }

    public function value(string $key): Value
    {
        return $this->values()[$key] ?? throw new KeyNotFound("[{$key}] has no value in [{$this->name()}].");
    }

    /** @return array<string, string> each key and the environment that holds it */
    public function names(): array
    {
        $names = array_replace($this->parent?->names() ?? [], array_fill_keys($this->ownNames(), $this->name()));

        ksort($names);

        return $names;
    }

    /** @return list<string> required keys with no value */
    public function missing(): array
    {
        return $this->missingFrom($this->names());
    }

    /**
     * @param  array<string, mixed>  $names  values or names already read, by key
     * @return list<string>
     */
    public function missingFrom(array $names): array
    {
        $required = array_filter($this->project->keys(), fn (KeyRule $rule) => $rule->requiredIn($this->definition));

        return array_keys(array_diff_key($required, $names));
    }

    /** @return list<string> stored keys that keep.json doesn't list */
    public function undeclared(): array
    {
        return array_keys(array_diff_key($this->names(), $this->project->keys()));
    }

    /** Stores the value, then lists the key in keep.json if it's new or a rule is given. */
    public function set(string $key, string $value, ?KeyRule $rule = null): void
    {
        $rule ??= $this->project->keys()[$key] ?? new KeyRule($key);
        array_map($this->project->environment(...), $rule->only);

        if (! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            throw new UnwritableValue("The value for [{$key}] isn't plain text. Encode it first, for example with base64.");
        }

        $this->store()->set($key, $value);

        if ($rule != ($this->project->keys()[$key] ?? null)) {
            $this->project->addKey($rule);
        }
    }

    public function delete(string $key): void
    {
        if ($this->deleteOwn($key)) {
            return;
        }

        $from = $this->parent?->names()[$key] ?? null;

        throw new KeyNotFound($from === null
            ? "[{$key}] has no value in [{$this->name()}]."
            : "[{$this->name()}] takes [{$key}] from [{$from}]. Delete it there.");
    }

    /** Deletes the value held here. Returns false if there isn't one. */
    public function deleteOwn(string $key): bool
    {
        try {
            $this->store()->delete($key);

            return true;
        } catch (KeyNotFound) {
            return false;
        }
    }

    /** @return non-empty-list<Version> newest first */
    public function history(string $key): array
    {
        return $this->store()->history($key);
    }

    /** @return list<string> */
    private function ownNames(): array
    {
        try {
            return $this->store()->names($this->expected());
        } catch (Locked|LoginExpired $locked) {
            // Someone who can't open this environment may still be allowed to see its names.
            try {
                return $this->stores->make($this->project, $this->definition, defaultLogin: true)->names($this->expected());
            } catch (KeepException) {
                throw $locked;
            }
        }
    }

    /** @return list<string> */
    private function expected(): array
    {
        return array_keys($this->project->keys());
    }

    private function store(): Store
    {
        return $this->store ??= $this->stores->make($this->project, $this->definition);
    }
}
