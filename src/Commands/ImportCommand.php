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

        $plan = ImportPlan::make($file, $environment->values(), $environment->name(), (bool) $this->input->getOption('overwrite'));

        if ($this->input->getOption('keep-blank')) {
            $plan = $plan->keepBlank($plan->blank);
        } elseif ($plan->blank !== [] && ! $dryRun && $this->interactive()) {
            $plan = $plan->keepBlank(array_map(strval(...), array_values(multiselect(
                'These are blank in the file. Which ones should be blank on purpose?',
                $plan->blank,
                hint: "The rest won't be set.",
            ))));
        }

        if (! $dryRun) {
            array_map($this->note(...), $plan->apply($environment));
        }

        $this->report($plan, $environment->name(), $dryRun);

        return self::SUCCESS;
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
