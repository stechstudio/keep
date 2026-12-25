<?php

declare(strict_types=1);

namespace STS\Keep\Stores\Sops;

use STS\Keep\Exceptions\Locked;
use STS\Keep\Exceptions\StoreFailed;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/** The sops command. Values go in and out through its standard input and output, never its arguments. */
final class Program
{
    /** The exit code when no key on this machine fits. */
    private const NO_KEY = 128;

    /** Settings that would quietly add or replace the people a file is encrypted for. */
    private const RECIPIENTS = [
        'SOPS_AGE_RECIPIENTS', 'SOPS_PGP_FP', 'SOPS_KMS_ARN', 'SOPS_GCP_KMS_IDS',
        'SOPS_HUAWEICLOUD_KMS_IDS', 'SOPS_AZURE_KEYVAULT_URLS', 'SOPS_VAULT_URIS',
    ];

    /** The one on the PATH, or the one keep sops:install downloaded. */
    public static function find(): ?string
    {
        return (new ExecutableFinder)->find('sops') ?? (is_executable(Installer::path()) ? Installer::path() : null);
    }

    /**
     * @param  string  $config  the file that lists who can open what
     * @param  string  $file  the path of the secret inside the project, which decides who can open it
     */
    public function encrypt(string $directory, string $config, string $file, string $content): string
    {
        $process = $this->run($directory, [
            '--config', $config, 'encrypt', '--input-type', 'json', '--output-type', 'json', '--filename-override', $file,
        ], $content);

        return $process->isSuccessful()
            ? $process->getOutput()
            : throw new StoreFailed("SOPS couldn't encrypt [{$file}] (exit code {$process->getExitCode()}). Check the public keys, and that you have SOPS ".Installer::OLDEST.' or later.');
    }

    /**
     * @param  array<string, string>  $key  settings that tell SOPS where this machine's key is
     *
     * @throws Locked if the key can't open it
     */
    public function decrypt(string $directory, string $file, string $content, array $key): string
    {
        $process = $this->run($directory, ['decrypt', '--input-type', 'json', '--output-type', 'json'], $content, $key);

        // SOPS's own message can hold part of a value, so it's never shown.
        return match ($process->getExitCode()) {
            0 => $process->getOutput(),
            self::NO_KEY => throw new Locked("This machine's key can't open [{$file}]."),
            default => throw new StoreFailed("SOPS couldn't read [{$file}] (exit code {$process->getExitCode()}). It was changed by hand or in a merge. Bring back the last good version from git."),
        };
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $settings
     */
    private function run(string $directory, array $arguments, string $input, array $settings = []): Process
    {
        $program = self::find() ?? throw new StoreFailed("Can't find the sops program. Install it, or run: vendor/bin/keep sops:install");

        $process = new Process([$program, ...$arguments], $directory, [...array_fill_keys(self::RECIPIENTS, false), ...$settings], $input);
        $process->run();

        return $process;
    }
}
