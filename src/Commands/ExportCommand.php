<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use STS\Keep\EnvFile;
use STS\Keep\Environment;
use STS\Keep\Exceptions\CommandFailed;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputOption;

use function Laravel\Prompts\confirm;

#[AsCommand('export', 'Write an environment to a .env file, or stop if a required key has no value')]
final class ExportCommand extends Command
{
    protected function configure(): void
    {
        $this->addEnvironmentOption()
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'The file to write')
            ->addOption('merge', null, InputOption::VALUE_NONE, "Only add keys the file doesn't have")
            ->addOption('take', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'With --merge, replace this key in the file. Repeat it for more')
            ->addYesOption();
    }

    protected function handle(): int
    {
        $path = $this->input->getOption('to');

        if (! is_string($path) || $path === '') {
            throw new CommandFailed('Choose a file with --to, for example --to=.env.');
        }

        if ($this->input->getOption('take') !== [] && ! $this->input->getOption('merge')) {
            throw new CommandFailed('--take only works with --merge. Without it, the whole file is replaced.');
        }

        $environment = $this->environment();
        $existing = is_file($path) ? $this->read($path) : '';

        return $this->input->getOption('merge')
            ? $this->merge($environment, $path, $existing)
            : $this->replace($environment, $path, $existing);
    }

    private function replace(Environment $environment, string $path, string $existing): int
    {
        $values = $environment->deployableValues();
        $content = EnvFile::render($values);

        // A deploy replaces the file every time. A person may not expect to lose their own lines.
        if ($existing !== '' && $this->interactive() && ! $this->input->getOption('yes')) {
            $lost = array_keys(array_diff_key(EnvFile::parse($existing), $values));

            if ($lost !== [] && ! confirm("This removes from {$path}: ".implode(', ', $lost).'. Continue?', default: false, hint: 'Use --merge to keep your own lines.')) {
                return self::FAILURE;
            }
        }

        $this->write($environment, $values, $path, $content);

        return self::SUCCESS;
    }

    private function merge(Environment $environment, string $path, string $existing): int
    {
        /** @var list<string> $take */
        $take = $this->input->getOption('take');
        $values = $environment->deployableValues(EnvFile::parse($existing));
        $unknown = array_diff($take, array_keys($values));

        if ($unknown !== []) {
            throw new CommandFailed("[{$environment->name()}] has no value for: ".implode(', ', $unknown).'.');
        }

        $merged = EnvFile::merge($existing, $values, $take);

        $this->write($environment, $values, $path, $merged['content']);

        if ($merged['added'] !== []) {
            $this->note('Added: '.implode(', ', $merged['added']).'.');
        }

        if ($merged['differs'] !== []) {
            $this->note('Your file has a different value for: '.implode(', ', $merged['differs']).'. Use --take=KEY to replace yours.');
        }

        return self::SUCCESS;
    }

    /** @param array<string, string> $values */
    private function write(Environment $environment, array $values, string $path, string $content): void
    {
        $undeclared = $environment->undeclared($values);

        if ($undeclared !== []) {
            $this->note("Included, although keep.json doesn't list: ".implode(', ', $undeclared).'.');
        }

        $this->ensureFileWins(array_intersect_key(EnvFile::parse($content), $values));

        EnvFile::write($path, $content);

        $this->note("Wrote [{$environment->name()}] to {$path}.");
    }

    /**
     * Laravel uses an environment variable instead of the line in the file when it finds both.
     *
     * @param  array<string, string>  $values
     */
    private function ensureFileWins(array $values): void
    {
        $here = array_filter(array_map(getenv(...), array_combine(array_keys($values), array_keys($values))), is_string(...));
        $winning = array_keys(array_diff_assoc($here, $values));

        // Keep's own login can need these, so they may only be set for this command.
        $aws = array_intersect($winning, ['AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_SESSION_TOKEN', 'AWS_PROFILE']);
        $others = array_diff($winning, $aws);

        if ($others !== []) {
            throw new CommandFailed('These are also set as environment variables here, with other values: '.implode(', ', $others)
                .'. Laravel would use those instead of the file, so nothing was changed. Remove them where they are set, or run: unset '.implode(' ', $others));
        }

        if ($aws !== []) {
            $this->note('These are also set as environment variables here, with other values: '.implode(', ', $aws)
                .'. Laravel uses those instead of the file. Unset them before you run php artisan config:cache, unless your app should use them.');
        }
    }

    private function read(string $path): string
    {
        $content = @file_get_contents($path);

        return $content !== false ? $content : throw new CommandFailed("Can't read [{$path}].");
    }
}
