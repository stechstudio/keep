<?php

declare(strict_types=1);

namespace STS\Keep;

use STS\Keep\Exceptions\Locked;
use STS\Keep\Exceptions\LoginExpired;

/** Which keys are set in every environment, without their values. */
final readonly class Overview
{
    /**
     * @param  array<string, array<string, KeyState>>  $states  by key, then by environment
     * @param  array<string, string>  $locked  why each environment this login can't open is locked
     */
    private function __construct(public array $states, public array $locked) {}

    public static function of(Keep $keep): self
    {
        $byEnvironment = [];
        $locked = [];

        foreach ($keep->environments() as $environment) {
            try {
                $byEnvironment[$environment->name()] = $environment->states();
            } catch (Locked|LoginExpired $e) {
                $byEnvironment[$environment->name()] = null;
                $locked[$environment->name()] = $e->getMessage();
            }
        }

        $keys = array_replace($keep->project()->keys(), ...array_values(array_filter($byEnvironment)));
        ksort($keys);

        $states = [];

        foreach (array_keys($keys) as $key) {
            $states[$key] = array_map(
                fn (?array $states) => $states === null ? KeyState::Locked : $states[$key] ?? KeyState::Unset,
                $byEnvironment,
            );
        }

        return new self($states, $locked);
    }
}
