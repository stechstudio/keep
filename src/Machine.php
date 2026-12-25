<?php

declare(strict_types=1);

namespace STS\Keep;

use STS\Keep\Exceptions\InvalidProject;

/** Which login opens each environment on this machine. Lives outside the project and never holds a secret. */
final readonly class Machine
{
    /** @param array<string, string> $profiles */
    private function __construct(private array $profiles) {}

    public static function path(string $app): string
    {
        $config = getenv('XDG_CONFIG_HOME') ?: getenv('HOME').'/.config';

        return "{$config}/keep/{$app}.json";
    }

    public static function load(string $app): self
    {
        $path = self::path($app);

        if (! is_file($path)) {
            return new self([]);
        }

        $data = json_decode((string) file_get_contents($path), true);
        $logins = is_array($data) ? $data['logins'] ?? [] : null;

        if (! is_array($logins)) {
            throw new InvalidProject("[{$path}] must hold a JSON object with a list of logins.");
        }

        $profiles = [];

        foreach ($logins as $environment => $login) {
            $profile = is_array($login) ? $login['aws_profile'] ?? null : null;

            if (! is_string($profile)) {
                throw new InvalidProject("[{$path}] needs an aws_profile for [{$environment}].");
            }

            $profiles[(string) $environment] = $profile;
        }

        return new self($profiles);
    }

    public function profileFor(EnvironmentDefinition $environment): ?string
    {
        return $this->profiles[$environment->name]
            ?? $this->profiles[$environment->parent ?? '']
            ?? $this->defaultProfile();
    }

    public function defaultProfile(): ?string
    {
        return $this->profiles['default'] ?? null;
    }
}
