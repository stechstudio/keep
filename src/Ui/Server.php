<?php

declare(strict_types=1);

namespace STS\Keep\Ui;

use Closure;
use STS\Keep\Exceptions\CommandFailed;

/**
 * A web server for one person on this computer.
 *
 * PHP's built-in server forgets everything between requests, so it would ask a password manager for a
 * key every time. This one stays in the same process.
 */
final class Server
{
    /** The rest wait their turn. Without a limit, another program here could use up every file Keep may open. */
    private const MAX_CONNECTIONS = 32;

    /** @var array<int, Connection> */
    private array $connections = [];

    /** @param resource $socket */
    private function __construct(private readonly mixed $socket, private readonly float $idle)
    {
        stream_set_blocking($socket, false);
    }

    /**
     * @param  int  $port  0 for any free one
     * @param  float  $idle  seconds before it gives up on a connection that says nothing
     */
    public static function listen(int $port, float $idle = 10): self
    {
        $socket = @stream_socket_server("tcp://127.0.0.1:{$port}", $code, $reason);

        return $socket === false
            ? throw new CommandFailed("Port {$port} can't be used: {$reason}. Leave out --port to use any free one.")
            : new self($socket, $idle);
    }

    public function address(): string
    {
        return (string) stream_socket_get_name($this->socket, false);
    }

    /**
     * Waits for something to happen, then deals with it.
     *
     * @param  Closure(Request): Response  $handle
     */
    public function serve(Closure $handle, float $wait = 1): void
    {
        $door = count($this->connections) < self::MAX_CONNECTIONS ? [-1 => $this->socket] : [];
        $read = $door + array_map(fn (Connection $connection) => $connection->stream, $this->connections);
        $write = array_map(
            fn (Connection $connection) => $connection->stream,
            array_filter($this->connections, fn (Connection $connection) => $connection->wantsToWrite()),
        );
        $except = null;

        // Ctrl+C interrupts the wait, which PHP reports as a warning.
        if (@stream_select($read, $write, $except, (int) $wait, (int) (fmod($wait, 1) * 1_000_000)) === false) {
            return;
        }

        // Judge this before answering anyone, because an answer can wait minutes for a password manager.
        $idle = array_filter($this->connections, fn (Connection $connection, int $id) => ! isset($read[$id]) && ! isset($write[$id]) && $connection->idleSince($this->idle), ARRAY_FILTER_USE_BOTH);

        foreach (array_keys($idle) as $id) {
            $this->drop($id);
        }

        foreach (array_keys($write) as $id) {
            if (! $this->connections[$id]->write()) {
                $this->drop($id);
            }
        }

        foreach (array_keys($read) as $id) {
            if ($id === -1) {
                $this->accept();
            } elseif (isset($this->connections[$id]) && ! $this->connections[$id]->read($handle)) {
                $this->drop($id);
            }
        }
    }

    public function connections(): int
    {
        return count($this->connections);
    }

    public function close(): void
    {
        array_map($this->drop(...), array_keys($this->connections));
        fclose($this->socket);
    }

    private function accept(): void
    {
        $stream = @stream_socket_accept($this->socket, 0);

        if ($stream !== false) {
            $this->connections[get_resource_id($stream)] = new Connection($stream);
        }
    }

    private function drop(int $id): void
    {
        $this->connections[$id]->close();
        unset($this->connections[$id]);
    }
}
