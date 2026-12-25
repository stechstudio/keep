<?php

declare(strict_types=1);

namespace STS\Keep\Shell;

use Closure;
use Laravel\Prompts\Prompt;
use STS\Keep\Application;
use STS\Keep\Commands\Command;
use STS\Keep\Environment;
use STS\Keep\Exceptions\CommandFailed;
use STS\Keep\Keep;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('shell', 'Stay in one environment and run commands without repeating --env')]
final class ShellCommand extends Command
{
    /** Commands that make no sense inside the shell. */
    private const HIDDEN = ['init', 'shell', 'completion', 'list'];

    protected function configure(): void
    {
        $this->addEnvironmentOption();
    }

    /** Makes this the environment for every command that doesn't name one. */
    public static function use(Environment $environment): void
    {
        self::setVariable('KEEP_ENV', $environment->name());
    }

    protected function handle(): int
    {
        if (! $this->interactive()) {
            throw new CommandFailed('keep shell needs a terminal. In a script, run each command by itself with --env.');
        }

        $environment = $this->environment();
        $before = getenv('KEEP_ENV') ?: null;
        self::use($environment);

        $this->note("Commands use [{$environment->name()}] until you type: use <environment>. Tab completes, help lists commands, and exit leaves.");

        // Ctrl+C in a question stops that command, not the shell.
        Prompt::cancelUsing(fn () => throw new CommandFailed('Stopped.'));

        try {
            return $this->loop();
        } finally {
            Prompt::cancelUsing(null);
            self::setVariable('KEEP_ENV', $before);
        }
    }

    private function loop(): int
    {
        $lines = new Lines($this->inputStream(), fn (string $line) => (new Completer($this->fresh()))->complete($line));

        while (true) {
            $line = $lines->read($this->prompt());

            if ($line === null) {
                $this->note('');
            }

            if ($line === null || in_array($line, ['exit', 'quit'], true)) {
                return self::SUCCESS;
            }

            match (true) {
                $line === '' => null,
                in_array($line, ['help', 'list', '?'], true) => $this->help(),
                strtok($line, ' ') === 'shell' => $this->note("You're already in the shell."),
                default => $this->runLine($line),
            };
        }
    }

    private function runLine(string $line): void
    {
        try {
            $input = new StringInput($line);
        } catch (InvalidArgumentException) {
            $this->fail("Keep can't read that line. Check the quotes.");

            return;
        }

        $input->setStream($this->inputStream());

        $restore = $this->settings();
        $this->application()->run($input, $this->output);
        $restore();
    }

    /** Remembers how much is shown and in which style, so that -q or --no-ansi only counts for one command. */
    private function settings(): Closure
    {
        $outputs = array_map(fn (OutputInterface $output) => [$output, $output->getVerbosity(), $output->isDecorated()], [$this->output, $this->error]);
        $variable = getenv('SHELL_VERBOSITY');

        return function () use ($outputs, $variable) {
            foreach ($outputs as [$output, $verbosity, $decorated]) {
                $output->setVerbosity($verbosity);
                $output->setDecorated($decorated);
            }

            self::setVariable('SHELL_VERBOSITY', $variable === false ? null : $variable);
        };
    }

    private function help(): void
    {
        $commands = array_filter($this->application()->all(), fn ($command, string $name) => ! $command->isHidden() && ! in_array($name, self::HIDDEN, true), ARRAY_FILTER_USE_BOTH);
        ksort($commands);

        $this->table(['Command', 'What it does'], [
            ...array_map(fn (string $name, $command) => [$name, $command->getDescription()], array_keys($commands), $commands),
            ['exit', 'Leave the shell'],
        ]);
        $this->note('For more about one of them: help <command>');
    }

    private function application(): Application
    {
        $application = new Application($this->fresh());
        $application->addShellCommands();
        $application->setAutoExit(false);

        return $application;
    }

    /** Reads keep.json again, but keeps the stores so nobody has to unlock a login twice. */
    private function fresh(): Keep
    {
        return new Keep($this->keep->directory, $this->keep->stores, $this->keep->cloud);
    }

    private function prompt(): string
    {
        $name = (string) getenv('KEEP_ENV');
        $keep = $this->fresh();

        return "{$keep->project()->app}/{$name}".($keep->project()->environment($name)->protected ? ' (protected)' : '').'> ';
    }

    /** Symfony only passes on variables that are in $_SERVER, so set it there too. */
    private static function setVariable(string $name, ?string $value): void
    {
        unset($_SERVER[$name], $_ENV[$name]);
        putenv($value === null ? $name : "{$name}={$value}");

        if ($value !== null) {
            $_SERVER[$name] = $value;
        }
    }
}
