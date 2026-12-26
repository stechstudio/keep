<?php

declare(strict_types=1);

namespace STS\Keep\Stores;

use STS\Keep\Exceptions\KeyNotFound;

/**
 * The values of one environment. It knows nothing about parents.
 *
 * Every method throws Locked, LoginExpired or StoreFailed rather than return less than everything.
 */
interface Store
{
    /**
     * @param  list<string>  $expected  names to look up even if the store's own listing leaves them out
     * @return list<string>
     */
    public function names(array $expected = []): array;

    /**
     * @param  list<string>  $expected  names to look up even if the store's own listing leaves them out
     * @return array<string, string>
     */
    public function read(array $expected = []): array;

    /** @return string|null something the person should know, such as a cost */
    public function set(string $key, string $value): ?string;

    /** @throws KeyNotFound */
    public function delete(string $key): void;

    /** What a person should know before they delete a value. */
    public function deleteWarning(): string;

    /**
     * @return non-empty-list<Version> newest first
     *
     * @throws KeyNotFound
     */
    public function history(string $key): array;
}
