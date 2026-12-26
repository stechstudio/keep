<?php

declare(strict_types=1);

namespace STS\Keep;

use Composer\InstalledVersions;
use Symfony\Component\Console\Application as Console;

final class Application extends Console
{
    public function __construct(private readonly Keep $keep)
    {
        parent::__construct('Keep', InstalledVersions::getPrettyVersion('stechstudio/keep') ?? 'dev');

        $this->addCommands([
            new Commands\InitCommand($keep),
            new Commands\AccessTemplateCommand($keep),
            new Commands\InstallSopsCommand($keep),
            new Commands\GrantCommand($keep),
            new Commands\RevokeCommand($keep),
            new Commands\DoctorCommand($keep),
            new Commands\SetCommand($keep),
            new Commands\GetCommand($keep),
            new Commands\ShowCommand($keep),
            new Commands\DeleteCommand($keep),
            new Commands\StatusCommand($keep),
            new Commands\CheckCommand($keep),
            new Commands\DiffCommand($keep),
            new Commands\CopyCommand($keep),
            new Commands\HistoryCommand($keep),
            new Commands\RestoreCommand($keep),
            new Commands\ExportCommand($keep),
            new Commands\PushCommand($keep),
            new Commands\RunCommand($keep),
            new Commands\ImportCommand($keep),
            new Shell\ShellCommand($keep),
            new Ui\UiCommand($keep),
        ]);
    }

    /** Adds the commands that only exist inside keep shell. */
    public function addShellCommands(): void
    {
        $this->addCommands([new Shell\UseCommand($this->keep)]);
    }
}
