<?php

use STS\Keep\Exceptions\KeyNotFound;
use STS\Keep\Exceptions\Locked;
use STS\Keep\Exceptions\StoreFailed;
use STS\Keep\Exceptions\UnwritableValue;
use STS\Keep\Project;
use STS\Keep\Stores\AwsStoreFactory;
use STS\Keep\Stores\SecretsManager;
use STS\Keep\Tests\Support\FakeAws;
use STS\Keep\Tests\Support\Moto;
use STS\Keep\Tests\Support\StoreContract;

if (Moto::endpoint() !== null) {
    StoreContract::verify('Secrets Manager', fn () => new SecretsManager(Moto::session(), Moto::app(), 'local'));

    it('uses the environment\'s own encryption key, even on a secret made with another one', function () {
        $app = Moto::app();
        $client = Moto::session()->secretsManager();
        $client->createSecret(['Name' => "{$app}/local/A", 'SecretString' => 'x', 'KmsKeyId' => 'alias/other']);

        $store = new SecretsManager(Moto::session(), $app, 'local');
        $store->set('A', 'y');
        $store->set('B', 'y');

        expect($client->describeSecret(['SecretId' => "{$app}/local/A"])['KmsKeyId'])->toBe("alias/keep/{$app}/local")
            ->and($client->describeSecret(['SecretId' => "{$app}/local/B"])['KmsKeyId'])->toBe("alias/keep/{$app}/local");
    });
}

function secretsManager(FakeAws $aws): SecretsManager
{
    return new SecretsManager($aws->session(), 'acme', 'production');
}

/** @param list<string> $keys */
function listing(array $keys): array
{
    return ['SecretList' => array_map(fn ($key) => ['Name' => "acme/production/{$key}"], $keys)];
}

/** @param array<string, string> $values */
function batch(array $values, array $errors = []): array
{
    return [
        'SecretValues' => array_map(fn ($key, $value) => ['Name' => "acme/production/{$key}", 'SecretString' => $value], array_keys($values), $values),
        'Errors' => array_map(fn ($key, $code) => ['SecretId' => "acme/production/{$key}", 'ErrorCode' => $code, 'Message' => "about 'hunter2'"], array_keys($errors), $errors),
    ];
}

it('is chosen by keep.json', function () {
    $project = Project::find(projectDirectory(['store' => 'aws-secrets-manager']));

    expect((new AwsStoreFactory)->make($project, $project->environment('local')))->toBeInstanceOf(SecretsManager::class);
});

it('reads in batches of 20', function () {
    $keys = array_map(fn (int $n) => sprintf('KEY_%02d', $n), range(1, 21));
    $aws = new FakeAws([
        [...listing(array_slice($keys, 0, 15)), 'NextToken' => 'more'],
        listing(array_slice($keys, 15)),
        batch(array_fill_keys(array_slice($keys, 0, 20), 'x')),
        batch(['KEY_21' => '__keep_blank__']),
    ]);

    $values = secretsManager($aws)->read();

    expect($values)->toHaveCount(21)
        ->and($values['KEY_21'])->toBe('')
        ->and($aws->operations())->toBe(['ListSecrets', 'ListSecrets', 'BatchGetSecretValue', 'BatchGetSecretValue'])
        ->and($aws->calls[2][1]['SecretIdList'])->toHaveCount(20)
        ->and($aws->calls[2][1]['SecretIdList'][0])->toBe('acme/production/KEY_01');
});

it('asks only for its own environment', function () {
    $aws = new FakeAws([['SecretList' => [
        ['Name' => 'acme/production/A'], ['Name' => 'acme/production-us/B'], ['Name' => 'acme/production/deep/C'],
    ]]]);

    expect(secretsManager($aws)->names())->toBe(['A'])
        ->and($aws->calls[0][1]['Filters'])->toBe([['Key' => 'name', 'Values' => ['acme/production/']]]);
});

it('finds a new secret that the listing does not show yet', function () {
    $aws = new FakeAws([listing(['A']), batch(['A' => '1', 'NEW' => '2'], ['NONE' => 'ResourceNotFoundException'])]);

    expect(secretsManager($aws)->read(['A', 'NEW', 'NONE']))->toBe(['A' => '1', 'NEW' => '2'])
        ->and($aws->calls[1][1]['SecretIdList'])->toBe(['acme/production/A', 'acme/production/NEW', 'acme/production/NONE']);

    $aws = new FakeAws([listing(['A']), ['Name' => 'acme/production/NEW'], 'ResourceNotFoundException', ['DeletedDate' => 1]]);

    expect(secretsManager($aws)->names(['A', 'NEW', 'NONE', 'DELETED']))->toBe(['A', 'NEW'])
        ->and($aws->operations())->toBe(['ListSecrets', 'DescribeSecret', 'DescribeSecret', 'DescribeSecret']);
});

it('treats a secret waiting to be deleted as gone', function () {
    $aws = new FakeAws([listing([]), batch([], ['A' => 'InvalidRequestException']), ['DeletedDate' => 1]]);

    expect(secretsManager($aws)->read(['A']))->toBe([]);
});

it('fails the whole read when AWS reports a problem with one secret', function (string $code, string $exception) {
    $aws = new FakeAws([listing(['A', 'B']), batch(['A' => '1'], ['B' => $code]), ['Name' => 'acme/production/B']]);

    try {
        secretsManager($aws)->read();
    } catch (Throwable $e) {
        expect($e)->toBeInstanceOf($exception)
            ->and($e->getMessage())->toContain('[B]')->not->toContain('hunter2');

        return;
    }

    $this->fail('Nothing was thrown.');
})->with([
    ['AccessDeniedException', Locked::class],
    ['DecryptionFailure', StoreFailed::class],
    ['InvalidRequestException', StoreFailed::class],
]);

it('fails when AWS leaves a secret out without saying why', function () {
    secretsManager(new FakeAws([listing(['A', 'B']), batch(['A' => '1'])]))->read();
})->throws(StoreFailed::class, 'B');

it('refuses to guess at a binary secret', function () {
    secretsManager(new FakeAws([listing(['A']), ['SecretValues' => [['Name' => 'acme/production/A', 'SecretBinary' => 'x']], 'Errors' => []]]))->read();
})->throws(StoreFailed::class, '[A]');

it('updates a secret, or creates it', function () {
    $aws = new FakeAws([[]]);
    secretsManager($aws)->set('A', 'x');

    expect($aws->calls)->toHaveCount(1)
        ->and($aws->calls[0][0])->toBe('UpdateSecret')
        ->and(array_intersect_key($aws->calls[0][1], array_flip(['SecretId', 'SecretString', 'KmsKeyId'])))
        ->toEqual(['SecretId' => 'acme/production/A', 'SecretString' => 'x', 'KmsKeyId' => 'alias/keep/acme/production']);

    $aws = new FakeAws(['ResourceNotFoundException', []]);
    secretsManager($aws)->set('A', '');

    expect($aws->calls[1][0])->toBe('CreateSecret')
        ->and(array_intersect_key($aws->calls[1][1], array_flip(['Name', 'SecretString', 'KmsKeyId'])))
        ->toEqual(['Name' => 'acme/production/A', 'SecretString' => '__keep_blank__', 'KmsKeyId' => 'alias/keep/acme/production']);
});

it('brings back a secret waiting to be deleted before setting it', function () {
    $aws = new FakeAws(['InvalidRequestException', ['DeletedDate' => 1], [], []]);
    secretsManager($aws)->set('A', 'x');

    expect($aws->operations())->toBe(['UpdateSecret', 'DescribeSecret', 'RestoreSecret', 'UpdateSecret']);
});

it('deletes a secret again when it was brought back but not set', function () {
    $aws = new FakeAws(['InvalidRequestException', ['DeletedDate' => new DateTimeImmutable], [], 'EncryptionFailure', []]);

    expect(fn () => secretsManager($aws)->set('A', 'x'))->toThrow(StoreFailed::class, 'access:template')
        ->and($aws->operations())->toBe(['UpdateSecret', 'DescribeSecret', 'RestoreSecret', 'UpdateSecret', 'DeleteSecret'])
        ->and($aws->calls[4][1]['RecoveryWindowInDays'])->toBe(30);

    $aws = new FakeAws(['InvalidRequestException', ['DeletedDate' => new DateTimeImmutable], [], 'EncryptionFailure', 'InternalServiceError']);

    expect(fn () => secretsManager($aws)->set('A', 'x'))->toThrow(StoreFailed::class, 'keep delete A --env=production');
});

it('points to the template when the encryption key does not exist', function (string $code) {
    secretsManager(new FakeAws(['ResourceNotFoundException', $code]))->set('A', 'x');
})->with(['ResourceNotFoundException', 'EncryptionFailure', 'InvalidParameterException'])->throws(StoreFailed::class, 'access:template');

it('refuses a value that is too long', function () {
    secretsManager(new FakeAws([]))->set('A', str_repeat('x', 65537));
})->throws(UnwritableValue::class, '[A]');

it('deletes with 30 days to change your mind', function () {
    $aws = new FakeAws([[]]);
    secretsManager($aws)->delete('A');

    expect($aws->calls[0])->toBe(['DeleteSecret', ['SecretId' => 'acme/production/A', 'RecoveryWindowInDays' => 30]])
        ->and(fn () => secretsManager(new FakeAws(['ResourceNotFoundException']))->delete('A'))->toThrow(KeyNotFound::class, '[A]')
        ->and(fn () => secretsManager(new FakeAws(['InvalidRequestException', ['DeletedDate' => 1]]))->delete('A'))->toThrow(KeyNotFound::class, '[A]');
});
