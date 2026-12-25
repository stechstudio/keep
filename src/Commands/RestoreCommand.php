<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;

#[AsCommand('restore', 'Bring back an earlier value')]
final class RestoreCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('key', InputArgument::REQUIRED, 'The key to restore')
            ->addArgument('to', InputArgument::REQUIRED, 'The version to bring back, from keep history')
            ->addEnvironmentOption()
            ->addYesOption();
    }

    protected function handle(): int
    {
        $key = (string) $this->input->getArgument('key');
        $version = (string) $this->input->getArgument('to');
        $environment = $this->environment();

        $this->confirmProtected($environment, "restore [{$key}]");

        $this->note($environment->restore($key, $version));

        $this->note("Restored [{$key}] in [{$environment->name()}] to version [{$version}].");

        return self::SUCCESS;
    }
}
