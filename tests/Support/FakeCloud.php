<?php

declare(strict_types=1);

namespace STS\Keep\Tests\Support;

use STS\Keep\Cloud\Client;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/** A stand-in for the Laravel Cloud API on this machine. The tests never talk to Laravel Cloud itself. */
final class FakeCloud
{
    private static ?Process $server = null;

    private static string $state;

    private static string $url;

    /** @param array<string, string> $variables what the production environment already has */
    public function __construct(array $variables = [])
    {
        self::$server ??= self::start();

        $this->write([
            'organizations' => [
                'good-token' => [
                    self::app('app-1', 'Other', 'other'),
                    self::app('app-2', 'Acme Shop', 'acme'),
                ],
                'other-token' => [self::app('app-3', 'Elsewhere', 'elsewhere')],
            ],
            'variables' => ['app-2-production' => $variables],
            'answers' => [],
            'trims' => false,
            'keeps' => false,
            'spoils' => [],
            'requests' => [],
        ]);

        setVariable('LARAVEL_CLOUD_TOKEN', 'good-token');
    }

    /** One that nothing can reach, so a test can't call the real one by mistake. */
    public static function unreachable(): Client
    {
        return new Client('http://127.0.0.1:1/api');
    }

    public function client(): Client
    {
        return new Client(self::$url.'/api');
    }

    /** @param array<string, mixed> $changes */
    public function change(array $changes): void
    {
        $this->write(array_replace($this->read(), $changes));
    }

    /** @param array<string, mixed>|string $body */
    public function answer(string $request, int $status, array|string $body = [], string ...$headers): void
    {
        $this->change(['answers' => [$request => ['status' => $status, 'body' => $body, 'headers' => $headers]]]);
    }

    /** @return array<string, string> */
    public function variables(): array
    {
        return $this->read()['variables']['app-2-production'];
    }

    /** @return list<array{method: string, path: string, body: mixed, token: string}> */
    public function changesSent(): array
    {
        return array_values(array_filter($this->read()['requests'], fn (array $request) => $request['method'] !== 'GET'));
    }

    /** @return array<string, mixed> */
    public static function app(string $id, string $name, string $slug): array
    {
        return ['id' => $id, 'name' => $name, 'slug' => $slug, 'environments' => array_map(
            fn (string $environment) => ['id' => "{$id}-{$environment}", 'name' => $environment, 'slug' => $environment],
            ['main', 'production'],
        )];
    }

    /** @return array<string, mixed> */
    private function read(): array
    {
        return json_decode((string) file_get_contents(self::$state), true);
    }

    /** @param array<string, mixed> $state */
    private function write(array $state): void
    {
        file_put_contents(self::$state, json_encode($state));
    }

    private static function start(): Process
    {
        self::$state = temporaryDirectory().'/state.json';

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        self::$url = "http://{$address}";

        $server = new Process(
            [(string) (new PhpExecutableFinder)->find(false), '-S', $address, __DIR__.'/cloud-server.php'],
            env: ['FAKE_CLOUD_STATE' => self::$state],
            timeout: null,
        );
        $server->start();

        for ($tries = 0; $tries < 200; $tries++) {
            if ($connection = @stream_socket_client("tcp://{$address}")) {
                fclose($connection);

                return $server;
            }

            usleep(25_000);
        }

        throw new \RuntimeException('The stand-in for Laravel Cloud did not start: '.$server->getErrorOutput());
    }
}
