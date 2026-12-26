<?php

declare(strict_types=1);

namespace STS\Keep\Ui;

use STS\Keep\Commands\Command;
use STS\Keep\Exceptions\CommandFailed;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('ui', 'See and change values in your browser')]
final class UiCommand extends Command
{
    private const SIGNALS = ['SIGINT', 'SIGTERM', 'SIGHUP'];

    private bool $running = true;

    protected function configure(): void
    {
        $this->addOption('port', null, InputOption::VALUE_REQUIRED, 'The port to use. Defaults to any free one')
            ->addOption('no-open', null, InputOption::VALUE_NONE, "Print the address, but don't open it");
    }

    protected function handle(): int
    {
        $this->keep->project();

        $server = Server::listen($this->port());
        $browser = new Browser;
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $address = "http://{$server->address()}/#{$token}";
        $site = new Site($this->keep, $token, $server->address(), $this->note(...));

        $this->line($address);
        $this->note('Anyone with this address can use your logins, so keep it to yourself. Press Ctrl+C to stop.');

        $this->stopOnSignal();

        try {
            if (Browser::available() && ! $this->input->getOption('no-open')) {
                $browser->open($address);
            }

            while ($this->running) {
                $server->serve($site->handle(...));
            }
        } finally {
            $browser->forget();
            $server->close();
            $this->forgetSignals();
        }

        return self::SUCCESS;
    }

    private function port(): int
    {
        $port = $this->input->getOption('port') ?? '0';

        return ctype_digit($port) && (int) $port <= 65_535
            ? (int) $port
            : throw new CommandFailed('Choose a port between 1 and 65535, or leave out --port to use any free one.');
    }

    private function stopOnSignal(): void
    {
        $this->running = true;

        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            array_map(fn (string $signal) => pcntl_signal((int) constant($signal), function () {
                $this->running = false;
            }), self::SIGNALS);
        }
    }

    /** Inside keep shell, signals have to work normally again afterwards. */
    private function forgetSignals(): void
    {
        if (function_exists('pcntl_signal')) {
            array_map(fn (string $signal) => pcntl_signal((int) constant($signal), SIG_DFL), self::SIGNALS);
        }
    }
}
