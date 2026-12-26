<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use STS\Keep\Environment;
use STS\Keep\Exceptions\CommandFailed;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('copy', 'Copy a value from one environment to another')]
final class CopyCommand extends Command
{
    protected function configure(): void
    {
        $this->addKeyArgument('The key to copy')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'The environment to copy from', suggestedValues: $this->environmentNames())
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'The environment to copy to', suggestedValues: $this->environmentNames())
            ->addYesOption();
    }

    protected function handle(): int
    {
        $key = (string) $this->input->getArgument('key');
        $from = $this->named('from');
        $to = $this->named('to');

        $this->confirmProtected($from, "copy [{$key}] out of it");
        $this->confirmProtected($to, "set [{$key}]");

        $this->note($to->set($key, $from->value($key)->value));

        $this->note("Copied [{$key}] from [{$from->name()}] to [{$to->name()}].");

        return self::SUCCESS;
    }

    private function named(string $option): Environment
    {
        $name = $this->input->getOption($option);

        return is_string($name) && $name !== ''
            ? $this->keep->environment($name)
            : throw new CommandFailed("Choose an environment with --{$option}.");
    }
}
