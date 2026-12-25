<?php

declare(strict_types=1);

namespace STS\Keep\Stores;

use Aws\AwsClientInterface;
use Aws\Exception\AwsException;
use STS\Keep\Exceptions\KeepException;
use STS\Keep\Exceptions\KeyNotFound;
use STS\Keep\Exceptions\Locked;
use STS\Keep\Exceptions\UnwritableValue;
use STS\Keep\Stores\Aws\AwsStore;
use STS\Keep\Stores\Aws\Blank;

/** One encrypted parameter per key, such as /acme/production/DB_PASSWORD. */
final class ParameterStore extends AwsStore
{
    private const LIMIT = 8192;

    public function names(array $expected = []): array
    {
        try {
            return $this->keys('DescribeParameters', [
                'ParameterFilters' => [['Key' => 'Path', 'Option' => 'OneLevel', 'Values' => [$this->path()]]],
                'MaxResults' => 50,
            ]);
        } catch (Locked) {
            // The read policy covers this environment only, so it can't use the call above.
            return $this->keys('GetParametersByPath', $this->everything(decrypt: false));
        }
    }

    public function read(array $expected = []): array
    {
        $values = [];

        foreach ($this->pages('GetParametersByPath', $this->everything(decrypt: true)) as $page) {
            foreach ($page['Parameters'] ?? [] as $parameter) {
                $values[$this->key($parameter)] = Blank::decode($parameter['Value']);
            }
        }

        return $values;
    }

    public function set(string $key, string $value): ?string
    {
        $value = Blank::encode($key, $value);

        if (strlen($value) > self::LIMIT) {
            throw new UnwritableValue("The value for [{$key}] is over 8 KB, the most Parameter Store can hold.");
        }

        $result = $this->call('PutParameter', [
            'Name' => $this->path($key),
            'Value' => $value,
            'Type' => 'SecureString',
            'KeyId' => $this->encryptionKey(),
            'Tier' => 'Intelligent-Tiering',
            'Overwrite' => true,
        ]);

        return ($result['Tier'] ?? null) === 'Advanced'
            ? "[{$key}] is over 4 KB, or once was, so AWS charges a few cents a month for it."
            : null;
    }

    public function delete(string $key): void
    {
        $this->for($key, fn () => $this->call('DeleteParameter', ['Name' => $this->path($key)]));
    }

    public function deleteWarning(): string
    {
        return "Deleting also removes the earlier values, so keep restore can't bring it back.";
    }

    public function history(string $key): array
    {
        return $this->for($key, function () use ($key) {
            $versions = [];

            foreach ($this->pages('GetParameterHistory', ['Name' => $this->path($key), 'WithDecryption' => true, 'MaxResults' => 50]) as $page) {
                foreach ($page['Parameters'] ?? [] as $version) {
                    array_unshift($versions, new Version(
                        id: (string) $version['Version'],
                        value: Blank::decode($version['Value']),
                        changedAt: isset($version['LastModifiedDate']) ? \DateTimeImmutable::createFromInterface($version['LastModifiedDate']) : null,
                        changedBy: isset($version['LastModifiedUser']) ? basename($version['LastModifiedUser']) : null,
                    ));
                }
            }

            return $versions === [] ? throw new KeyNotFound : $versions;
        });
    }

    protected function client(): AwsClientInterface
    {
        return $this->session->ssm();
    }

    protected function explain(AwsException $e): ?KeepException
    {
        return match ($e->getAwsErrorCode()) {
            'ParameterNotFound' => new KeyNotFound,
            'InvalidKeyId' => $this->noEncryptionKey(),
            default => null,
        };
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function for(string $key, callable $work): mixed
    {
        try {
            return $work();
        } catch (KeyNotFound) {
            throw new KeyNotFound("[{$key}] has no value in [{$this->environment}].");
        }
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return list<string>
     */
    private function keys(string $operation, array $arguments): array
    {
        $keys = [];

        foreach ($this->pages($operation, $arguments) as $page) {
            foreach ($page['Parameters'] ?? [] as $parameter) {
                $keys[] = $this->key($parameter);
            }
        }

        return $keys;
    }

    /** @return array<string, mixed> */
    private function everything(bool $decrypt): array
    {
        return ['Path' => $this->path(), 'Recursive' => false, 'WithDecryption' => $decrypt, 'MaxResults' => 10];
    }

    private function path(?string $key = null): string
    {
        return "/{$this->app}/{$this->environment}".($key === null ? '' : "/{$key}");
    }

    /** @param array{Name: string} $parameter */
    private function key(array $parameter): string
    {
        return basename($parameter['Name']);
    }
}
