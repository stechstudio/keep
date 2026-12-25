<?php

declare(strict_types=1);

// Keep the tests away from this machine's own logins, keys and settings.
$unset = [
    'XDG_CONFIG_HOME', 'XDG_DATA_HOME', 'KEEP_ENV', 'LARAVEL_CLOUD_TOKEN',
    'SOPS_AGE_KEY', 'SOPS_AGE_KEY_FILE', 'SOPS_AGE_KEY_CMD', 'SOPS_AGE_RECIPIENTS',
];
array_map(fn (string $name) => setVariable($name, null), $unset);
setVariable('HOME', temporaryDirectory());
setVariable('GIT_CONFIG_GLOBAL', '/dev/null');
setVariable('GIT_CONFIG_NOSYSTEM', '1');
setVariable('GIT_AUTHOR_NAME', 'Tester');
setVariable('GIT_AUTHOR_EMAIL', 'tester@example.com');
setVariable('GIT_COMMITTER_NAME', 'Tester');
setVariable('GIT_COMMITTER_EMAIL', 'tester@example.com');

/** Sets an environment variable for this process and the programs it starts, or removes it. */
function setVariable(string $name, ?string $value): void
{
    putenv($value === null ? $name : "{$name}={$value}");

    if ($value === null) {
        unset($_SERVER[$name], $_ENV[$name]);
    } else {
        $_SERVER[$name] = $value;
    }
}

/** A new empty folder that is removed when the test run ends. */
function temporaryDirectory(): string
{
    $path = sys_get_temp_dir().'/keep-'.bin2hex(random_bytes(6));
    mkdir($path, 0700);

    register_shutdown_function(function () use ($path) {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $item->isDir() && ! $item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($path);
    });

    return (string) realpath($path);
}

/** @param array<string, mixed> $overrides */
function projectData(array $overrides = []): array
{
    return array_replace([
        'app' => 'acme',
        'store' => 'aws-ssm',
        'region' => 'us-east-1',
        'account' => '123456789012',
        'environments' => [
            'local' => (object) [],
            'staging' => (object) [],
            'production' => ['protected' => true, 'deployable' => false],
            'production-us' => ['extends' => 'production'],
            'production-ca' => ['extends' => 'production', 'region' => 'ca-central-1'],
        ],
        'keys' => (object) [],
    ], $overrides);
}

/** @param array<string, mixed> $overrides */
function projectDirectory(array $overrides = []): string
{
    $directory = temporaryDirectory();
    file_put_contents($directory.'/keep.json', json_encode(projectData($overrides), JSON_PRETTY_PRINT));

    return $directory;
}
