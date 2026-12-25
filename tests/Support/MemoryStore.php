<?php

declare(strict_types=1);

namespace STS\Keep\Tests\Support;

use Closure;
use DateTimeImmutable;
use STS\Keep\Exceptions\KeepException;
use STS\Keep\Exceptions\KeyNotFound;
use STS\Keep\Exceptions\Locked;
use STS\Keep\Exceptions\StoreFailed;
use STS\Keep\Stores\Store;
use STS\Keep\Stores\Version;

/** Keeps values in memory, so tests of everything above the store run without one. */
final class MemoryStore implements Store
{
    /** @var array<string, non-empty-list<Version>> */
    private array $versions = [];

    public bool $locked = false;

    public ?KeepException $failure = null;

    /** @var Closure(): void|null runs whenever someone looks at a history */
    public ?Closure $onHistory = null;

    /** How many more values it takes before it breaks. */
    public ?int $failAfter = null;

    public function names(array $expected = []): array
    {
        $this->open();

        return array_keys($this->versions);
    }

    public function read(array $expected = []): array
    {
        $this->open();

        return array_map(fn (array $versions) => $versions[0]->value, $this->versions);
    }

    public function set(string $key, string $value): ?string
    {
        $this->open();

        if ($this->failAfter !== null && $this->failAfter-- === 0) {
            throw new StoreFailed('The store broke.');
        }

        $versions = $this->versions[$key] ?? [];
        $this->versions[$key] = [new Version((string) (count($versions) + 1), $value, new DateTimeImmutable, 'tester'), ...$versions];
        ksort($this->versions);

        return null;
    }

    public function delete(string $key): void
    {
        $this->history($key);
        unset($this->versions[$key]);
    }

    public function deleteWarning(): string
    {
        return 'Gone for good.';
    }

    public function history(string $key): array
    {
        $this->open();

        if ($this->onHistory !== null) {
            ($this->onHistory)();
        }

        return $this->versions[$key] ?? throw new KeyNotFound("There is no value for [{$key}].");
    }

    private function open(): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        if ($this->locked) {
            throw new Locked("This login can't open it.");
        }
    }
}
