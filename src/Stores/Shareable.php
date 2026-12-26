<?php

declare(strict_types=1);

namespace STS\Keep\Stores;

use STS\Keep\Exceptions\Locked;

/** A store that keeps its own list of who can open an environment. */
interface Shareable
{
    /** @return array<string, ?string> the name of each person, by public key */
    public function people(): array;

    /**
     * Tells whether this machine's key is on the list, even when there are no values to try it on.
     *
     * @throws Locked if it isn't
     */
    public function ensureMember(): void;

    /**
     * Adds someone and encrypts every value for the new list.
     *
     * @throws Locked if this machine can't open the values
     */
    public function grant(string $key, ?string $name): void;

    /**
     * Removes someone and encrypts every value for the new list.
     *
     * @param  string  $who  a name or a public key
     * @return list<string> the keys that person has seen, which need new values
     *
     * @throws Locked if this machine can't open the values
     */
    public function revoke(string $who): array;

    /** @return list<string> keys encrypted for different people than the list names */
    public function outdated(): array;
}
