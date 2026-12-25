<?php

declare(strict_types=1);

namespace STS\Keep\Stores\Aws;

use STS\Keep\EnvironmentDefinition;
use STS\Keep\Exceptions\InvalidProject;
use STS\Keep\Project;

/**
 * A CloudFormation template with an encryption key, a read policy and a manage policy for each environment.
 *
 * A template can only make keys in the region and account it's deployed to, so a project may need several.
 */
final readonly class AccessTemplate
{
    /** @param non-empty-list<string> $environments */
    private function __construct(
        private Project $project,
        public string $region,
        public ?string $account,
        public array $environments,
        private bool $withNamesPolicy,
    ) {}

    /** @return list<self> */
    public static function forProject(Project $project): array
    {
        $groups = [];

        foreach ($project->environments() as $environment) {
            $groups[$environment->account."\n".self::region($environment)][] = $environment;
        }

        $templates = [];
        $accounts = [];

        foreach ($groups as $environments) {
            $account = $environments[0]->account;

            $templates[] = new self(
                $project,
                self::region($environments[0]),
                $account,
                array_map(fn (EnvironmentDefinition $environment) => $environment->name, $environments),
                // Policies belong to the whole account, so a second one with the same name would fail.
                withNamesPolicy: ! in_array($account, $accounts, true),
            );
            $accounts[] = $account;
        }

        return $templates;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $resources = [];

        foreach ($this->environments as $environment) {
            $id = $this->resourceId($environment);

            $resources["{$id}Key"] = $this->encryptionKey($environment);
            $resources["{$id}KeyAlias"] = [
                'Type' => 'AWS::KMS::Alias',
                'Properties' => [
                    'AliasName' => "alias/keep/{$this->project->app}/{$environment}",
                    'TargetKeyId' => ['Ref' => "{$id}Key"],
                ],
            ];
            $resources["{$id}ReadPolicy"] = $this->policy(
                "{$environment}-read",
                "Read the {$environment} secrets of {$this->project->app}. For servers.",
                $this->statements($environment, manage: false),
            );
            $resources["{$id}ManagePolicy"] = $this->policy(
                "{$environment}-manage",
                "Read and change the {$environment} secrets of {$this->project->app}. For people.",
                $this->statements($environment, manage: true),
            );
        }

        if ($this->withNamesPolicy) {
            $resources['NamesPolicy'] = $this->policy(
                'names',
                'See the names of all secrets in this account, but no values. AWS cannot limit this to one app.',
                [$this->allow($this->usesParameterStore()
                    ? ['ssm:DescribeParameters']
                    : ['secretsmanager:ListSecrets', 'secretsmanager:DescribeSecret'], ['*'])],
            );
        }

        return [
            'AWSTemplateFormatVersion' => '2010-09-09',
            'Description' => "Encryption keys and access policies for the secrets of {$this->project->app}, made by Keep.",
            'Resources' => $resources,
        ];
    }

    /** @return array<string, mixed> */
    private function encryptionKey(string $environment): array
    {
        return [
            'Type' => 'AWS::KMS::Key',
            // Without its key, every value in the environment is lost. Keep it even if the stack goes away.
            'DeletionPolicy' => 'Retain',
            'UpdateReplacePolicy' => 'Retain',
            'Properties' => [
                'Description' => "Keep: {$this->project->app} {$environment}",
                'KeyPolicy' => [
                    'Version' => '2012-10-17',
                    'Statement' => [[
                        // This lets the account's policies decide who can use the key. It grants nothing by itself.
                        'Sid' => 'AllowAccountPolicies',
                        'Effect' => 'Allow',
                        'Principal' => ['AWS' => ['Fn::Sub' => 'arn:${AWS::Partition}:iam::${AWS::AccountId}:root']],
                        'Action' => 'kms:*',
                        'Resource' => '*',
                    ]],
                ],
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $statements
     * @return array<string, mixed>
     */
    private function policy(string $name, string $description, array $statements): array
    {
        return [
            'Type' => 'AWS::IAM::ManagedPolicy',
            'Properties' => [
                'ManagedPolicyName' => "keep-{$this->project->app}-{$name}",
                'Description' => $description,
                'PolicyDocument' => ['Version' => '2012-10-17', 'Statement' => $statements],
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function statements(string $environment, bool $manage): array
    {
        $path = "{$this->project->app}/{$environment}";
        $key = [['Fn::GetAtt' => [$this->resourceId($environment).'Key', 'Arn']]];

        if ($this->usesParameterStore()) {
            $parameter = 'arn:${AWS::Partition}:ssm:${AWS::Region}:${AWS::AccountId}:parameter/'.$path;

            return [
                // GetParameter and GetParameters would also give out earlier values.
                $this->allow([
                    'ssm:GetParametersByPath',
                    ...($manage ? ['ssm:GetParameterHistory', 'ssm:PutParameter', 'ssm:DeleteParameter'] : []),
                ], [['Fn::Sub' => $parameter], ['Fn::Sub' => "{$parameter}/*"]]),
                $this->allow(['kms:Decrypt', ...($manage ? ['kms:Encrypt', 'kms:GenerateDataKey'] : [])], $key),
            ];
        }

        return [
            $this->allow([
                'secretsmanager:GetSecretValue', 'secretsmanager:DescribeSecret',
                ...($manage ? [
                    'secretsmanager:ListSecretVersionIds', 'secretsmanager:CreateSecret', 'secretsmanager:UpdateSecret',
                    'secretsmanager:DeleteSecret', 'secretsmanager:RestoreSecret',
                ] : []),
            ], [['Fn::Sub' => 'arn:${AWS::Partition}:secretsmanager:${AWS::Region}:${AWS::AccountId}:secret:'.$path.'/*']]),
            // AWS can't limit these two to one app. They show names, and values only where the line above allows it.
            $this->allow(['secretsmanager:ListSecrets', 'secretsmanager:BatchGetSecretValue'], ['*']),
            $this->allow(['kms:Decrypt', ...($manage ? ['kms:GenerateDataKey'] : [])], $key),
        ];
    }

    /**
     * @param  list<string>  $actions
     * @param  list<string|array<string, mixed>>  $resources
     * @return array<string, mixed>
     */
    private function allow(array $actions, array $resources): array
    {
        return ['Effect' => 'Allow', 'Action' => $actions, 'Resource' => $resources];
    }

    private function usesParameterStore(): bool
    {
        return $this->project->store === 'aws-ssm';
    }

    /** CloudFormation allows only letters and numbers. A capital X stands for a hyphen, so two names never clash. */
    private function resourceId(string $environment): string
    {
        return ucfirst(str_replace('-', 'X', $environment));
    }

    private static function region(EnvironmentDefinition $environment): string
    {
        return $environment->region ?? throw new InvalidProject('Add a region to '.Project::FILE.'.');
    }
}
