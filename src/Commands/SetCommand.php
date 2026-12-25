<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use STS\Keep\Exceptions\CommandFailed;
use STS\Keep\KeyRule;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

use function Laravel\Prompts\password;

#[AsCommand('set', 'Set a value. Type it when asked, or pipe it in')]
final class SetCommand extends Command
{
    protected function configure(): void
    {
        $this->addKeyArgument('The key to set')
            ->addArgument('value', InputArgument::OPTIONAL, 'Not accepted, because your shell would save it in its history')
            ->addEnvironmentOption()
            ->addYesOption()
            ->addOption('blank', null, InputOption::VALUE_NONE, 'Set an empty value')
            ->addOption('plain', null, InputOption::VALUE_NONE, "The value isn't a secret, so show it")
            ->addOption('optional', null, InputOption::VALUE_NONE, "Don't stop a deploy when the key has no value")
            ->addOption('only', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Expect the key only in this environment. Repeat it for more', suggestedValues: $this->environmentNames());
    }

    protected function handle(): int
    {
        if ($this->input->getArgument('value') !== null) {
            throw new CommandFailed("Don't put the value in the command: your shell saves it in its history. Leave it out to be asked, or pipe it to standard input.");
        }

        $key = (string) $this->input->getArgument('key');
        $listed = $this->keep->project()->keys()[$key] ?? null;
        $rule = $this->rule($listed ?? new KeyRule($key));
        $environment = $this->environment();

        $this->confirmProtected($environment, "set [{$key}]");

        $this->note($environment->set($key, $this->value($key), $rule));

        $this->note("Set [{$key}] in [{$environment->name()}].");

        if ($rule != $listed) {
            $this->note('Updated keep.json. Commit the change.');
        }

        return self::SUCCESS;
    }

    private function rule(KeyRule $current): KeyRule
    {
        return new KeyRule(
            name: $current->name,
            plain: $this->input->getOption('plain') || $current->plain,
            optional: $this->input->getOption('optional') || $current->optional,
            only: $this->input->getOption('only') ?: $current->only,
        );
    }

    private function value(string $key): string
    {
        if ($this->input->getOption('blank')) {
            return '';
        }

        if ($this->interactive()) {
            return password("Value for {$key}", required: 'Type a value, or stop and use --blank to set an empty one.');
        }

        $value = (string) preg_replace('/\r?\n\z/', '', $this->pipedInput());

        return $value !== '' ? $value : throw new CommandFailed('Standard input was empty. Pipe the value in, or use --blank to set an empty one.');
    }
}
