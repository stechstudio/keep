<?php

declare(strict_types=1);

namespace STS\Keep\Stores\Aws;

use Aws\AwsClientInterface;
use Aws\Exception\AwsException;
use Aws\Exception\CredentialsException;
use Aws\ResultInterface;
use Generator;
use STS\Keep\Exceptions\KeepException;
use STS\Keep\Exceptions\Locked;
use STS\Keep\Exceptions\LoginExpired;
use STS\Keep\Exceptions\StoreFailed;
use STS\Keep\Stores\Store;

/** What the AWS stores share: calling AWS, and explaining what went wrong. */
abstract class AwsStore implements Store
{
    private const EXPIRED = [
        'ExpiredToken', 'ExpiredTokenException', 'RequestExpired', 'InvalidClientTokenId',
        'UnrecognizedClientException', 'InvalidSignatureException', 'SignatureDoesNotMatch', 'MissingAuthenticationToken',
    ];

    public function __construct(
        protected readonly Session $session,
        protected readonly string $app,
        protected readonly string $environment,
    ) {}

    abstract protected function client(): AwsClientInterface;

    /** An error only this store knows how to explain. */
    abstract protected function explain(AwsException $e): ?KeepException;

    protected function encryptionKey(): string
    {
        return "alias/keep/{$this->app}/{$this->environment}";
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return ResultInterface<string, mixed>
     */
    protected function call(string $operation, array $arguments): ResultInterface
    {
        try {
            $this->session->verifyAccount();

            $client = $this->client();

            return $client->execute($client->getCommand($operation, $arguments));
        } catch (CredentialsException) {
            throw $this->loginExpired();
        } catch (AwsException $e) {
            throw $this->explain($e) ?? $this->explainAny($e);
        }
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return Generator<int, ResultInterface<string, mixed>>
     */
    protected function pages(string $operation, array $arguments): Generator
    {
        do {
            $page = $this->call($operation, $arguments);

            yield $page;

            // A page can be empty and still have more after it.
            $arguments['NextToken'] = (string) ($page['NextToken'] ?? '');
        } while ($arguments['NextToken'] !== '');
    }

    protected function noEncryptionKey(): StoreFailed
    {
        return new StoreFailed("The encryption key [{$this->encryptionKey()}] doesn't exist in {$this->session->region}, or is turned off. Run keep access:template and deploy the result first.");
    }

    protected function locked(string $reason): Locked
    {
        return new Locked("{$this->session->describe()} isn't allowed to open [{$this->environment}]: {$reason}");
    }

    private function loginExpired(): LoginExpired
    {
        return new LoginExpired("{$this->session->describe()} has expired or isn't signed in. {$this->session->howToSignIn()}");
    }

    private function explainAny(AwsException $e): KeepException
    {
        $code = (string) $e->getAwsErrorCode();

        // AWS's own message can quote the value that was sent, so take nothing from it but the name of a permission.
        $permission = preg_match('/not authorized to perform: ([a-z0-9-]+:[A-Za-z]+)/i', (string) $e->getAwsErrorMessage(), $found) === 1 ? $found[1] : null;

        return match (true) {
            in_array($code, self::EXPIRED, true) => $this->loginExpired(),
            str_starts_with($code, 'AccessDenied') => $this->locked($permission === null ? "AWS refused {$e->getCommand()->getName()}." : "AWS doesn't allow it {$permission}."),
            $e->isConnectionError() => new StoreFailed("Can't reach AWS in {$this->session->region}. Check the network."),
            default => new StoreFailed("AWS refused {$e->getCommand()->getName()} for [{$this->environment}]: ".($code ?: 'unknown error').'.'),
        };
    }
}
