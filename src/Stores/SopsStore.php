<?php

declare(strict_types=1);

namespace STS\Keep\Stores;

use Closure;
use DateTimeImmutable;
use STS\Keep\Exceptions\KeyNotFound;
use STS\Keep\Exceptions\Locked;
use STS\Keep\Exceptions\StoreFailed;
use STS\Keep\File;
use STS\Keep\Lock;
use STS\Keep\Stores\Sops\Program;
use STS\Keep\Stores\Sops\Recipients;
use Symfony\Component\Process\Process;

/** One encrypted file per key in the project, such as .keep/production/DB_PASSWORD.json. */
final class SopsStore implements Shareable, Store
{
    /**
     * @param  string  $directory  the one that holds keep.json
     * @param  Closure(): array<string, string>  $key  finds this machine's key, only when a value is read
     */
    public function __construct(
        private readonly string $directory,
        private readonly string $environment,
        private readonly Closure $key,
        private readonly Program $program = new Program,
    ) {}

    public function names(array $expected = []): array
    {
        if (! is_dir("{$this->directory}/.keep") || ! in_array($this->environment, $this->list('.keep'), true)) {
            return [];
        }

        $files = preg_grep('/^[^.].*\.json$/D', $this->list(".keep/{$this->environment}")) ?: [];

        return array_values(array_map(fn (string $file) => basename($file, '.json'), $files));
    }

    public function read(array $expected = []): array
    {
        $values = [];

        foreach ($this->names() as $key) {
            $values[$key] = $this->decrypt($key, $this->content($key));
        }

        return $values;
    }

    public function set(string $key, string $value): ?string
    {
        Lock::on($this->directory, function () use ($key, $value) {
            foreach ($this->names() as $existing) {
                if ($existing !== $key && strcasecmp($existing, $key) === 0) {
                    throw new StoreFailed("[{$this->environment}] already has [{$existing}]. Some computers can't keep two files whose names differ only in case.");
                }
            }

            File::write("{$this->directory}/{$this->file($key)}", $this->encrypt($key, $value, Recipients::load($this->directory)));
        });

        return null;
    }

    public function delete(string $key): void
    {
        Lock::on($this->directory, function () use ($key) {
            if (! in_array($key, $this->names(), true)) {
                throw $this->notFound($key);
            }

            if (! @unlink("{$this->directory}/{$this->file($key)}")) {
                throw new StoreFailed("Can't delete [{$this->file($key)}].");
            }
        });
    }

    public function deleteWarning(): string
    {
        return 'Earlier values stay in git, so keep restore can bring back a committed one. Anyone who could read it still can.';
    }

    public function history(string $key): array
    {
        $current = in_array($key, $this->names(), true) ? $this->content($key) : null;
        $commits = $this->commits($key);
        $versions = [];

        if ($current !== null && $current !== ($commits[0]['content'] ?? null)) {
            $changed = filemtime("{$this->directory}/{$this->file($key)}");
            $versions[] = new Version('uncommitted', $this->decrypt($key, $current), new DateTimeImmutable("@{$changed}"));
        }

        foreach ($commits as $commit) {
            if ($commit['content'] === null) {
                continue;
            }

            try {
                $value = $this->decrypt($key, $commit['content']);
            } catch (Locked) {
                $value = null;
            }

            $last = end($versions);

            // Giving someone access encrypts the same value again. Keep the commit that first set it.
            if ($last !== false && $value !== null && $last->value === $value) {
                array_pop($versions);
            }

            $deleted = $current === null && $versions === [];
            $versions[] = new Version($commit['id'], $value, new DateTimeImmutable($commit['date']), $commit['author'], $deleted);
        }

        return $versions === [] ? throw $this->notFound($key) : $versions;
    }

    public function people(): array
    {
        return Recipients::load($this->directory)->for($this->environment);
    }

    public function ensureMember(): void
    {
        $this->decrypt('CHECK', $this->encrypt('CHECK', '', Recipients::load($this->directory)));
    }

    public function grant(string $key, ?string $name): void
    {
        Lock::on($this->directory, fn () => $this->share(Recipients::load($this->directory)->with($this->environment, $key, $name)));
    }

    public function revoke(string $who): array
    {
        return Lock::on($this->directory, function () use ($who) {
            $people = $this->people();
            $named = array_keys($people, $who, true);

            if (count($named) > 1) {
                throw new StoreFailed("Several keys are named [{$who}]. Use one of them instead: ".implode(', ', $named));
            }

            $key = $named[0] ?? $who;
            $encryptedFor = array_merge([], ...array_map(fn (string $name) => $this->encryptedFor($this->content($name)), $this->names()));

            if (! array_key_exists($key, $people) && ! in_array($key, $encryptedFor, true)) {
                throw new StoreFailed("[{$who}] can't open [{$this->environment}], so there is nothing to remove.");
            }

            if (array_diff(array_keys($people), [$key]) === []) {
                throw new StoreFailed("[{$who}] is the only one who can open [{$this->environment}]. Add someone else first.");
            }

            $this->share(Recipients::load($this->directory)->without($this->environment, $key));

            return $this->names();
        });
    }

    public function outdated(): array
    {
        $people = $this->keysOf(Recipients::load($this->directory));

        return array_values(array_filter($this->names(), fn (string $key) => $this->encryptedFor($this->content($key)) !== $people));
    }

    /** Encrypts every value for the new list, then puts the list and the files in place together. */
    private function share(Recipients $recipients): void
    {
        $values = $this->read();
        $config = '.keep/.sops-'.bin2hex(random_bytes(4)).'.yaml';
        $files = [Recipients::FILE => $recipients->toJson()];

        File::write("{$this->directory}/{$config}", $recipients->toJson());

        try {
            // Always encrypt something, so a mistyped key is caught even when there are no values yet.
            $this->encrypt('CHECK', '', $recipients, $config);

            foreach ($values as $key => $value) {
                $files[$this->file($key)] = $this->encrypt($key, $value, $recipients, $config);
            }
        } finally {
            unlink("{$this->directory}/{$config}");
        }

        File::writeAll(array_combine(array_map(fn (string $file) => "{$this->directory}/{$file}", array_keys($files)), $files));
    }

    private function encrypt(string $key, string $value, Recipients $recipients, string $config = Recipients::FILE): string
    {
        $people = $this->keysOf($recipients);

        if ($people === []) {
            throw new Locked("Nobody can open [{$this->environment}] yet. Run: vendor/bin/keep grant {$this->environment} <public key>");
        }

        $content = $this->program->encrypt($this->directory, $config, $this->file($key), json_encode([
            'name' => $this->fullName($key),
            'value' => $value,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return $this->encryptedFor($content) === $people
            ? $content
            : throw new StoreFailed("SOPS didn't encrypt [{$this->file($key)}] for the people on the list, so nothing was changed.");
    }

    private function decrypt(string $key, string $content): string
    {
        $login = ($this->key)();

        try {
            $data = json_decode($this->program->decrypt($this->directory, $this->file($key), $content, $login), true);
        } catch (Locked $e) {
            throw new Locked("{$e->getMessage()} Ask someone who can open [{$this->environment}] to run: vendor/bin/keep grant {$this->environment} <your public key>", previous: $e);
        }

        // Without this check, someone could move one secret's file to another name.
        if (! is_array($data) || ($data['name'] ?? null) !== $this->fullName($key) || ! is_string($data['value'] ?? null)) {
            throw new StoreFailed("[{$this->file($key)}] doesn't hold the value for [{$key}] in [{$this->environment}]. Someone moved or replaced it. Bring back the last good version from git.");
        }

        return $data['value'];
    }

    /** @return list<array{id: string, date: string, author: string, content: ?string}> newest first */
    private function commits(string $key): array
    {
        $log = $this->git('log', '--format=%H%x1f%h%x1f%aI%x1f%an', '--', './'.$this->file($key));

        return array_map(function (string $line) use ($key) {
            [$commit, $id, $date, $author] = explode("\x1f", $line);

            return ['id' => $id, 'date' => $date, 'author' => $author, 'content' => $this->git('show', "{$commit}:./{$this->file($key)}")];
        }, array_values(array_filter(explode("\n", $log ?? ''))));
    }

    /** Null if git isn't there, there are no commits, or the file wasn't in that one. */
    private function git(string ...$arguments): ?string
    {
        $process = new Process(['git', ...$arguments], $this->directory);
        $process->run();

        return $process->isSuccessful() ? $process->getOutput() : null;
    }

    /** @return list<string> the public keys on the list */
    private function keysOf(Recipients $recipients): array
    {
        $keys = array_keys($recipients->for($this->environment));
        sort($keys);

        return $keys;
    }

    /** @return list<string> the public keys an encrypted file is for */
    private function encryptedFor(string $content): array
    {
        $settings = json_decode($content, true)['sops'] ?? [];
        $keys = array_column($settings['age'] ?? [], 'recipient');

        // SOPS can also encrypt for other kinds of keys, such as pgp or kms. Keep never does.
        foreach (array_diff_key($settings, ['age' => true]) as $kind => $others) {
            if (is_array($others) && $others !== []) {
                $keys[] = $kind;
            }
        }

        sort($keys);

        return $keys;
    }

    /** @return list<string> what a folder in the project holds */
    private function list(string $folder): array
    {
        // An unreadable folder must never look like an empty one: the parent's values would take over.
        return @scandir("{$this->directory}/{$folder}") ?: throw new StoreFailed("Can't read the folder [{$folder}].");
    }

    private function content(string $key): string
    {
        $content = @file_get_contents("{$this->directory}/{$this->file($key)}");

        return $content === false ? throw new StoreFailed("Can't read [{$this->file($key)}].") : $content;
    }

    private function file(string $key): string
    {
        return ".keep/{$this->environment}/{$key}.json";
    }

    private function fullName(string $key): string
    {
        return "{$this->environment}/{$key}";
    }

    private function notFound(string $key): KeyNotFound
    {
        return new KeyNotFound("[{$key}] has no value in [{$this->environment}].");
    }
}
