<?php

declare(strict_types=1);

namespace STS\Keep\Tests\Support;

use STS\Keep\Stores\Store;

/** Commits after every change, the way a team would, because the history of SOPS files is their git history. */
final readonly class CommittingStore implements Store
{
    public function __construct(private SopsProject $project, private Store $store) {}

    public function names(array $expected = []): array
    {
        return $this->store->names($expected);
    }

    public function read(array $expected = []): array
    {
        return $this->store->read($expected);
    }

    public function set(string $key, string $value): ?string
    {
        $note = $this->store->set($key, $value);
        $this->project->commit("Set {$key}");

        return $note;
    }

    public function delete(string $key): void
    {
        $this->store->delete($key);
        $this->project->commit("Delete {$key}");
    }

    public function history(string $key): array
    {
        return $this->store->history($key);
    }

    public function deleteWarning(): string
    {
        return $this->store->deleteWarning();
    }
}
