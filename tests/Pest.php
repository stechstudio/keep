<?php

declare(strict_types=1);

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
