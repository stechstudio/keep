<?php

declare(strict_types=1);

namespace STS\Keep;

use Closure;
use STS\Keep\Exceptions\KeepException;
use STS\Keep\Exceptions\KeyNotFound;
use STS\Keep\Exceptions\Locked;
use STS\Keep\Exceptions\LoginExpired;
use STS\Keep\Exceptions\MissingKeys;
use STS\Keep\Exceptions\NotDeployable;
use STS\Keep\Exceptions\StoreFailed;
use STS\Keep\Exceptions\UnwritableValue;
use STS\Keep\Stores\Shareable;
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

    /** Reads this environment alone, to find out whether this login can. */
    public function ensureOpen(): void
    {
        $store = $this->store();
        $store->read($this->expected());

        if ($store instanceof Shareable) {
            $store->ensureMember();
        }
    }

    /** @return array<string, Value> */
    public function values(): array
    {
        $values = $this->parent?->values() ?? [];

        foreach ($this->store()->read($this->expected()) as $key => $value) {
            $values[$key] = new Value((string) $key, $value, $this->name());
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

    /**
     * @param  array<string, mixed>  $names  values or names already read, by key
     * @return list<string> required keys that aren't among them
     */
    public function missingFrom(array $names): array
    {
        $required = array_filter($this->project->keys(), fn (KeyRule $rule) => $rule->requiredIn($this->definition));

        return array_keys(array_diff_key($required, $names));
    }

    /**
     * Someone may have stored a value without Keep, under a name that no app can read.
     *
     * @param  array<array-key, string>  $names  each key and the environment that holds it
     * @return list<string> what is wrong and how to fix it
     */
    public function unusableNames(array $names): array
    {
        $unusable = array_filter($names, fn (int|string $key) => ! KeyRule::validName((string) $key), ARRAY_FILTER_USE_KEY);

        return array_map(
            fn (int|string $key, string $from) => "[{$key}] in [{$from}] can't be an environment variable, because of its name. Remove it with: keep delete {$key} --env={$from}.",
            array_keys($unusable),
            $unusable,
        );
    }

    /** @return array<string, KeyState> every listed or stored key */
    public function states(): array
    {
        $names = $this->names();
        $states = array_map(fn (string $from) => $from === $this->name() ? KeyState::Set : KeyState::Inherited, $names);

        foreach ($this->project->keys() as $key => $rule) {
            $states[$key] ??= $rule->requiredIn($this->definition) ? KeyState::Missing : KeyState::Unset;
        }

        ksort($states);

        return $states;
    }

    public function ensureDeployable(): void
    {
        if (! $this->definition->deployable) {
            throw new NotDeployable("[{$this->name()}] is only for sharing values: keep.json says it isn't deployable. Use an environment that extends it.");
        }
    }

    /**
     * Everything an app needs to start, or an exception that says why not.
     *
     * @param  array<string, mixed>  $present  keys the app already has from somewhere else
     * @return array<string, string>
     */
    public function deployableValues(array $present = []): array
    {
        $this->ensureDeployable();

        $stored = $this->values();
        $values = array_map(fn (Value $value) => $value->value, $stored);
        $missing = $this->missingFrom($values + $present);

        if ($missing !== []) {
            throw new MissingKeys("[{$this->name()}] is missing: ".implode(', ', $missing).'. Nothing was changed.');
        }

        // Someone may have stored a value without Keep.
        foreach ($stored as $value) {
            $this->ensureStorable($value->key, $value->value);
        }

        $unusable = $this->unusableNames(array_map(fn (Value $value) => $value->from, $stored));

        if ($unusable !== []) {
            throw new UnwritableValue(implode(' ', $unusable).' Nothing was changed.');
        }

        return $values;
    }

    /** Lists keys in keep.json without giving them a value. */
    public function register(string ...$keys): void
    {
        $rules = array_map(fn (string $key) => new KeyRule($key), $keys);

        $this->alone(function () use ($rules) {
            $this->project->ensureStillHidden(...$rules);
            $this->project->addKeys(...$rules);
        });
    }

    /**
     * @param  array<string, mixed>|null  $names  names already read, by key
     * @return list<string> stored keys that keep.json doesn't list
     */
    public function undeclared(?array $names = null): array
    {
        return array_keys(array_diff_key($names ?? $this->names(), $this->project->keys()));
    }

    /**
     * Stores the value, then lists the key in keep.json if it's new.
     *
     * @param  KeyRule|null  $rule  settings for a new key; one that's already listed keeps its own
     * @return string|null something the person should know, such as a cost
     */
    public function set(string $key, string $value, ?KeyRule $rule = null): ?string
    {
        $rule ??= new KeyRule($key);
        array_map($this->project->environment(...), $rule->only);
        $this->ensureStorable($key, $value);

        return $this->alone(function () use ($key, $value, $rule) {
            $this->project->ensureStillHidden($rule);
            $note = $this->store()->set($key, $value);
            $this->project->addKeys($rule);

            return $note;
        });
    }

    /** Refuses a value that can't reach an app unchanged. */
    public function ensureStorable(string $key, string $value): void
    {
        if (KeyRule::reserved($key)) {
            throw new UnwritableValue("[{$key}] can't reach the app, because PHP or Keep uses that name itself. Choose another name.");
        }

        if (! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            throw new UnwritableValue("The value for [{$key}] isn't plain text. Encode it first, for example with base64.");
        }
    }

    /** What a person should know before they delete a value. */
    public function deleteWarning(): string
    {
        return $this->store()->deleteWarning();
    }

    public function delete(string $key): void
    {
        if (! $this->deleteOwn($key)) {
            throw $this->notHere($key);
        }
    }

    /** Deletes the value held here. Returns false if there isn't one. */
    public function deleteOwn(string $key): bool
    {
        try {
            $this->alone(fn () => $this->store()->delete($key));

            return true;
        } catch (KeyNotFound) {
            return false;
        }
    }

    /** @return non-empty-list<Version> newest first */
    public function history(string $key): array
    {
        try {
            return $this->store()->history($key);
        } catch (KeyNotFound) {
            throw $this->notHere($key);
        }
    }

    /** @return string|null something the person should know, such as a cost */
    public function restore(string $key, string $version): ?string
    {
        return $this->alone(function () use ($key, $version) {
            foreach ($this->history($key) as $earlier) {
                if ($earlier->id === $version) {
                    return $this->set($key, $earlier->value ?? throw new Locked("This machine can't open version [{$version}] of [{$key}]."));
                }
            }

            throw new KeyNotFound("[{$key}] has no version [{$version}] in [{$this->name()}]. Run keep history to see them.");
        });
    }

    /** Whether Keep itself holds the list of who can open this. */
    public function shareable(): bool
    {
        return $this->store() instanceof Shareable;
    }

    /** Who can open this environment, for stores where Keep holds that list. */
    public function access(): Shareable
    {
        $store = $this->store();

        return $store instanceof Shareable
            ? $store
            : throw new StoreFailed('AWS decides who can open an environment in this project. Run keep access:template, then give each person a policy from it.');
    }

    /** What's wrong with who can open this environment's files, in stores where Keep holds that list. */
    public function accessProblem(): ?string
    {
        $store = $this->store();
        $people = $store instanceof Shareable ? $store->people() : [];
        $outdated = $store instanceof Shareable && $people !== [] ? $store->outdated() : [];

        return $outdated === [] ? null : "These values in [{$this->name()}] are encrypted for other people than the list shows: ".implode(', ', $outdated)
            .". That can happen after a merge. Check the list of people, then have someone who can open them run: vendor/bin/keep grant {$this->name()} ".array_key_first($people);
    }

    private function notHere(string $key): KeyNotFound
    {
        try {
            $from = $this->parent?->names()[$key] ?? null;
        } catch (Locked|LoginExpired) {
            $from = null;
        }

        return new KeyNotFound($from === null
            ? "[{$key}] has no value in [{$this->name()}]."
            : "[{$this->name()}] takes [{$key}] from [{$from}]. Use --env={$from}.");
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

    /**
     * Makes a change while no other Keep in this folder makes one, so the web UI never replaces a value
     * that a command is just saving.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public function alone(Closure $change): mixed
    {
        return Lock::on($this->project->directory, $change);
    }

    private function store(): Store
    {
        return $this->store ??= $this->stores->make($this->project, $this->definition);
    }
}
