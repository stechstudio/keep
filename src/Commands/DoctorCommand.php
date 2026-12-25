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
        $this->addOption('env', 'e', InputOption::VALUE_REQUIRED, 'Only this environment', suggestedValues: $this->environmentNames())
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print JSON');
    }

    protected function handle(): int
    {
        // Not KEEP_ENV: the point is to see them all.
        $chosen = $this->input->getOption('env');
        $results = [];

        foreach ($chosen === null ? $this->keep->environments() : [$this->keep->environment($chosen)] as $environment) {
            $results[$environment->name()] = $this->examine($environment);
        }

        if ($this->input->getOption('json')) {
            $this->json((object) array_map(
                fn (array $result) => isset($result['people']) ? array_replace($result, ['people' => (object) $result['people']]) : $result,
                $results,
            ));
        } else {
            $sops = $this->keep->project()->store === 'sops';

            $this->table(['Environment', 'Access', ...$sops ? ['People'] : []], array_map(
                fn (string $name, array $result) => [$name, $result['access'], ...$sops ? [$this->names($result['people'] ?? [])] : []],
                array_keys($results),
                $results,
            ));

            foreach (array_unique(array_filter(array_column($results, 'reason'))) as $reason) {
                $this->note($reason);
            }

            $path = Machine::path($this->keep->project()->app);
            $this->note(match (true) {
                is_file($path) => "Logins come from {$path}.",
                $sops => "Every environment uses the age key in SOPS's usual place. Choose others in {$path}.",
                default => "Every environment uses your normal login. Choose others in {$path}.",
            });
        }

        return array_filter(array_column($results, 'reason')) === [] ? self::SUCCESS : self::FAILURE;
    }

    /** @return array{access: string, people?: array<string, ?string>, reason?: string} */
    private function examine(Environment $environment): array
    {
        $result = $this->open($environment);

        if ($result['access'] === 'error' || ! $environment->shareable()) {
            return $result;
        }

        $result['people'] = $environment->access()->people();
        $outdated = $environment->access()->outdated();

        if ($outdated !== [] && $result['people'] !== []) {
            $result['reason'] = trim(($result['reason'] ?? '')."\n".'These values in ['.$environment->name().'] are encrypted for other people than the list shows: '.implode(', ', $outdated)
                .'. That can happen after a merge. Check the list of people, then have someone who can open them run: vendor/bin/keep grant '.$environment->name().' '.array_key_first($result['people']));
        }

        return $result;
    }

    /** @param array<string, ?string> $people */
    private function names(array $people): string
    {
        return implode("\n", array_map(fn (string $key, ?string $name) => $name ?? $key, array_keys($people), $people));
    }

    /** @return array{access: string, reason?: string} */
    private function open(Environment $environment): array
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
