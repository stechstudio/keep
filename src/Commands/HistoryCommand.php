<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use STS\Keep\Stores\Version;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('history', "Show a key's earlier values, newest first")]
final class HistoryCommand extends Command
{
    protected function configure(): void
    {
        $this->addKeyArgument('The key to look up')
            ->addEnvironmentOption()
            ->addRevealOption()
            ->addYesOption()
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print JSON');
    }

    protected function handle(): int
    {
        $key = (string) $this->input->getArgument('key');
        $environment = $this->environment();

        if ($this->revealing()) {
            $this->confirmProtected($environment, "reveal the history of [{$key}]");
        }

        $history = $environment->history($key);

        if ($this->input->getOption('json')) {
            $this->json(array_map(fn (Version $version) => $this->describe($key, $version), $history));

            return self::SUCCESS;
        }

        $this->table(['Version', 'Value', 'Changed', 'By'], array_map(fn (Version $version) => [
            $version->id,
            $version->value === null ? "(can't open)" : $this->display($key, $version->value),
            $version->changedAt?->format('Y-m-d H:i T') ?? '',
            $version->changedBy ?? '',
        ], $history));

        if ($history[0]->deleted) {
            $this->note("[{$key}] was deleted from [{$environment->name()}]. To bring it back, run keep restore with a version.");
        }

        return self::SUCCESS;
    }

    /** @return array<string, string|bool|null> */
    private function describe(string $key, Version $version): array
    {
        return [
            'version' => $version->id,
            'changed_at' => $version->changedAt?->format(DATE_ATOM),
            'changed_by' => $version->changedBy,
            'deleted' => $version->deleted,
        ] + ($this->revealing() || $this->isPlain($key) ? ['value' => $version->value] : []);
    }
}
