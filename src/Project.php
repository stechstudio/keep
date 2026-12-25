<?php

declare(strict_types=1);

namespace STS\Keep;

use JsonException;
use stdClass;
use STS\Keep\Cloud\Link;
use STS\Keep\Exceptions\InvalidProject;

/** The project's keep.json. */
final class Project
{
    public const FILE = 'keep.json';

    public const STORES = ['aws-ssm', 'aws-secrets-manager', 'sops'];

    /** @var array<string, EnvironmentDefinition> */
    private array $environments = [];

    /** @var array<string, KeyRule> */
    private array $keys = [];

    private function __construct(
        public readonly string $directory,
        public readonly string $app,
        public readonly string $store,
        private readonly stdClass $data,
    ) {
        $this->readEnvironments();
        $this->readKeys();
    }

    public static function find(string $directory): self
    {
        for ($current = $directory; ; $current = dirname($current)) {
            if (is_file($current.'/'.self::FILE)) {
                return self::fromJson($current, (string) file_get_contents($current.'/'.self::FILE));
            }

            if ($current === dirname($current)) {
                throw new InvalidProject('No '.self::FILE." found in [{$directory}] or above it. Run keep init to create one.");
            }
        }
    }

    /** @param array<string, mixed> $data */
    public static function create(string $directory, array $data): self
    {
        if (is_file($directory.'/'.self::FILE)) {
            throw new InvalidProject("[{$directory}] already has a ".self::FILE.'.');
        }

        $project = self::fromJson($directory, json_encode($data, JSON_THROW_ON_ERROR));
        $project->save();

        return $project;
    }

    /** @return array<string, EnvironmentDefinition> */
    public function environments(): array
    {
        return $this->environments;
    }

    public function environment(string $name): EnvironmentDefinition
    {
        return $this->environments[$name] ?? throw new InvalidProject(
            "There is no environment named [{$name}]. Choose from: ".implode(', ', array_keys($this->environments)).'.'
        );
    }

    /** @return array<string, KeyRule> */
    public function keys(): array
    {
        return $this->keys;
    }

    public function addKey(KeyRule $rule): void
    {
        array_map($this->environment(...), $rule->only);

        $keys = get_object_vars($this->data->keys);
        $keys[$rule->name] = (object) $rule->toArray();
        ksort($keys);

        $this->data->keys = (object) $keys;
        $this->readKeys();
        $this->save();
    }

    public function removeKey(string $name): void
    {
        unset($this->data->keys->{$name});

        $this->readKeys();
        $this->save();
    }

    private static function fromJson(string $directory, string $json): self
    {
        try {
            $data = json_decode($json, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidProject(self::FILE." is not valid JSON: {$e->getMessage()}.");
        }

        if (! $data instanceof stdClass) {
            throw new InvalidProject(self::FILE.' must hold a JSON object.');
        }

        $app = $data->app ?? null;
        $store = $data->store ?? null;

        if (! is_string($app) || ! self::validName($app) || str_starts_with($app, 'aws') || str_starts_with($app, 'ssm')) {
            throw new InvalidProject('The app name '.self::describe($app)." can't be used. Use lowercase letters, numbers and hyphens, and don't start with aws or ssm.");
        }

        if (! in_array($store, self::STORES, true)) {
            throw new InvalidProject('The store '.self::describe($store).' is not supported. Choose from: '.implode(', ', self::STORES).'.');
        }

        // PHP writes an empty map as a list, so accept both.
        $data->keys = ($data->keys ?? []) === [] ? new stdClass : $data->keys;

        return new self($directory, $app, $store, $data);
    }

    private function save(): void
    {
        $json = json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        if (@file_put_contents($this->directory.'/'.self::FILE, $json."\n", LOCK_EX) === false) {
            throw new InvalidProject("Can't write to [{$this->directory}/".self::FILE.'].');
        }
    }

    private function readEnvironments(): void
    {
        $environments = $this->data->environments ?? null;

        if (! $environments instanceof stdClass || get_object_vars($environments) === []) {
            throw new InvalidProject(self::FILE.' must list at least one entry under environments.');
        }

        $all = get_object_vars($environments);
        $project = get_object_vars($this->data);

        foreach ($all as $name => $settings) {
            $name = (string) $name;

            if (! self::validName($name)) {
                throw new InvalidProject("[{$name}] can't be used as an environment name. Use lowercase letters, numbers and hyphens.");
            }

            $settings = $this->settings($name, $settings);
            $parentName = $this->text($name, $settings, 'extends');
            $parent = [];

            if ($parentName !== null) {
                if (! array_key_exists($parentName, $all) || $parentName === $name) {
                    throw new InvalidProject("The environment [{$name}] extends [{$parentName}], which can't be its parent.");
                }

                $parent = $this->settings($parentName, $all[$parentName]);

                if (isset($parent['extends'])) {
                    throw new InvalidProject("The environment [{$name}] extends [{$parentName}], which has a parent of its own. Only one level is allowed.");
                }
            }

            $this->environments[$name] = new EnvironmentDefinition(
                name: $name,
                parent: $parentName,
                protected: $this->flag($name, $settings, 'protected')
                    ?? $this->flag($name, $parent, 'protected')
                    ?? false,
                deployable: $this->flag($name, $settings, 'deployable') ?? true,
                region: $this->text($name, $settings, 'region')
                    ?? $this->text($name, $parent, 'region')
                    ?? $this->text(self::FILE, $project, 'region'),
                account: $this->text($name, $settings, 'account')
                    ?? $this->text($name, $parent, 'account')
                    ?? $this->text(self::FILE, $project, 'account'),
                cloud: $this->cloud($name, $settings['cloud'] ?? null),
            );
        }
    }

    private function readKeys(): void
    {
        if (! $this->data->keys instanceof stdClass) {
            throw new InvalidProject('keys must hold a JSON object.');
        }

        $this->keys = [];

        foreach (get_object_vars($this->data->keys) as $name => $settings) {
            $name = (string) $name;
            $settings = $this->settings($name, $settings);
            $only = $settings['only'] ?? [];

            if (! is_array($only) || array_filter($only, is_string(...)) !== $only) {
                throw new InvalidProject("only must be a list of environments for [{$name}].");
            }

            $only = array_values($only);
            array_map($this->environment(...), $only);

            $this->keys[$name] = new KeyRule(
                name: $name,
                plain: $this->flag($name, $settings, 'plain') ?? false,
                optional: $this->flag($name, $settings, 'optional') ?? false,
                only: $only,
            );
        }
    }

    private function cloud(string $name, mixed $settings): ?Link
    {
        $app = $settings instanceof stdClass ? $settings->app ?? null : null;
        $environment = $settings instanceof stdClass ? $settings->environment ?? null : null;

        return match (true) {
            $settings === null => null,
            is_string($app) && $app !== '' && is_string($environment) && $environment !== '' => new Link($app, $environment),
            default => throw new InvalidProject("cloud must hold an app and an environment for [{$name}]."),
        };
    }

    /** @return array<string, mixed> */
    private function settings(string $name, mixed $settings): array
    {
        if ($settings instanceof stdClass) {
            return get_object_vars($settings);
        }

        return $settings === [] ? [] : throw new InvalidProject("The settings for [{$name}] must be a JSON object.");
    }

    /** @param array<string, mixed> $settings */
    private function flag(string $name, array $settings, string $key): ?bool
    {
        $value = $settings[$key] ?? null;

        return $value === null || is_bool($value)
            ? $value
            : throw new InvalidProject("{$key} must be true or false for [{$name}].");
    }

    /** @param array<string, mixed> $settings */
    private function text(string $name, array $settings, string $key): ?string
    {
        $value = $settings[$key] ?? null;

        return $value === null || is_string($value)
            ? $value
            : throw new InvalidProject("{$key} must be text for [{$name}].");
    }

    private static function validName(string $name): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9-]*$/D', $name) === 1;
    }

    private static function describe(mixed $value): string
    {
        return is_string($value) ? "[{$value}]" : '(missing)';
    }
}
