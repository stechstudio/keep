<?php

declare(strict_types=1);

namespace STS\Keep\Cloud;

use SensitiveParameter;
use STS\Keep\Exceptions\CloudFailed;
use STS\Keep\Exceptions\LoginExpired;

/** The few parts of the Laravel Cloud API that Keep needs. */
final readonly class Client
{
    /** The most variables Cloud accepts at once. */
    private const BATCH = 1_000;

    public function __construct(private string $url = 'https://cloud.laravel.com/api') {}

    /** Finds an environment with whichever login on this machine can see it. */
    public function find(Link $link): Target
    {
        $apps = $this->apps($link->app);

        if (count($apps) !== 1) {
            throw new CloudFailed($apps === []
                ? "Your Laravel Cloud login can't see an app {$link->app->describe()}.".($link->app->isId ? '' : ' If that is an ID, call it app_id in keep.json.')
                : "Several Laravel Cloud apps are {$link->app->describe()}. In keep.json, replace app with app_id and one of these: ".implode(', ', array_keys($apps)).'.');
        }

        [$app, $token] = array_values($apps)[0];
        $environments = $this->listing($token, "/applications/{$app->id}/environments");
        $matches = array_values(array_filter($environments, fn (Listed $environment) => $environment->matches($link->environment)));

        if (count($matches) === 1) {
            return new Target($matches[0]->id, $token, "{$app->describe()}, environment {$matches[0]->describe()}");
        }

        throw new CloudFailed($matches !== []
            ? "The Laravel Cloud app [{$app->name}] has several environments {$link->environment->describe()}. In keep.json, replace environment with environment_id and one of these: "
                .implode(', ', array_map(fn (Listed $environment) => $environment->id, $matches)).'.'
            : "The Laravel Cloud app [{$app->name}] has no environment {$link->environment->describe()}. It has: "
                .implode(', ', array_map(fn (Listed $environment) => $environment->describe(), $environments)).'.'
                .($link->environment->isId ? '' : ' If you gave an ID, call it environment_id in keep.json.'));
    }

    /** @return array<string, string> */
    public function variables(Target $target): array
    {
        $variables = $this->send('GET', "/environments/{$target->id}", $target->token)['data']['attributes']['environment_variables'] ?? null;

        if (! is_array($variables)) {
            throw $this->unexpected();
        }

        $values = [];

        foreach ($variables as $variable) {
            $key = is_array($variable) ? $variable['key'] ?? null : null;

            // A blank value may come back as null. No value at all means something else.
            if (! is_string($key) || isset($values[$key]) || ! array_key_exists('value', $variable) || ! is_string($variable['value'] ?? '')) {
                throw $this->unexpected();
            }

            $values[$key] = $variable['value'] ?? '';
        }

        return $values;
    }

    /**
     * Adds these, or replaces the ones already there.
     *
     * @param  array<string, string>  $values
     */
    public function set(Target $target, #[SensitiveParameter] array $values): void
    {
        foreach (array_chunk($values, self::BATCH, preserve_keys: true) as $batch) {
            $keys = array_map(strval(...), array_keys($batch));

            $this->send('POST', "/environments/{$target->id}/variables", $target->token, [
                'method' => 'set',
                'variables' => array_map(fn (string $key, string $value) => ['key' => $key, 'value' => $value], $keys, $batch),
            ], $keys);
        }
    }

    /** @param list<string> $keys */
    public function delete(Target $target, array $keys): void
    {
        foreach (array_chunk($keys, self::BATCH) as $batch) {
            $this->send('POST', "/environments/{$target->id}/variables/delete", $target->token, ['keys' => $batch], $batch);
        }
    }

    /** @return array<string, array{Listed, string}> each app this could mean and a login for it, by the app's ID */
    private function apps(Reference $wanted): array
    {
        $apps = [];
        $refused = null;

        foreach (Login::tokens() as $token) {
            try {
                foreach ($this->listing($token, '/applications') as $app) {
                    if ($app->matches($wanted)) {
                        $apps[$app->id] ??= [$app, $token];
                    }
                }
            } catch (LoginExpired $e) {
                $refused = $e;
            }
        }

        // The login that was refused may see an app with the same name. Only an ID can't be mistaken.
        return match (true) {
            $refused === null || ($wanted->isId && $apps !== []) => $apps,
            $apps === [] => throw $refused,
            default => throw new LoginExpired("Laravel Cloud refused one of your logins, so Keep can't tell whether it also has an app {$wanted->describe()}. Sign in again with: cloud auth. Or use app_id instead of app in keep.json."),
        };
    }

    /** @return list<Listed> from every page */
    private function listing(#[SensitiveParameter] string $token, string $path): array
    {
        $found = [];

        while ($path !== null) {
            $page = $this->send('GET', $path, $token);

            if (! is_array($page['data'] ?? null)) {
                throw $this->unexpected();
            }

            foreach ($page['data'] as $data) {
                $found[] = Listed::from($data) ?? throw $this->unexpected();
            }

            $next = $page['links']['next'] ?? null;

            // The login goes along with every request, so never follow a link to another server.
            $path = match (true) {
                $next === null => null,
                is_string($next) && str_starts_with($next, "{$this->url}/") => substr($next, strlen($this->url)),
                default => throw $this->unexpected(),
            };
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @param  list<string>  $keys  the ones being changed, in the order they're sent
     * @return array<mixed>
     */
    private function send(string $method, string $path, #[SensitiveParameter] string $token, #[SensitiveParameter] ?array $body = null, array $keys = []): array
    {
        $stream = @fopen($this->url.$path, 'r', context: stream_context_create(['http' => [
            'method' => $method,
            'header' => ["Authorization: Bearer {$token}", 'Accept: application/json', 'Content-Type: application/json', 'User-Agent: keep'],
            'content' => $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 30,
        ]]));

        $answer = $stream === false ? false : stream_get_contents($stream);

        if ($stream === false || $answer === false) {
            throw new CloudFailed("Couldn't reach Laravel Cloud. Check your connection, then run this again.");
        }

        /** @var list<string> $headers */
        $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        fclose($stream);

        $status = (int) (explode(' ', $headers[0] ?? '')[1] ?? 0);
        $data = json_decode($answer, true);

        return match (true) {
            $status >= 200 && $status < 300 => is_array($data) ? $data : ($answer === '' ? [] : throw $this->unexpected()),
            $status === 401 => throw new LoginExpired('Laravel Cloud refused your login. Sign in again with: cloud auth'),
            $status === 422 => throw $this->refused($data, $keys),
            $status === 429 => throw new CloudFailed('Laravel Cloud says you sent too many requests. Try again in '.($this->header($headers, 'Retry-After') ?? '60').' seconds.'),
            default => throw new CloudFailed("Laravel Cloud answered with an error ({$status})."
                .($status === 403 ? " Your login isn't allowed to do this." : '')),
        };
    }

    /**
     * Cloud's own message could repeat a value, so only name the keys it's about.
     *
     * @param  list<string>  $keys
     */
    private function refused(mixed $data, array $keys): CloudFailed
    {
        $errors = is_array($data) && is_array($data['errors'] ?? null) ? array_keys($data['errors']) : [];
        $names = [];

        foreach ($errors as $error) {
            if (preg_match('/^(?:variables|keys)\.(\d+)/', (string) $error, $found) === 1 && isset($keys[(int) $found[1]])) {
                $names[] = $keys[(int) $found[1]];
            }
        }

        return new CloudFailed("Laravel Cloud didn't accept ".($names === [] ? 'the change' : 'the value or name of: '.implode(', ', array_unique($names))).'.');
    }

    /** @param list<string> $headers */
    private function header(array $headers, string $name): ?string
    {
        foreach ($headers as $header) {
            if (stripos($header, "{$name}: ") === 0) {
                return trim(substr($header, strlen($name) + 2));
            }
        }

        return null;
    }

    private function unexpected(): CloudFailed
    {
        return new CloudFailed("Laravel Cloud answered with something Keep didn't expect. Check for a newer version of Keep.");
    }
}
