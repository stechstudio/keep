<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use STS\Keep\Stores\Sops\Installer;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand('sops:install', 'Download the sops program for this machine')]
final class InstallSopsCommand extends Command
{
    protected function handle(): int
    {
        $path = (new Installer)->install();

        $this->note('Installed SOPS '.Installer::VERSION." at {$path}. Keep uses it unless there is another sops on your PATH.");

        return self::SUCCESS;
    }
}
