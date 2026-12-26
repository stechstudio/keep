<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('grant', 'Let someone open an environment (SOPS only)')]
final class GrantCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('environment', InputArgument::REQUIRED, 'The environment to share', suggestedValues: $this->environmentNames())
            ->addArgument('public-key', InputArgument::REQUIRED, 'Their age public key, which starts with age1')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'What to call them')
            ->addYesOption();
    }

    protected function handle(): int
    {
        $environment = $this->keep->environment((string) $this->input->getArgument('environment'));
        $key = (string) $this->input->getArgument('public-key');
        $name = $this->input->getOption('name');
        $access = $environment->access();

        $this->confirmProtected($environment, 'change who can open it');

        $access->grant($key, $name);

        $this->note(($access->people()[$key] ?? $key)." can now open [{$environment->name()}]. Commit the changes in .keep/ and have someone review them.");

        $parent = $environment->parent;

        if ($parent !== null && ! array_key_exists($key, $parent->access()->people())) {
            $this->note("[{$environment->name()}] takes values from [{$parent->name()}], which they still can't open. To let them: vendor/bin/keep grant {$parent->name()} {$key}");
        }

        return self::SUCCESS;
    }
}
