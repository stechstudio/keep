<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand('get', 'Show one value')]
final class GetCommand extends Command
{
    protected function configure(): void
    {
        $this->addKeyArgument('The key to show')
            ->addEnvironmentOption()
            ->addRevealOption()
            ->addYesOption();
    }

    protected function handle(): int
    {
        $key = (string) $this->input->getArgument('key');
        $environment = $this->environment();

        if ($this->revealing()) {
            $this->confirmProtected($environment, "reveal [{$key}]");
        }

        $value = $environment->value($key);

        $this->line($this->revealing() ? $value->value : $this->display($key, $value->value));

        if ($value->from !== $environment->name()) {
            $this->note("This comes from [{$value->from}].");
        }

        return self::SUCCESS;
    }
}
