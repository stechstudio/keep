<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use STS\Keep\Value;
use Symfony\Component\Console\Attribute\AsCommand;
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
            $this->json((object) array_map($this->describe(...), $values));

            return self::SUCCESS;
        }

        if ($values === []) {
            $this->note("[{$environment->name()}] has no values yet.");

            return self::SUCCESS;
        }

        $this->table(['Key', 'Value', 'From'], array_values(array_map(
            fn (Value $value) => [$value->key, $this->display($value->key, $value->value), $value->from],
            $values,
        )));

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
