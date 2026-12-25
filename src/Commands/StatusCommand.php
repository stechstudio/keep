<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use STS\Keep\Exceptions\Locked;
use STS\Keep\Exceptions\LoginExpired;
use STS\Keep\KeyState;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('status', 'Show which keys are set in every environment')]
final class StatusCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Print JSON');
    }

    protected function handle(): int
    {
        $rows = $this->states();

        if ($this->input->getOption('json')) {
            $this->json((object) $rows);
        } elseif ($rows === []) {
            $this->note('There are no keys yet. Add one with keep set.');
        } else {
            $this->table(
                ['Key', ...array_keys($this->keep->project()->environments())],
                array_map(
                    fn (string $key, array $states) => [$key, ...array_values(array_map($this->label(...), $states))],
                    array_keys($rows),
                    $rows,
                ),
            );
        }

        $undeclared = array_keys(array_diff_key($rows, $this->keep->project()->keys()));

        if ($undeclared !== []) {
            $this->note("keep.json doesn't list: ".implode(', ', $undeclared).'.');
        }

        return self::SUCCESS;
    }

    /** @return array<string, array<string, KeyState>> state by key, then by environment */
    private function states(): array
    {
        $byEnvironment = [];

        foreach ($this->keep->environments() as $environment) {
            try {
                $byEnvironment[$environment->name()] = $environment->states();
            } catch (Locked|LoginExpired $e) {
                $this->note("[{$environment->name()}] is locked. {$e->getMessage()}");
                $byEnvironment[$environment->name()] = null;
            }
        }

        $keys = array_replace($this->keep->project()->keys(), ...array_values(array_filter($byEnvironment)));
        ksort($keys);

        return array_map(
            fn (string $key) => array_map(
                fn (?array $states) => $states === null ? KeyState::Locked : $states[$key] ?? KeyState::Unset,
                $byEnvironment,
            ),
            array_combine(array_keys($keys), array_keys($keys)),
        );
    }

    private function label(KeyState $state): string
    {
        return $state === KeyState::Unset ? '-' : $state->value;
    }
}
