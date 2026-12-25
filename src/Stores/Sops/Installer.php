<?php

declare(strict_types=1);

namespace STS\Keep\Stores\Sops;

use STS\Keep\Exceptions\StoreFailed;
use STS\Keep\File;

/** Downloads one known version of SOPS and refuses anything else. */
final readonly class Installer
{
    public const VERSION = '3.13.3';

    /** The oldest version that can read a list of public keys, which Keep writes. */
    public const OLDEST = '3.11.0';

    private const SOURCE = 'https://github.com/getsops/sops/releases/download';

    /** From the checksums file of that release. */
    private const CHECKSUMS = [
        'darwin.amd64' => '42162d5cef10b74fcf80a045a70e658d7ce6e63d6ea1be6f347e44015714468d',
        'darwin.arm64' => 'b97c0d434aab577dc40310e8d22ff9e45eef4c80638ab978daae9b4681c59286',
        'linux.amd64' => 'e5bec3346a873ae91d871550f3e698c1aad962aff462a080e40f25fde17fef6b',
        'linux.arm64' => '53b0abacd38ef1b12a66d6c100956691b9cefce018d91f81e73ddf7438b94d77',
    ];

    /** @param array<string, string> $checksums SHA-256 by platform */
    public function __construct(
        private string $source = self::SOURCE,
        private array $checksums = self::CHECKSUMS,
    ) {}

    public static function path(): string
    {
        $data = getenv('XDG_DATA_HOME') ?: getenv('HOME').'/.local/share';

        return "{$data}/keep/sops-".self::VERSION;
    }

    public static function platform(): string
    {
        $processor = strtolower(php_uname('m'));

        return strtolower(PHP_OS_FAMILY).'.'.(['x86_64' => 'amd64', 'aarch64' => 'arm64'][$processor] ?? $processor);
    }

    /** @return string where it was installed */
    public function install(): string
    {
        $platform = self::platform();
        $checksum = $this->checksums[$platform] ?? throw $this->byHand("Keep has no SOPS download for {$platform}.");
        $url = $this->source.'/v'.self::VERSION.'/sops-v'.self::VERSION.".{$platform}";
        $program = @file_get_contents($url);

        if ($program === false) {
            throw $this->byHand("Couldn't download {$url}.");
        }

        if (! hash_equals($checksum, hash('sha256', $program))) {
            throw $this->byHand("The checksum of {$url} is wrong, so nothing was installed.");
        }

        File::write(self::path(), $program, 0755);

        return self::path();
    }

    private function byHand(string $reason): StoreFailed
    {
        return new StoreFailed("{$reason} Install SOPS yourself: https://github.com/getsops/sops/releases");
    }
}
