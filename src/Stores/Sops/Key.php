<?php

declare(strict_types=1);

namespace STS\Keep\Stores\Sops;

use STS\Keep\EnvironmentDefinition;
use STS\Keep\Exceptions\Locked;
use STS\Keep\Machine;
use Symfony\Component\Process\Process;

/** Finds the private key this machine uses for an environment. */
final class Key
{
    /** @var array<string, string> what each command printed, so a password manager asks once */
    private array $printed = [];

    /** @return array<string, string> settings for SOPS, or none to let it look in its usual places */
    public function for(Machine $machine, EnvironmentDefinition $environment): array
    {
        $login = $machine->loginFor($environment);

        return match (true) {
            isset($login['key_command']) => ['SOPS_AGE_KEY' => $this->printed[$login['key_command']] ??= $this->run($login['key_command'], $environment->name)],
            isset($login['key_file']) => ['SOPS_AGE_KEY_FILE' => (string) preg_replace('#^~(?=/)#', (string) getenv('HOME'), $login['key_file'])],
            default => [],
        };
    }

    /** The file SOPS looks in when nothing else is set. */
    public static function defaultFile(): string
    {
        $config = getenv('XDG_CONFIG_HOME')
            ?: getenv('HOME').(PHP_OS_FAMILY === 'Darwin' ? '/Library/Application Support' : '/.config');

        return "{$config}/sops/age/keys.txt";
    }

    /** The public key that age-keygen writes above the private one, if this machine has a key file. */
    public static function publicKeyHere(): ?string
    {
        $file = getenv('SOPS_AGE_KEY_FILE') ?: self::defaultFile();

        return is_file($file) && preg_match('/^# public key: (age1[a-z0-9]+)$/m', (string) file_get_contents($file), $found) === 1
            ? $found[1]
            : null;
    }

    private function run(string $command, string $environment): string
    {
        $process = Process::fromShellCommandline($command, timeout: 300);
        $process->run();
        $key = trim($process->getOutput());

        return $process->isSuccessful() && $key !== ''
            ? $key
            : throw new Locked("The key_command for [{$environment}] didn't print a key (exit code {$process->getExitCode()}). Run it yourself to see why.");
    }
}
