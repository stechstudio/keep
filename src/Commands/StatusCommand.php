<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use STS\Keep\KeyState;
use STS\Keep\Overview;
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
        $overview = Overview::of($this->keep);
        $rows = $overview->states;

        foreach ($overview->locked as $name => $why) {
            $this->note("[{$name}] is locked. {$why}");
        }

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

    private function label(KeyState $state): string
    {
        return $state === KeyState::Unset ? '-' : $state->value;
    }
}
