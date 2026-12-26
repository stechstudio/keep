<?php

use Aws\Sdk;
use STS\Keep\Project;
use STS\Keep\Stores\Aws\AccessTemplate;
use STS\Keep\Tests\Support\Moto;

beforeEach(function () {
    $this->templates = fn (array $overrides = []) => AccessTemplate::forProject(Project::find(projectDirectory($overrides)));
    $this->actions = fn (array $policy) => array_merge(...array_map(fn ($statement) => (array) $statement['Action'], $policy['Properties']['PolicyDocument']['Statement']));
    $this->resources = fn (array $template) => json_decode(json_encode($template), true)['Resources'];
});

it('makes one template per region, with the names policy in the first only', function () {
    $templates = ($this->templates)();

    expect(array_map(fn ($template) => [$template->region, $template->environments], $templates))->toBe([
        ['us-east-1', ['local', 'staging', 'production', 'production-us']],
        ['ca-central-1', ['production-ca']],
    ])
        ->and(json_encode($templates[0]->toArray()))->toContain('keep-acme-names')
        ->and(json_encode($templates[1]->toArray()))->not->toContain('keep-acme-names');
});

it('separates AWS accounts, each with its own names policy', function () {
    $templates = ($this->templates)(['environments' => [
        'local' => (object) [],
        'production' => ['account' => '999999999999'],
    ]]);

    expect(array_map(fn ($template) => [$template->account, $template->environments], $templates))->toBe([
        ['123456789012', ['local']], ['999999999999', ['production']],
    ])->and(json_encode($templates[1]->toArray()))->toContain('keep-acme-names');
});

it('gives each environment its own key, kept if the stack is deleted', function () {
    $resources = ($this->resources)(($this->templates)()[0]->toArray());

    expect($resources['ProductionKey']['Type'])->toBe('AWS::KMS::Key')
        ->and($resources['ProductionKey']['DeletionPolicy'])->toBe('Retain')
        ->and($resources['ProductionKey']['UpdateReplacePolicy'])->toBe('Retain')
        // Each of the first two rotations adds another dollar a month.
        ->and($resources['ProductionKey']['Properties'])->not->toHaveKey('EnableKeyRotation')
        ->and($resources['ProductionKeyAlias']['Properties'])->toBe(['AliasName' => 'alias/keep/acme/production', 'TargetKeyId' => ['Ref' => 'ProductionKey']])
        ->and($resources['ProductionXusKeyAlias']['Properties']['AliasName'])->toBe('alias/keep/acme/production-us');
});

it('never lets the read policy change anything', function (string $store) {
    $resources = ($this->resources)(($this->templates)(['store' => $store])[0]->toArray());
    $read = ($this->actions)($resources['ProductionReadPolicy']);
    $manage = ($this->actions)($resources['ProductionManagePolicy']);

    expect(preg_grep('/Put|Create|Update|Delete|Restore|Encrypt|Generate|\*/', $read))->toBe([])
        ->and($read)->toContain('kms:Decrypt')
        ->and(array_diff($read, $manage))->toBe([])
        ->and(preg_grep('/\*/', $manage))->toBe([]);
})->with(['aws-ssm', 'aws-secrets-manager']);

it('gives a server no way to read earlier values from Parameter Store', function () {
    $resources = ($this->resources)(($this->templates)()[0]->toArray());

    expect(($this->actions)($resources['ProductionReadPolicy']))->toBe(['ssm:GetParametersByPath', 'kms:Decrypt']);
});

it('covers exactly one environment', function () {
    $ssm = json_encode(($this->resources)(($this->templates)()[0]->toArray())['ProductionReadPolicy'], JSON_UNESCAPED_SLASHES);
    $secrets = json_encode(($this->resources)(($this->templates)(['store' => 'aws-secrets-manager'])[0]->toArray())['ProductionReadPolicy'], JSON_UNESCAPED_SLASHES);

    expect($ssm)->toContain('parameter/acme/production"')->toContain('parameter/acme/production/*"')->not->toContain('production*')->not->toContain('production-us')
        ->and($secrets)->toContain('secret:acme/production/*"')->not->toContain('production-us');
});

it('is accepted by CloudFormation', function (string $store) {
    $app = Moto::app();
    $sdk = new Sdk(['version' => 'latest', 'region' => 'us-east-1', 'endpoint' => Moto::endpoint(), 'credentials' => ['key' => 'fake', 'secret' => 'fake']]);
    $sdk->createCloudFormation()->createStack([
        'StackName' => "keep-{$app}",
        'TemplateBody' => json_encode(($this->templates)(['app' => $app, 'store' => $store])[0]->toArray()),
        'Capabilities' => ['CAPABILITY_NAMED_IAM'],
    ]);

    $aliases = iterator_to_array($sdk->createKms()->getPaginator('ListAliases')->search('Aliases[].AliasName'), false);
    $policies = iterator_to_array($sdk->createIam()->getPaginator('ListPolicies', ['Scope' => 'Local'])->search('Policies[].PolicyName'), false);

    expect($aliases)->toContain("alias/keep/{$app}/production-us")
        ->and($policies)->toContain("keep-{$app}-production-read", "keep-{$app}-production-us-manage", "keep-{$app}-names");
})->with(['aws-ssm', 'aws-secrets-manager'])->skip(Moto::endpoint() === null, 'Needs KEEP_AWS_ENDPOINT.');
