<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use STS\Keep\Environment;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;

#[AsCommand('revoke', 'Stop someone from opening an environment, and list the values to change (SOPS only)')]
final class RevokeCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('environment', InputArgument::REQUIRED, 'The environment to close', suggestedValues: $this->environmentNames())
            ->addArgument('person', InputArgument::REQUIRED, 'Their name or public key, from keep doctor')
            ->addYesOption();
    }

    protected function handle(): int
    {
        $environment = $this->keep->environment((string) $this->input->getArgument('environment'));
        $who = (string) $this->input->getArgument('person');
        $access = $environment->access();

        $this->confirmProtected($environment, 'change who can open it');

        $key = array_search($who, $access->people(), true) ?: $who;
        $seen = $access->revoke($who);

        $this->note("{$who} can't open new versions of [{$environment->name()}]. Commit the changes in .keep/.");

        if ($seen !== []) {
            $this->note('They can still read these values in earlier commits, so change each one where it was issued, then run keep set:');
            array_map($this->line(...), $seen);
        }

        $open = array_filter($this->keep->environments(), fn (Environment $other) => array_key_exists($key, $other->access()->people()));

        if ($open !== []) {
            $this->note('They can still open ['.implode('], [', array_map(fn (Environment $other) => $other->name(), $open)).'].');
        }

        return self::SUCCESS;
    }
}
