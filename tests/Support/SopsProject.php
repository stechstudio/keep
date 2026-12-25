<?php

declare(strict_types=1);

namespace STS\Keep\Tests\Support;

use STS\Keep\Keep;
use STS\Keep\Stores\ProjectStoreFactory;
use STS\Keep\Stores\Sops\Recipients;
use STS\Keep\Stores\SopsStore;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/** A git project that keeps its secrets in SOPS files, opened with the real sops program. */
final class SopsProject
{
    /** @var array<string, array{private: string, public: string}> */
    private static array $people = [];

    public readonly string $directory;

    /** @param list<string> $environments the ones alice can open */
    public function __construct(array $environments = ['local', 'staging', 'production', 'production-us', 'production-ca'])
    {
        $this->directory = projectDirectory(['store' => 'sops']);
        $this->git('init', '--quiet', '--initial-branch=main');

        $recipients = Recipients::load($this->directory);

        foreach ($environments as $environment) {
            $recipients = $recipients->with($environment, self::publicKey('alice'), 'alice');
        }

        $recipients->save();
        $this->commit('Set up');
        self::use('alice');
    }

    /** Skips the test when sops isn't installed, except in CI, where that would hide everything. */
    public static function missing(): bool
    {
        $finder = new ExecutableFinder;

        return getenv('CI') === false && ($finder->find('sops') === null || $finder->find('age-keygen') === null);
    }

    /** Makes this person's key the one this machine has. */
    public static function use(?string $person): void
    {
        setVariable('SOPS_AGE_KEY', $person === null ? null : self::privateKey($person));
    }

    public static function publicKey(string $person): string
    {
        return self::person($person)['public'];
    }

    public static function privateKey(string $person): string
    {
        return self::person($person)['private'];
    }

    public function keep(): Keep
    {
        return new Keep($this->directory, new ProjectStoreFactory, FakeCloud::unreachable());
    }

    public function store(string $environment = 'production'): SopsStore
    {
        $project = $this->keep()->project();
        $store = (new ProjectStoreFactory)->make($project, $project->environment($environment));

        return $store instanceof SopsStore ? $store : throw new \LogicException('Not a SOPS project.');
    }

    public function path(string $file): string
    {
        return "{$this->directory}/.keep/{$file}";
    }

    public function commit(string $message = 'Change'): void
    {
        $this->git('add', '--all');
        $this->git('commit', '--quiet', '--allow-empty', '--message', $message);
    }

    public function git(string ...$arguments): string
    {
        return (new Process(['git', ...$arguments], $this->directory))->mustRun()->getOutput();
    }

    /** @return array{private: string, public: string} */
    private static function person(string $name): array
    {
        return self::$people[$name] ??= (function () {
            $output = (new Process(['age-keygen']))->mustRun()->getOutput();
            preg_match('/public key: (age1\w+)\s+(AGE-SECRET-KEY-\w+)/', $output, $found);

            return ['public' => $found[1], 'private' => $found[2]];
        })();
    }
}
