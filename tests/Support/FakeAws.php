<?php

declare(strict_types=1);

namespace STS\Keep\Tests\Support;

use Aws\CommandInterface;
use Aws\Credentials\Credentials;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use GuzzleHttp\Promise\Create;
use STS\Keep\Stores\Aws\Session;
use Throwable;

/** Answers AWS calls from a list and remembers what was asked. */
final class FakeAws
{
    /** @var list<array{0: string, 1: array<string, mixed>}> */
    public array $calls = [];

    /** Changes when someone signs in again, perhaps as somebody else. */
    public string $accessKey = 'fake';

    /** @param list<array<string, mixed>|Throwable|string> $answers a result, an exception, or an AWS error code */
    public function __construct(private array $answers) {}

    public function session(?string $account = null, ?string $profile = null): Session
    {
        return new Session('us-east-1', $profile, $account, [
            'credentials' => fn () => Create::promiseFor(new Credentials($this->accessKey, 'fake')),
            'retries' => 0,
            'handler' => new MockHandler(array_map(fn ($answer) => function (CommandInterface $command) use ($answer) {
                $arguments = $command->toArray();
                unset($arguments['@http'], $arguments['@context']);
                $this->calls[] = [$command->getName(), $arguments];

                return match (true) {
                    is_string($answer) => new AwsException("Value 'hunter2' was refused", $command, [
                        'code' => $answer,
                        'message' => "Not authorized to perform: kms:Decrypt on the value 'hunter2'",
                    ]),
                    is_array($answer) => new Result($answer),
                    default => $answer,
                };
            }, $this->answers)),
        ]);
    }

    /** @return list<string> */
    public function operations(): array
    {
        return array_column($this->calls, 0);
    }
}
