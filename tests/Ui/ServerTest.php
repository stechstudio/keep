<?php

use STS\Keep\Exceptions\CommandFailed;
use STS\Keep\Tests\Support\Visitor;
use STS\Keep\Ui\Request;
use STS\Keep\Ui\Response;
use STS\Keep\Ui\Server;

beforeEach(function () {
    $this->seen = [];
    $this->server = Server::listen(0, idle: 0.3);
    $this->visitor = new Visitor($this->server, function (Request $request) {
        $this->seen[] = $request;

        return new Response(200, 'hello', 'text/plain');
    });
});

afterEach(fn () => $this->server->close());

it('answers a request', function () {
    $answer = $this->visitor->send("GET /page?a=b HTTP/1.1\r\nHost: here\r\nX-Thing:  one \r\n\r\n");

    expect($answer)->toStartWith("HTTP/1.1 200 OK\r\n")
        ->and($answer)->toContain("Content-Length: 5\r\n", "Connection: close\r\n")
        ->and($answer)->toEndWith("\r\n\r\nhello")
        ->and($this->seen[0]->method)->toBe('GET')
        ->and($this->seen[0]->path)->toBe('/page')
        ->and($this->seen[0]->header('x-thing'))->toBe('one')
        ->and($this->seen[0]->header('X-Missing'))->toBe('');
});

it('waits for the whole body', function () {
    $connection = $this->visitor->open();
    $this->visitor->write($connection, "POST /save HTTP/1.1\r\nHost: here\r\nContent-Length: 11\r\n\r\nhello");
    expect($this->seen)->toBe([]);

    $this->visitor->write($connection, ' world');
    $this->visitor->read($connection);

    expect($this->seen[0]->body)->toBe('hello world');
});

it('reads a request that arrives in pieces', function () {
    $connection = $this->visitor->open();

    foreach (str_split("GET / HTTP/1.1\r\nHost: here\r\n\r\n", 5) as $piece) {
        $this->visitor->write($connection, $piece);
    }

    expect($this->visitor->read($connection))->toContain('200 OK');
});

it('keeps answering while another connection says nothing', function () {
    $silent = $this->visitor->open();

    expect($this->visitor->send("GET / HTTP/1.1\r\nHost: here\r\n\r\n"))->toContain('200 OK');

    fclose($silent);
});

it('closes a connection that says nothing', function () {
    $silent = $this->visitor->open();

    expect($this->visitor->read($silent))->toBe('')
        ->and($this->server->connections())->toBe(0);
});

it('keeps a connection that spoke up while another answer took long', function () {
    $waiting = $this->visitor->open();
    $slow = new Visitor($this->server, function (Request $request) use ($waiting) {
        if ($request->path === '/slow') {
            fwrite($waiting, "GET /next HTTP/1.1\r\nHost: here\r\n\r\n");
            usleep(400_000);
        }

        return new Response(200, $request->path, 'text/plain');
    });

    expect($slow->send("GET /slow HTTP/1.1\r\nHost: here\r\n\r\n"))->toEndWith('/slow')
        ->and($slow->read($waiting))->toEndWith('/next');
});

it('still sends an answer that had to wait for a slow one', function () {
    [$quick, $slow] = [$this->visitor->open(), $this->visitor->open()];
    $visitor = new Visitor($this->server, function (Request $request) {
        usleep($request->path === '/slow' ? 400_000 : 0);

        return new Response(200, $request->path, 'text/plain');
    });
    fwrite($quick, "GET /quick HTTP/1.1\r\nHost: here\r\n\r\n");
    fwrite($slow, "GET /slow HTTP/1.1\r\nHost: here\r\n\r\n");

    expect($visitor->read($quick))->toEndWith('/quick')
        ->and($visitor->read($slow))->toEndWith('/slow');
});

it('takes only so many connections at once, and gets to the rest later', function () {
    $silent = array_map(fn () => $this->visitor->open(), range(1, 40));
    $last = $this->visitor->open();
    $this->visitor->write($last, "GET / HTTP/1.1\r\nHost: here\r\n\r\n");

    expect($this->server->connections())->toBe(32)
        ->and($this->visitor->read($last))->toContain('200 OK');

    array_map(fclose(...), $silent);
});

it('sends an answer too big to send at once', function () {
    $big = str_repeat('0123456789', 400_000);
    $visitor = new Visitor($this->server, fn () => new Response(200, $big, 'text/plain'));

    expect($visitor->send("GET / HTTP/1.1\r\nHost: here\r\n\r\n"))->toEndWith("\r\n\r\n{$big}");
});

it('refuses what it does not understand', function (string $request, string $status) {
    expect($this->visitor->send($request))->toStartWith("HTTP/1.1 {$status}")
        ->and($this->seen)->toBe([]);
})->with([
    'nonsense' => ["hello\r\n\r\n", '400'],
    'a broken header' => ["GET / HTTP/1.1\r\nHost here\r\n\r\n", '400'],
    'two hosts' => ["GET / HTTP/1.1\r\nHost: here\r\nHost: there\r\n\r\n", '400'],
    'a length that is not a number' => ["POST / HTTP/1.1\r\nHost: here\r\nContent-Length: +5\r\n\r\nhello", '400'],
    'a chunked body' => ["POST / HTTP/1.1\r\nHost: here\r\nTransfer-Encoding: chunked\r\n\r\n", '400'],
    'headers without end' => ["GET / HTTP/1.1\r\nX: ".str_repeat('a', 20_000), '431'],
    'a body that is too big' => ["POST / HTTP/1.1\r\nHost: here\r\nContent-Length: 99999999\r\n\r\n", '413'],
]);

it('says when the port is taken', function () {
    $port = (int) substr(strrchr($this->server->address(), ':'), 1);

    expect(fn () => Server::listen($port))->toThrow(CommandFailed::class, "Port {$port}");
});

it('only listens on this computer', function () {
    expect($this->server->address())->toMatch('/^127\.0\.0\.1:\d+$/');
});
