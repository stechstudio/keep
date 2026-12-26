<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use Closure;
use Laravel\Prompts\Prompt;
use STS\Keep\Environment;
use STS\Keep\Exceptions\CommandFailed;
use STS\Keep\Exceptions\KeepException;
use STS\Keep\Keep;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

abstract class Command extends SymfonyCommand
{
    private const MASK = '••••••••';

    protected InputInterface $input;

    protected OutputInterface $output;

    protected OutputInterface $error;

    public function __construct(protected readonly Keep $keep)
    {
        parent::__construct();
    }

    /** Does the work and returns the exit code. */
    abstract protected function handle(): int;

    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->input = $input;
        $this->output = $output;
        $this->error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        Prompt::setOutput($this->error);

        try {
            return $this->handle();
        } catch (KeepException $e) {
            $this->fail($e->getMessage());

            return self::FAILURE;
        }
    }

    protected function addEnvironmentOption(): static
    {
        return $this->addOption('env', 'e', InputOption::VALUE_REQUIRED, 'The environment. Defaults to KEEP_ENV', suggestedValues: $this->environmentNames());
    }

    protected function addKeyArgument(string $description): static
    {
        return $this->addArgument('key', InputArgument::REQUIRED, $description, suggestedValues: fn () => array_keys($this->keep->project()->keys()));
    }

    /** @return Closure(): list<string> suggestions for tab completion */
    protected function environmentNames(): Closure
    {
        return fn () => array_keys($this->keep->project()->environments());
    }

    protected function addYesOption(): static
    {
        return $this->addOption('yes', 'y', InputOption::VALUE_NONE, "Don't ask for confirmation");
    }

    protected function addRevealOption(): static
    {
        return $this->addOption('reveal', null, InputOption::VALUE_NONE, 'Print secret values');
    }

    protected function environment(): Environment
    {
        $chosen = $this->chosenEnvironment();

        if ($chosen !== null) {
            return $chosen;
        }

        if (! $this->interactive()) {
            throw new CommandFailed('Choose an environment with --env, or set KEEP_ENV.');
        }

        return $this->keep->environment((string) select('Which environment?', array_keys($this->keep->project()->environments())));
    }

    /** The environment from --env or KEEP_ENV, if either is given. */
    protected function chosenEnvironment(): ?Environment
    {
        $name = $this->input->getOption('env') ?? getenv('KEEP_ENV');

        return is_string($name) && $name !== '' ? $this->keep->environment($name) : null;
    }

    /** @param string $action completes "… is protected. Add --yes to" */
    protected function confirmProtected(Environment $environment, string $action): void
    {
        if ($environment->definition->protected) {
            $this->confirmByTyping($environment->name(), "[{$environment->name()}] is protected", $action);
        }
    }

    protected function confirmByTyping(string $expected, string $reason, string $action): void
    {
        if ($this->input->getOption('yes')) {
            return;
        }

        if (! $this->interactive()) {
            throw new CommandFailed("{$reason}. Add --yes to {$action}.");
        }

        text(
            label: "{$reason}. Type {$expected} to {$action}.",
            required: true,
            validate: fn (string $typed) => $typed === $expected ? null : "Type {$expected}, or press Ctrl+C to stop.",
        );
    }

    /** True when there is someone to answer a question. */
    protected function interactive(): bool
    {
        return $this->input->isInteractive() && ($this->inputStream() !== STDIN || stream_isatty(STDIN));
    }

    /** What was piped in, or an empty string. */
    protected function pipedInput(): string
    {
        $stream = $this->inputStream();

        return $stream === STDIN && stream_isatty(STDIN) ? '' : (string) stream_get_contents($stream);
    }

    protected function revealing(): bool
    {
        return (bool) $this->input->getOption('reveal');
    }

    /** The value for a person to read: hidden unless it isn't a secret or they asked. */
    protected function display(string $key, string $value): string
    {
        return match (true) {
            $value === '' => '(blank)',
            $this->revealing() || $this->isPlain($key) => $value,
            default => self::MASK,
        };
    }

    protected function isPlain(string $key): bool
    {
        return $this->keep->project()->keys()[$key]->plain ?? false;
    }

    /** Prints a result exactly as given. */
    protected function line(string $text): void
    {
        $this->output->writeln($text, OutputInterface::OUTPUT_RAW);
    }

    /** @param array<mixed>|object $data */
    protected function json(array|object $data): void
    {
        $this->line(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     */
    protected function table(array $headers, array $rows): void
    {
        (new Table($this->output))
            ->setHeaders($headers)
            ->setRows(array_map(fn (array $row) => array_map(OutputFormatter::escape(...), $row), $rows))
            ->render();
    }

    /** Tells the person something without mixing it into the result. */
    protected function note(?string $message): void
    {
        if ($message === null) {
            return;
        }

        $this->error->writeln(OutputFormatter::escape($message));
    }

    protected function fail(string $message): void
    {
        $this->error->writeln('<fg=red>'.OutputFormatter::escape($message).'</>');
    }

    /** @return resource */
    protected function inputStream()
    {
        return ($this->input instanceof StreamableInputInterface ? $this->input->getStream() : null) ?? STDIN;
    }
}
