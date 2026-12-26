<?php

use Aws\Command;
use Aws\Exception\AwsException;
use Aws\Exception\CredentialsException;
use STS\Keep\Exceptions\KeepException;
use STS\Keep\Exceptions\KeyNotFound;
use STS\Keep\Exceptions\Locked;
use STS\Keep\Exceptions\LoginExpired;
use STS\Keep\Exceptions\StoreFailed;
use STS\Keep\Exceptions\UnwritableValue;
use STS\Keep\Stores\ParameterStore;
use STS\Keep\Tests\Support\FakeAws;
use STS\Keep\Tests\Support\Moto;
use STS\Keep\Tests\Support\StoreContract;

if (Moto::endpoint() !== null) {
    StoreContract::verify('Parameter Store', fn () => new ParameterStore(Moto::session(), Moto::app(), 'local'));
}

function parameterStore(FakeAws $aws, ?string $account = null, ?string $profile = null): ParameterStore
{
    return new ParameterStore($aws->session($account, $profile), 'acme', 'production');
}

it('reads every page of one environment and never goes deeper', function () {
    $aws = new FakeAws([
        ['Parameters' => [['Name' => '/acme/production/A', 'Value' => '1']], 'NextToken' => 'more'],
        ['Parameters' => [], 'NextToken' => 'more still'],
        ['Parameters' => [['Name' => '/acme/production/B', 'Value' => '__keep_blank__']]],
    ]);

    expect(parameterStore($aws)->read())->toBe(['A' => '1', 'B' => ''])
        ->and($aws->calls[0])->toBe(['GetParametersByPath', ['Path' => '/acme/production', 'Recursive' => false, 'WithDecryption' => true, 'MaxResults' => 10]])
        ->and($aws->calls[2][1]['NextToken'])->toBe('more still');
});

it('lists names without reading values', function () {
    $aws = new FakeAws([['Parameters' => [['Name' => '/acme/production/A']]]]);

    expect(parameterStore($aws)->names())->toBe(['A'])
        ->and($aws->calls[0])->toBe(['DescribeParameters', ['ParameterFilters' => [['Key' => 'Path', 'Option' => 'OneLevel', 'Values' => ['/acme/production']]], 'MaxResults' => 50]]);
});

it('lists names with read access alone, still without decrypting', function () {
    $aws = new FakeAws(['AccessDeniedException', ['Parameters' => [['Name' => '/acme/production/A', 'Value' => 'encrypted']]]]);

    expect(parameterStore($aws)->names())->toBe(['A'])
        ->and($aws->calls[1][0])->toBe('GetParametersByPath')
        ->and($aws->calls[1][1]['WithDecryption'])->toBeFalse();
});

it('always writes with the environment\'s own encryption key', function () {
    $aws = new FakeAws([['Version' => 1, 'Tier' => 'Standard'], ['Version' => 2, 'Tier' => 'Standard']]);

    expect(parameterStore($aws)->set('A', 'x'))->toBeNull();
    parameterStore($aws)->set('A', '');

    expect($aws->calls[0])->toBe(['PutParameter', [
        'Name' => '/acme/production/A',
        'Value' => 'x',
        'Type' => 'SecureString',
        'KeyId' => 'alias/keep/acme/production',
        'Tier' => 'Intelligent-Tiering',
        'Overwrite' => true,
    ]])->and($aws->calls[1][1]['Value'])->toBe('__keep_blank__');
});

it('says when a value costs money', function () {
    expect(parameterStore(new FakeAws([['Version' => 1, 'Tier' => 'Advanced']]))->set('A', str_repeat('x', 5000)))->toContain('4 KB');
});

it('refuses values it could not give back', function (string $value) {
    $aws = new FakeAws([]);

    expect(fn () => parameterStore($aws)->set('A', $value))->toThrow(UnwritableValue::class, '[A]')
        ->and($aws->calls)->toBe([]);
})->with(['the blank marker' => ['__keep_blank__'], 'over 8 KB' => [str_repeat('é', 4097)]]);

it('explains a refused request', function (string $code, string $exception, string $says) {
    expect(fn () => parameterStore(new FakeAws([$code]), profile: 'acme-production')->read())->toThrow($exception, $says);
})->with([
    ['AccessDeniedException', Locked::class, 'acme-production'],
    ['ExpiredTokenException', LoginExpired::class, 'acme-production'],
    ['UnrecognizedClientException', LoginExpired::class, 'acme-production'],
    ['InternalServerError', StoreFailed::class, 'InternalServerError'],
]);

it('points to the template when the encryption key does not exist', function () {
    parameterStore(new FakeAws(['InvalidKeyId']))->set('A', 'x');
})->throws(StoreFailed::class, 'access:template');

it('never repeats what AWS says about a value', function (string $code, string $exception, string $says) {
    try {
        parameterStore(new FakeAws([$code]))->set('A', 'hunter2');
    } catch (KeepException $e) {
        expect($e)->toBeInstanceOf($exception)
            ->and($e->getMessage())->toContain($says)->not->toContain('hunter2');

        return;
    }

    $this->fail('Nothing was thrown.');
})->with([
    ['ValidationException', StoreFailed::class, 'ValidationException'],
    ['AccessDeniedException', Locked::class, 'kms:Decrypt'],
]);

it('says when nobody is signed in or AWS cannot be reached', function () {
    $offline = new AwsException('cURL error 6', new Command('GetParametersByPath'), ['connection_error' => true]);

    expect(fn () => parameterStore(new FakeAws([new CredentialsException('token expired')]), profile: 'acme-production')->read())
        ->toThrow(LoginExpired::class, 'aws login --profile acme-production')
        ->and(fn () => parameterStore(new FakeAws([$offline]))->read())
        ->toThrow(StoreFailed::class, 'reach');
});

it('refuses a login from another AWS account before asking for anything', function () {
    $aws = new FakeAws([['Account' => '999999999999']]);

    expect(fn () => parameterStore($aws, account: '123456789012')->read())->toThrow(Locked::class, '999999999999')
        ->and($aws->operations())->toBe(['GetCallerIdentity']);
});

it('checks the account once', function () {
    $aws = new FakeAws([['Account' => '123456789012'], ['Parameters' => []], ['Parameters' => []]]);
    $store = parameterStore($aws, account: '123456789012');
    $store->read();
    $store->read();

    expect($aws->operations())->toBe(['GetCallerIdentity', 'GetParametersByPath', 'GetParametersByPath']);
});

it('shows who changed a value, newest first', function () {
    $aws = new FakeAws([
        ['Parameters' => [['Version' => 1, 'Value' => 'one', 'LastModifiedUser' => 'arn:aws:sts::1:assumed-role/Admin/sam']], 'NextToken' => 'more'],
        ['Parameters' => [['Version' => 2, 'Value' => 'two', 'LastModifiedUser' => 'arn:aws:iam::1:user/kim']]],
    ]);

    expect(array_map(fn ($version) => [$version->id, $version->value, $version->changedBy], parameterStore($aws)->history('A')))
        ->toBe([['2', 'two', 'kim'], ['1', 'one', 'sam']]);
});

it('says when a key does not exist', function () {
    parameterStore(new FakeAws(['ParameterNotFound']))->delete('A');
})->throws(KeyNotFound::class, '[A]');
