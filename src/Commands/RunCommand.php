<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

#[AsCommand('run', 'Run a program with the values set, for example keep run --env=local -- php artisan serve')]
final class RunCommand extends Command
{
    protected function configure(): void
    {
        $this->addEnvironmentOption()
            ->addArgument('program', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'The program and its arguments, after --');
    }

    protected function handle(): int
    {
        /** @var list<string> $program */
        $program = $this->input->getArgument('program');

        $environment = $this->environment();

        // Values go in through the process environment, which other users can't read. Arguments they can.
        $process = new Process($program, env: ['KEEP_ENV' => $environment->name()] + $environment->deployableValues(), timeout: null);

        if ($this->interactive() && Process::isTtySupported()) {
            $process->setTty(true);
        } else {
            $process->setInput($this->inputStream());
        }

        $process->start();
        $this->forwardSignals($process);

        try {
            return $process->wait(fn (string $type, string $text) => ($type === Process::ERR ? $this->error : $this->output)
                ->write($text, false, OutputInterface::OUTPUT_RAW));
        } catch (ProcessSignaledException) {
            return 128 + $process->getTermSignal();
        } finally {
            $this->forgetSignals();
        }
    }

    /** Inside keep shell, signals have to work normally again afterwards. */
    private function forgetSignals(): void
    {
        if (function_exists('pcntl_signal')) {
            array_map(fn (int $signal) => pcntl_signal($signal, SIG_DFL), [SIGTERM, SIGHUP, SIGQUIT, SIGINT]);
        }
    }

    /** Lets a process manager stop the program by stopping Keep. */
    private function forwardSignals(Process $process): void
    {
        if (! function_exists('pcntl_async_signals')) {
            return;
        }

        pcntl_async_signals(true);

        foreach ([SIGTERM, SIGHUP, SIGQUIT] as $signal) {
            pcntl_signal($signal, fn () => $process->isRunning() && $process->signal($signal));
        }

        // The terminal sends Ctrl+C to the program as well. Wait for it to finish.
        pcntl_signal(SIGINT, fn () => $process->isTty() || ! $process->isRunning() || $process->signal(SIGINT));
    }
}
