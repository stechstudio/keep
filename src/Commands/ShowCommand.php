<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use STS\Keep\Value;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('show', 'Show every key in an environment and where its value comes from')]
final class ShowCommand extends Command
{
    protected function configure(): void
    {
        $this->addEnvironmentOption()
            ->addRevealOption()
            ->addYesOption()
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print JSON');
    }

    protected function handle(): int
    {
        $environment = $this->environment();

        if ($this->revealing()) {
            $this->confirmProtected($environment, 'reveal its values');
        }

        $values = $environment->values();

        if ($this->input->getOption('json')) {
            $this->json(array_map($this->describe(...), $values));

            return self::SUCCESS;
        }

        if ($values === []) {
            $this->note("[{$environment->name()}] has no values yet.");

            return self::SUCCESS;
        }

        (new Table($this->output))
            ->setHeaders(['Key', 'Value', 'From'])
            ->setRows(array_map(fn (Value $value) => [
                $value->key,
                OutputFormatter::escape($this->display($value)),
                $value->from,
            ], array_values($values)))
            ->render();

        return self::SUCCESS;
    }

    /** @return array{from: string, plain: bool, value?: string} */
    private function describe(Value $value): array
    {
        $plain = $this->isPlain($value->key);

        return ['from' => $value->from, 'plain' => $plain]
            + ($plain || $this->revealing() ? ['value' => $value->value] : []);
    }
}
