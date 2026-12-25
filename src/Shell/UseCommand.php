<?php

declare(strict_types=1);

namespace STS\Keep\Shell;

use STS\Keep\Commands\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;

/** Only there inside keep shell. */
#[AsCommand('use', 'Switch to another environment')]
final class UseCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('environment', InputArgument::REQUIRED, 'The environment to switch to', suggestedValues: $this->environmentNames());
    }

    protected function handle(): int
    {
        ShellCommand::use($this->keep->environment((string) $this->input->getArgument('environment')));

        return self::SUCCESS;
    }
}
