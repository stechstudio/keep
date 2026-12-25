<?php

declare(strict_types=1);

namespace STS\Keep\Tests\Support;

use STS\Keep\Stores\Aws\Session;

/** A local stand-in for AWS. Tests that need it are skipped unless KEEP_AWS_ENDPOINT points to one. */
final class Moto
{
    public static function endpoint(): ?string
    {
        return getenv('KEEP_AWS_ENDPOINT') ?: null;
    }

    public static function session(string $region = 'us-east-1'): Session
    {
        return new Session($region, null, '123456789012', [
            'endpoint' => self::endpoint(),
            'credentials' => ['key' => 'fake', 'secret' => 'fake'],
        ]);
    }

    public static function app(): string
    {
        return 'acme-'.bin2hex(random_bytes(4));
    }
}
