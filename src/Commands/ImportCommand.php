<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use STS\Keep\EnvFile;
use STS\Keep\Exceptions\CommandFailed;
use STS\Keep\ImportPlan;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

use function Laravel\Prompts\multiselect;

#[AsCommand('import', 'Load a .env file into an environment')]
final class ImportCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('file', InputArgument::REQUIRED, 'The file to load', suggestedValues: fn (CompletionInput $input) => glob($input->getCompletionValue().'*') ?: [])
            ->addEnvironmentOption()
            ->addYesOption()
            ->addOption('overwrite', null, InputOption::VALUE_NONE, 'Replace values that are already set')
            ->addOption('keep-blank', null, InputOption::VALUE_NONE, 'Store blank lines as blank values')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would happen and change nothing');
    }

    protected function handle(): int
    {
        $path = (string) $this->input->getArgument('file');
        $content = is_file($path) ? @file_get_contents($path) : false;

        if ($content === false) {
            throw new CommandFailed("Can't read [{$path}].");
        }

        $file = EnvFile::parse($content);
        $environment = $this->environment();
        $dryRun = (bool) $this->input->getOption('dry-run');

        if (! $dryRun) {
            $this->confirmProtected($environment, "import [{$path}]");
        }

        $make = fn () => ImportPlan::make($file, $environment->values(), $environment->name(), (bool) $this->input->getOption('overwrite'));
        $plan = $make();
        $blank = $this->blank($plan, $dryRun);

        if (! $dryRun) {
            // Look again now that nobody else can save, or this could replace a value that is newer than the plan.
            [$plan, $notes] = $environment->alone(function () use ($make, $blank, $environment) {
                $plan = $make()->keepBlank($blank);

                return [$plan, $plan->apply($environment)];
            });

            array_map($this->note(...), $notes);
        } else {
            $plan = $plan->keepBlank($blank);
        }

        $this->report($plan, $environment->name(), $dryRun);

        return self::SUCCESS;
    }

    /** @return list<string> names that should be blank on purpose */
    private function blank(ImportPlan $plan, bool $dryRun): array
    {
        if ($this->input->getOption('keep-blank')) {
            return $plan->blank;
        }

        if ($plan->blank === [] || $dryRun || ! $this->interactive()) {
            return [];
        }

        return array_map(strval(...), array_values(multiselect(
            'These are blank in the file. Which ones should be blank on purpose?',
            $plan->blank,
            hint: "The rest won't be set.",
        )));
    }

    private function report(ImportPlan $plan, string $environment, bool $dryRun): void
    {
        $lines = [
            ($dryRun ? 'Would set' : 'Set')." in [{$environment}]" => array_keys($plan->set),
            'Already the same' => $plan->same,
            'Left alone, because another value is set (use --overwrite)' => $plan->different,
            'Not set, because the file has a blank (use --keep-blank)' => $plan->blank,
            "Skipped, because Keep can't use the name" => $plan->unusable,
        ];

        foreach (array_filter($lines) as $label => $keys) {
            $this->note("{$label}: ".implode(', ', $keys).'.');
        }

        if ($dryRun) {
            $this->note('Nothing was changed.');
        }
    }
}
