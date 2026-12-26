<?php

declare(strict_types=1);

namespace STS\Keep;

use STS\Keep\Exceptions\InvalidProject;

/** Which login opens each environment on this machine. Lives outside the project and never holds a secret. */
final readonly class Machine
{
    private const SETTINGS = ['aws_profile', 'key_command', 'key_file'];

    /** @param array<string, array<string, string>> $logins */
    private function __construct(private array $logins) {}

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

        foreach ($logins as $environment => $login) {
            if (! is_array($login) || $login === []
                || array_diff(array_keys($login), self::SETTINGS) !== []
                || array_filter($login, is_string(...)) !== $login) {
                throw new InvalidProject("[{$path}] needs an aws_profile, a key_file or a key_command for [{$environment}].");
            }
        }

        return new self($logins);
    }

    /** @return array<string, string> the environment's own login, or its parent's, or the default one */
    public function loginFor(EnvironmentDefinition $environment): array
    {
        return $this->logins[$environment->name]
            ?? $this->logins[$environment->parent ?? '']
            ?? $this->logins['default']
            ?? [];
    }

    public function profileFor(EnvironmentDefinition $environment): ?string
    {
        return $this->loginFor($environment)['aws_profile'] ?? null;
    }

    public function defaultProfile(): ?string
    {
        return $this->logins['default']['aws_profile'] ?? null;
    }
}
