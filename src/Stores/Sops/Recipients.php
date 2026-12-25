<?php

declare(strict_types=1);

namespace STS\Keep\Stores\Sops;

use STS\Keep\Exceptions\InvalidProject;
use STS\Keep\Exceptions\StoreFailed;
use STS\Keep\File;

/**
 * Who can open each environment, kept in .keep/.sops.yaml.
 *
 * SOPS reads the same file. It's written as JSON, which is also valid YAML.
 */
final readonly class Recipients
{
    public const FILE = '.keep/.sops.yaml';

    /**
     * @param  array<string, list<string>>  $environments  public keys by environment
     * @param  array<string, string>  $people  a name for each public key, if it was given one
     */
    private function __construct(
        private string $directory,
        private array $environments = [],
        private array $people = [],
    ) {}

    /** @param string $directory the one that holds keep.json */
    public static function load(string $directory): self
    {
        $path = $directory.'/'.self::FILE;

        if (! is_file($path)) {
            return new self($directory);
        }

        $data = json_decode((string) file_get_contents($path), true);

        if (! is_array($data) || array_diff(array_keys($data), ['creation_rules', 'people']) !== [] || ! is_array($data['creation_rules'] ?? null)) {
            throw self::unexpected('it holds something Keep did not write');
        }

        $environments = [];

        // SOPS uses the first rule that matches, so a rule Keep doesn't recognize could let someone in unseen.
        foreach ($data['creation_rules'] as $rule) {
            if (! is_array($rule) || array_diff(array_keys($rule), ['path_regex', 'age']) !== []
                || ! is_string($rule['path_regex'] ?? null) || preg_match('#^\^([a-z0-9][a-z0-9-]*)/$#D', $rule['path_regex'], $match) !== 1
                || isset($environments[$match[1]])) {
                throw self::unexpected('it has a rule Keep did not write');
            }

            $keys = $rule['age'] ?? null;

            if (! is_array($keys) || $keys === [] || array_filter($keys, self::isPublicKey(...)) !== $keys) {
                throw self::unexpected("the rule for [{$match[1]}] must list age public keys");
            }

            $environments[$match[1]] = array_values($keys);
        }

        $people = $data['people'] ?? [];

        if (! is_array($people) || array_filter($people, is_string(...)) !== $people) {
            throw self::unexpected('people must give each key a name');
        }

        return new self($directory, $environments, $people);
    }

    /** @return array<string, ?string> the name of each person, by public key */
    public function for(string $environment): array
    {
        $keys = $this->environments[$environment] ?? [];

        return array_combine($keys, array_map(fn (string $key) => $this->people[$key] ?? null, $keys));
    }

    public function with(string $environment, string $key, ?string $name): self
    {
        if (! self::isPublicKey($key)) {
            throw new StoreFailed('That is not an age public key. One starts with age1 and is safe to share. Create a pair with age-keygen.');
        }

        $keys = array_unique([...$this->environments[$environment] ?? [], $key]);
        sort($keys);

        return new self(
            $this->directory,
            array_replace($this->environments, [$environment => $keys]),
            $name === null ? $this->people : array_replace($this->people, [$key => $name]),
        );
    }

    public function without(string $environment, string $key): self
    {
        $environments = $this->environments;
        $environments[$environment] = array_values(array_diff($environments[$environment] ?? [], [$key]));
        $environments = array_filter($environments);
        $used = array_flip(array_merge([], ...array_values($environments)));

        return new self($this->directory, $environments, array_intersect_key($this->people, $used));
    }

    /** @return array{creation_rules: list<array{path_regex: string, age: list<string>}>, people: array<string, string>} */
    public function toArray(): array
    {
        $environments = $this->environments;
        $people = $this->people;
        ksort($environments);
        ksort($people);

        return [
            'creation_rules' => array_map(
                fn (string $environment, array $keys) => ['path_regex' => "^{$environment}/", 'age' => $keys],
                array_map(strval(...), array_keys($environments)),
                array_values($environments),
            ),
            'people' => $people,
        ];
    }

    public function toJson(): string
    {
        $data = $this->toArray();
        $data['people'] = (object) $data['people'];

        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }

    public function save(): void
    {
        File::write($this->directory.'/'.self::FILE, $this->toJson());
    }

    private static function isPublicKey(mixed $key): bool
    {
        return is_string($key) && preg_match('/^age1[a-z0-9]+$/D', $key) === 1;
    }

    private static function unexpected(string $reason): InvalidProject
    {
        return new InvalidProject("Keep can't use ".self::FILE.": {$reason}. Change it with keep grant and keep revoke, not by hand.");
    }
}
