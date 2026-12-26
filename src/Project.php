<?php

declare(strict_types=1);

namespace STS\Keep;

use Closure;
use JsonException;
use stdClass;
use STS\Keep\Cloud\Link;
use STS\Keep\Cloud\Reference;
use STS\Keep\Exceptions\InvalidProject;
use STS\Keep\Exceptions\UnwritableValue;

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
        private stdClass $data,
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
        $project = self::fromJson($directory, json_encode($data, JSON_THROW_ON_ERROR));

        return Lock::on($directory, function () use ($directory, $project) {
            if (is_file($directory.'/'.self::FILE)) {
                throw new InvalidProject("[{$directory}] already has a ".self::FILE.'.');
            }

            File::write($directory.'/'.self::FILE, $project->toJson());

            return $project;
        });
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

    /** Lists the keys that aren't listed yet. The others keep their settings. */
    public function addKeys(KeyRule ...$rules): void
    {
        $this->change(function (self $latest) use ($rules) {
            foreach ($rules as $rule) {
                $latest->data->keys->{$rule->name} ??= (object) $rule->toArray();
            }
        });
    }

    /**
     * Refuses if someone turned one of these into a key that commands may show, after this was read.
     * A value that was typed as a secret must not end up there.
     *
     * @param  KeyRule  ...$rules  settings for the keys that weren't listed yet
     */
    public function ensureStillHidden(KeyRule ...$rules): void
    {
        $latest = self::find($this->directory)->keys;

        foreach ($rules as $rule) {
            if (($latest[$rule->name]->plain ?? false) && ! ($this->keys[$rule->name] ?? $rule)->plain) {
                throw new UnwritableValue("[{$rule->name}] isn't a secret any more, because someone just changed keep.json. Commands would show its value. Nothing was saved. If that's right, run this again.");
            }
        }
    }

    /** Gives a key new settings, for every environment. */
    public function changeKey(KeyRule $rule): void
    {
        $this->change(function (self $latest) use ($rule) {
            $settings = $latest->data->keys->{$rule->name} ?? [];
            $notes = array_diff_key((array) $settings, ['plain' => true, 'optional' => true, 'only' => true]);
            $latest->data->keys->{$rule->name} = (object) [...$rule->toArray(), ...$notes];
        });
    }

    public function removeKey(string $name): void
    {
        $this->change(function (self $latest) use ($name) {
            unset($latest->data->keys->{$name});
        });
    }

    /**
     * Changes the file as it is now, not as it was when this was read.
     *
     * @param  Closure(self): void  $change
     */
    private function change(Closure $change): void
    {
        Lock::on($this->directory, function () use ($change) {
            $path = $this->directory.'/'.self::FILE;
            $json = (string) @file_get_contents($path);
            $latest = self::fromJson($this->directory, $json);

            $change($latest);

            $keys = get_object_vars($latest->data->keys);
            ksort($keys);
            $latest->data->keys = (object) $keys;
            $latest->readKeys();

            $content = $latest->toJson();

            if ($content !== $json) {
                File::write($path, $content);
            }

            $this->data = $latest->data;
            $this->environments = $latest->environments;
            $this->keys = $latest->keys;
        });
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
        if (($data->keys ?? null) === []) {
            $data->keys = new stdClass;
        }

        // Without this list, nothing would be required, so don't guess that it's empty.
        if (! ($data->keys ?? null) instanceof stdClass) {
            throw new InvalidProject(self::FILE.' must list the keys your app needs under "keys". Use {} if there are none yet.');
        }

        return new self($directory, $app, $store, $data);
    }

    private function toJson(): string
    {
        return json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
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
                // A child shows and changes what its parent protects, so it can't opt out.
                protected: in_array(true, [$this->flag($name, $settings, 'protected'), $this->flag($name, $parent, 'protected')], true),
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
        if ($settings === null) {
            return null;
        }

        $app = $this->reference($settings, 'app');
        $environment = $this->reference($settings, 'environment');

        return $app !== null && $environment !== null
            ? new Link($app, $environment)
            : throw new InvalidProject("cloud must hold an app and an environment for [{$name}]. Give each one by name, or by ID as app_id and environment_id, but not both.");
    }

    /** @return Reference|null null unless there is exactly one, by name or by ID */
    private function reference(mixed $settings, string $kind): ?Reference
    {
        $given = $settings instanceof stdClass
            ? array_intersect_key(get_object_vars($settings), [$kind => true, "{$kind}_id" => true])
            : [];
        $value = reset($given);

        return count($given) === 1 && is_string($value) && $value !== ''
            ? new Reference($value, isId: ! isset($given[$kind]))
            : null;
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
