<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('diff', 'Compare two environments without showing values')]
final class DiffCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('first', InputArgument::REQUIRED, 'An environment', suggestedValues: $this->environmentNames())
            ->addArgument('second', InputArgument::REQUIRED, 'The environment to compare it with', suggestedValues: $this->environmentNames())
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print JSON');
    }

    protected function handle(): int
    {
        $first = $this->keep->environment((string) $this->input->getArgument('first'));
        $second = $this->keep->environment((string) $this->input->getArgument('second'));

        $left = $first->values();
        $right = $second->values();
        $rows = [];

        foreach (array_replace($left, $right) as $key => $value) {
            $rows[$key] = match (true) {
                ! isset($right[$key]) => "only in {$first->name()}",
                ! isset($left[$key]) => "only in {$second->name()}",
                $left[$key]->value === $right[$key]->value => 'same',
                default => 'different',
            };
        }

        ksort($rows);

        if ($this->input->getOption('json')) {
            $this->json((object) $rows);
        } else {
            $this->table(['Key', 'Difference'], array_map(fn (string $key, string $difference) => [$key, $difference], array_keys($rows), $rows));
        }

        return self::SUCCESS;
    }
}
