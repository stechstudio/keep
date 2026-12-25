<?php

declare(strict_types=1);

namespace STS\Keep\Cloud;

use STS\Keep\Exceptions\LoginExpired;

/** The Laravel Cloud logins on this machine. Keep reads them and never saves them. */
final class Login
{
    /** @return non-empty-list<string> one for each organization */
    public static function tokens(): array
    {
        $token = trim((string) getenv('LARAVEL_CLOUD_TOKEN'));

        if ($token !== '') {
            return [$token];
        }

        // Laravel's own cloud program writes this file.
        $file = getenv('HOME').'/.config/cloud/config.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : ['api_tokens' => []];
        $tokens = is_array($data) ? $data['api_tokens'] ?? [] : null;

        if (! is_array($tokens) || array_filter($tokens, is_string(...)) !== $tokens) {
            throw new LoginExpired("Keep can't read the logins in {$file}. Sign in again with: cloud auth");
        }

        return array_values($tokens) ?: throw new LoginExpired('You are not signed in to Laravel Cloud. Run: cloud auth, or set LARAVEL_CLOUD_TOKEN.');
    }
}
