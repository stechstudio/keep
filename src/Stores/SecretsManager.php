<?php

declare(strict_types=1);

namespace STS\Keep\Stores;

use Aws\AwsClientInterface;
use Aws\Exception\AwsException;
use STS\Keep\Exceptions\KeepException;
use STS\Keep\Exceptions\KeyNotFound;
use STS\Keep\Exceptions\StoreFailed;
use STS\Keep\Exceptions\UnwritableValue;
use STS\Keep\Stores\Aws\AwsStore;
use STS\Keep\Stores\Aws\Blank;
use STS\Keep\Stores\Aws\UnusableSecret;

/** One secret per key, such as acme/production/DB_PASSWORD. */
final class SecretsManager extends AwsStore
{
    private const LIMIT = 65536;

    private const BATCH = 20;

    public function names(array $expected = []): array
    {
        $listed = $this->listed();

        // A new secret can take minutes to show up in the listing, so look up what should be there.
        return [...$listed, ...array_values(array_filter(array_diff($expected, $listed), $this->exists(...)))];
    }

    public function read(array $expected = []): array
    {
        $keys = array_values(array_unique([...$this->listed(), ...$expected]));
        $values = [];

        foreach (array_chunk($keys, self::BATCH) as $batch) {
            $values += $this->readBatch($batch);
        }

        return $values;
    }

    public function set(string $key, string $value): ?string
    {
        $value = Blank::encode($key, $value);

        if (strlen($value) > self::LIMIT) {
            throw new UnwritableValue("The value for [{$key}] is over 64 KB, the most Secrets Manager can hold.");
        }

        try {
            $this->update($key, $value);
        } catch (KeyNotFound) {
            $this->create($key, $value);
        } catch (UnusableSecret $e) {
            if ($this->exists($key)) {
                throw $e;
            }

            $this->bringBack($key, $value);
        }

        return null;
    }

    public function delete(string $key): void
    {
        $this->existing($key, fn () => $this->call('DeleteSecret', ['SecretId' => $this->path($key), 'RecoveryWindowInDays' => 30]));
    }

    public function deleteWarning(): string
    {
        return 'AWS keeps a deleted value for 30 days. Until then, setting the key again also brings back its history.';
    }

    public function history(string $key): array
    {
        return $this->existing($key, function () use ($key) {
            if (! $this->exists($key)) {
                throw new KeyNotFound;
            }

            $versions = [];

            foreach ($this->pages('ListSecretVersionIds', ['SecretId' => $this->path($key), 'IncludeDeprecated' => true, 'MaxResults' => 100]) as $page) {
                array_push($versions, ...$page['Versions'] ?? []);
            }

            // Changes made within a moment of each other can share a date, so trust AWS's labels first.
            $rank = fn (array $version) => [
                in_array('AWSCURRENT', $version['VersionStages'] ?? [], true),
                in_array('AWSPREVIOUS', $version['VersionStages'] ?? [], true),
                (float) $version['CreatedDate']->format('U.u'),
            ];
            usort($versions, fn (array $a, array $b) => $rank($b) <=> $rank($a));

            $history = array_map(fn (array $version) => new Version(
                id: $version['VersionId'],
                value: $this->decode($key, $this->call('GetSecretValue', [
                    'SecretId' => $this->path($key),
                    'VersionId' => $version['VersionId'],
                ])['SecretString'] ?? null),
                changedAt: \DateTimeImmutable::createFromInterface($version['CreatedDate']),
            ), $versions);

            return $history === [] ? throw new KeyNotFound : $history;
        });
    }

    protected function client(): AwsClientInterface
    {
        return $this->session->secretsManager();
    }

    protected function explain(AwsException $e): ?KeepException
    {
        $code = $e->getAwsErrorCode();

        // AWS doesn't say which code it uses for a missing encryption key, and nothing else here can cause these.
        if ($code === 'EncryptionFailure'
            || ($e->getCommand()->getName() === 'CreateSecret' && in_array($code, ['ResourceNotFoundException', 'InvalidParameterException'], true))) {
            return $this->noEncryptionKey();
        }

        return match ($code) {
            'ResourceNotFoundException' => new KeyNotFound,
            'InvalidRequestException' => new UnusableSecret("AWS refused {$e->getCommand()->getName()} for [{$this->environment}]: {$code}."),
            default => null,
        };
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    private function readBatch(array $keys): array
    {
        $values = [];
        $absent = [];

        foreach ($this->pages('BatchGetSecretValue', ['SecretIdList' => array_map($this->path(...), $keys)]) as $page) {
            foreach ($page['SecretValues'] ?? [] as $secret) {
                $key = basename($secret['Name']);
                $values[$key] = $this->decode($key, $secret['SecretString'] ?? null);
            }

            // AWS answers with success even when it couldn't read some of them.
            foreach ($page['Errors'] ?? [] as $error) {
                $absent[] = $this->absent(basename($error['SecretId']), $error['ErrorCode']);
            }
        }

        $unexplained = array_diff($keys, array_keys($values), $absent);

        if ($unexplained !== []) {
            throw new StoreFailed("AWS didn't answer for: ".implode(', ', $unexplained)." in [{$this->environment}].");
        }

        return $values;
    }

    /** Returns the key if the error means it has no value, and fails otherwise. */
    private function absent(string $key, string $code): string
    {
        return match (true) {
            $code === 'ResourceNotFoundException',
            $code === 'InvalidRequestException' && ! $this->exists($key) => $key,
            str_starts_with($code, 'AccessDenied') => throw $this->locked("AWS refused to read [{$key}]."),
            default => throw new StoreFailed("AWS couldn't read [{$key}] in [{$this->environment}]: {$code}."),
        };
    }

    private function decode(string $key, ?string $value): string
    {
        return $value === null
            ? throw new StoreFailed("[{$key}] in [{$this->environment}] holds binary data, which Keep doesn't support.")
            : Blank::decode($value);
    }

    /** @return list<string> */
    private function listed(): array
    {
        $prefix = $this->path('');
        $keys = [];

        foreach ($this->pages('ListSecrets', ['Filters' => [['Key' => 'name', 'Values' => [$prefix]]], 'MaxResults' => 100]) as $page) {
            foreach ($page['SecretList'] ?? [] as $secret) {
                $key = substr($secret['Name'], strlen($prefix));

                if (str_starts_with($secret['Name'], $prefix) && ! str_contains($key, '/')) {
                    $keys[] = $key;
                }
            }
        }

        return $keys;
    }

    /** False if there is no such secret, or it's waiting to be deleted. */
    private function exists(string $key): bool
    {
        try {
            return ! isset($this->call('DescribeSecret', ['SecretId' => $this->path($key)])['DeletedDate']);
        } catch (KeyNotFound) {
            return false;
        }
    }

    /** A deleted secret has to come back with its old value before it can get a new one. */
    private function bringBack(string $key, string $value): void
    {
        $this->call('RestoreSecret', ['SecretId' => $this->path($key)]);

        try {
            $this->update($key, $value);
        } catch (KeepException $e) {
            try {
                $this->delete($key);
            } catch (KeepException) {
                throw new StoreFailed("{$e->getMessage()} [{$key}] was deleted, but AWS may use its old value again now. To delete it, run: vendor/bin/keep delete {$key} --env={$this->environment}", previous: $e);
            }

            throw $e;
        }
    }

    private function update(string $key, string $value): void
    {
        $this->call('UpdateSecret', [
            'SecretId' => $this->path($key),
            'SecretString' => $value,
            'KmsKeyId' => $this->encryptionKey(),
        ]);
    }

    private function create(string $key, string $value): void
    {
        $this->call('CreateSecret', [
            'Name' => $this->path($key),
            'SecretString' => $value,
            'KmsKeyId' => $this->encryptionKey(),
        ]);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function existing(string $key, callable $work): mixed
    {
        try {
            return $work();
        } catch (KeyNotFound|UnusableSecret $e) {
            if ($e instanceof UnusableSecret && $this->exists($key)) {
                throw $e;
            }

            throw new KeyNotFound("[{$key}] has no value in [{$this->environment}].");
        }
    }

    private function path(string $key): string
    {
        return "{$this->app}/{$this->environment}/{$key}";
    }
}
