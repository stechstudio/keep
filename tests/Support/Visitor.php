<?php

declare(strict_types=1);

namespace STS\Keep\Tests\Support;

use Closure;
use RuntimeException;
use STS\Keep\Ui\Request;
use STS\Keep\Ui\Response;
use STS\Keep\Ui\Server;

/** Talks to the UI's server over a real connection, running the server in between. */
final readonly class Visitor
{
    /** @param Closure(Request): Response $handle */
    public function __construct(private Server $server, private Closure $handle) {}

    public function send(string $request): string
    {
        $connection = $this->open();
        $this->write($connection, $request);

        return $this->read($connection);
    }

    /** @return resource */
    public function open()
    {
        $connection = stream_socket_client('tcp://'.$this->server->address());
        stream_set_blocking($connection, false);
        $this->server->serve($this->handle, 0.01);

        return $connection;
    }

    /** @param resource $connection */
    public function write($connection, string $bytes): void
    {
        fwrite($connection, $bytes);
        $this->server->serve($this->handle, 0.01);
    }

    /** @param resource $connection */
    public function read($connection): string
    {
        $answer = '';
        $deadline = microtime(true) + 5;

        while (! feof($connection)) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('The server never finished: '.substr($answer, 0, 200));
            }

            $this->server->serve($this->handle, 0.01);
            $answer .= stream_get_contents($connection);
        }

        fclose($connection);
        $this->server->serve($this->handle, 0.01);

        return $answer;
    }
}
