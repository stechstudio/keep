<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use STS\Keep\Environment;
use STS\Keep\Exceptions\Locked;
use STS\Keep\Exceptions\LoginExpired;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand('check', 'Fail if a required key has no value. Checks every deployable environment unless you choose one')]
final class CheckCommand extends Command
{
    protected function configure(): void
    {
        $this->addEnvironmentOption();
    }

    protected function handle(): int
    {
        $chosen = $this->chosenEnvironment();
        $chosen?->ensureDeployable();

        $environments = $chosen !== null
            ? [$chosen]
            : array_filter($this->keep->environments(), fn (Environment $environment) => $environment->definition->deployable);

        // Look at them all, so one run reports every problem.
        $failed = array_filter($environments, fn (Environment $environment) => ! $this->passes($environment));

        $problems = $this->accessProblems($environments);
        array_map($this->fail(...), $problems);

        if ($failed !== [] || $problems !== []) {
            return self::FAILURE;
        }

        $this->note('Every required key has a value.');

        return self::SUCCESS;
    }

    /**
     * @param  array<Environment>  $environments
     * @return array<string> one for each environment with files the wrong people can open
     */
    private function accessProblems(array $environments): array
    {
        $all = [];

        foreach ($environments as $environment) {
            $all[$environment->name()] = $environment;
            $all += $environment->parent === null ? [] : [$environment->parent->name() => $environment->parent];
        }

        return array_filter(array_map(fn (Environment $environment) => $environment->accessProblem(), $all));
    }

    private function passes(Environment $environment): bool
    {
        try {
            $names = $environment->names();
        } catch (Locked|LoginExpired $e) {
            $this->fail("[{$environment->name()}] can't be checked. {$e->getMessage()}");

            return false;
        }

        $missing = $environment->missingFrom($names);
        $unusable = $environment->unusableNames($names);

        if ($missing !== []) {
            $this->fail("[{$environment->name()}] is missing: ".implode(', ', $missing).'.');
        }

        array_map($this->fail(...), $unusable);

        return $missing === [] && $unusable === [];
    }
}
