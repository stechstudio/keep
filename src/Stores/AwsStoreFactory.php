<?php

declare(strict_types=1);

namespace STS\Keep\Stores;

use Aws\Exception\AwsException;
use Aws\Exception\CredentialsException;
use Aws\Sdk;
use STS\Keep\EnvironmentDefinition;
use STS\Keep\Exceptions\InvalidProject;
use STS\Keep\Machine;
use STS\Keep\Project;
use STS\Keep\Stores\Aws\Session;

/** Opens an environment in AWS with the login this machine uses for it. */
final class AwsStoreFactory implements StoreFactory
{
    /** @var array<string, Session> */
    private array $sessions = [];

    public function make(Project $project, EnvironmentDefinition $environment, bool $defaultLogin = false): Store
    {
        $session = $this->session($project, $environment, $defaultLogin);

        return match ($project->store) {
            'aws-secrets-manager' => new SecretsManager($session, $project->app, $environment->name),
            default => new ParameterStore($session, $project->app, $environment->name),
        };
    }

    public function accountId(string $app, string $region): ?string
    {
        try {
            return (new Session($region, Machine::load($app)->defaultProfile(), null))->accountId();
        } catch (AwsException|CredentialsException) {
            return null;
        }
    }

    public function needs(string $store): ?string
    {
        return class_exists(Sdk::class) ? null : 'composer require aws/aws-sdk-php';
    }

    public function session(Project $project, EnvironmentDefinition $environment, bool $defaultLogin = false): Session
    {
        $region = $environment->region ?? throw new InvalidProject('Add a region to '.Project::FILE.', for example "region": "us-east-1".');
        $machine = Machine::load($project->app);
        $profile = $defaultLogin ? $machine->defaultProfile() : $machine->profileFor($environment);

        // Share a login between environments, so it's looked up and checked once.
        return $this->sessions["{$region} {$profile} {$environment->account}"] ??= new Session($region, $profile, $environment->account);
    }
}
