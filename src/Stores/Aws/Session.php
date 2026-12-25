<?php

declare(strict_types=1);

namespace STS\Keep\Stores\Aws;

use Aws\Credentials\CredentialProvider;
use Aws\Sdk;
use Aws\SecretsManager\SecretsManagerClient;
use Aws\Ssm\SsmClient;
use Aws\Sts\StsClient;
use STS\Keep\Exceptions\Locked;
use STS\Keep\Exceptions\StoreFailed;

/** One AWS login in one region. */
final class Session
{
    private ?Sdk $sdk = null;

    private ?StsClient $sts = null;

    /** The access key last found to belong to the right account. */
    private ?string $verified = null;

    /**
     * @param  string|null  $profile  null means the normal AWS lookup, which finds a server's instance role
     * @param  string|null  $account  the AWS account the login must belong to
     * @param  array<string, mixed>  $options  extra settings for the AWS SDK
     */
    public function __construct(
        public readonly string $region,
        public readonly ?string $profile,
        private readonly ?string $account,
        private readonly array $options = [],
    ) {}

    public function ssm(): SsmClient
    {
        return $this->sdk()->createSsm();
    }

    public function secretsManager(): SecretsManagerClient
    {
        return $this->sdk()->createSecretsManager();
    }

    /** Stops before reading the wrong account, where every key would look missing. */
    public function verifyAccount(): void
    {
        if ($this->account === null) {
            return;
        }

        // While keep ui is open, someone can sign in again with another account.
        $accessKey = $this->sts()->getCredentials()->wait()->getAccessKeyId();

        if ($accessKey === $this->verified) {
            return;
        }

        $actual = $this->accountId();

        if ($actual !== $this->account) {
            throw new Locked("{$this->describe()} belongs to AWS account {$actual}, but keep.json says {$this->account}. Set the right login in your personal Keep file.");
        }

        $this->verified = $accessKey;
    }

    public function accountId(): string
    {
        return (string) $this->sts()->getCallerIdentity()['Account'];
    }

    public function describe(): string
    {
        return $this->profile === null ? 'This AWS login' : "The AWS login [{$this->profile}]";
    }

    public function howToSignIn(): string
    {
        if ($this->profile === null) {
            return 'Run: aws login. On a server, check that it has an instance role.';
        }

        $file = CredentialProvider::getConfigFileName();
        // This only picks the wording of a hint, so an unusable file isn't worth a warning.
        $profiles = @parse_ini_file($file, true, INI_SCANNER_RAW) ?: [];
        $settings = $profiles["profile {$this->profile}"] ?? $profiles[$this->profile] ?? [];
        $command = isset($settings['sso_session']) || isset($settings['sso_start_url']) ? 'aws sso login' : 'aws login';

        return "Run: {$command} --profile {$this->profile}";
    }

    private function sts(): StsClient
    {
        return $this->sts ??= $this->sdk()->createSts();
    }

    private function sdk(): Sdk
    {
        if (! class_exists(Sdk::class)) {
            throw new StoreFailed('This store needs the AWS SDK. Run: composer require aws/aws-sdk-php');
        }

        return $this->sdk ??= new Sdk($this->options + [
            'version' => 'latest',
            'region' => $this->region,
            'retries' => ['mode' => 'standard', 'max_attempts' => 5],
            'http' => ['connect_timeout' => 5, 'timeout' => 20],
            // One lookup for every service. Otherwise each could find another login than the one that was checked.
            'credentials' => $this->profile === null
                ? CredentialProvider::defaultProvider(['region' => $this->region])
                : $this->credentials($this->profile),
        ]);
    }

    /**
     * The SDK's own profile option reads only the credentials file, so it misses single sign-on and other
     * settings in the config file. This is the SDK's default order for a profile, without the keys in the
     * environment and without a server's instance role.
     */
    private function credentials(string $profile): callable
    {
        $config = CredentialProvider::getConfigFileName();
        $section = $profile === 'default' ? 'default' : "profile {$profile}";
        $options = ['region' => $this->region];

        return CredentialProvider::memoize(CredentialProvider::chain(
            CredentialProvider::sso($profile, $config, $options),
            CredentialProvider::login($profile, $options),
            CredentialProvider::process($profile),
            CredentialProvider::ini($profile, null, $options),
            CredentialProvider::process($section, $config),
            CredentialProvider::ini($section, $config, $options),
        ));
    }
}
