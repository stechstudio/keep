<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use STS\Keep\Environment;
use STS\Keep\Exceptions\KeepException;
use STS\Keep\Exceptions\Locked;
use STS\Keep\Exceptions\LoginExpired;
use STS\Keep\Machine;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('doctor', 'Show which environments this machine can open, and how to fix the rest')]
final class DoctorCommand extends Command
{
    protected function configure(): void
    {
        $this->addEnvironmentOption()
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print JSON');
    }

    protected function handle(): int
    {
        $chosen = $this->chosenEnvironment();
        $results = [];

        foreach ($chosen === null ? $this->keep->environments() : [$chosen] as $environment) {
            $results[$environment->name()] = $this->examine($environment);
        }

        if ($this->input->getOption('json')) {
            $this->json((object) $results);
        } else {
            $this->table(['Environment', 'Access'], array_map(
                fn (string $name, array $result) => [$name, $result['access']],
                array_keys($results),
                $results,
            ));

            foreach (array_unique(array_filter(array_column($results, 'reason'))) as $reason) {
                $this->note($reason);
            }

            $path = Machine::path($this->keep->project()->app);
            $this->note(is_file($path) ? "Logins come from {$path}." : "Every environment uses your normal login. Choose others in {$path}.");
        }

        return array_filter(array_column($results, 'reason')) === [] ? self::SUCCESS : self::FAILURE;
    }

    /** @return array{access: string, reason?: string} */
    private function examine(Environment $environment): array
    {
        try {
            $environment->ensureOpen();

            return ['access' => 'open'];
        } catch (KeepException $e) {
            return [
                'access' => match (true) {
                    $e instanceof Locked => 'locked',
                    $e instanceof LoginExpired => 'signed out',
                    default => 'error',
                },
                'reason' => $e->getMessage(),
            ];
        }
    }
}
