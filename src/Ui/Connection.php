<?php

declare(strict_types=1);

namespace STS\Keep\Ui;

use Closure;

/** One browser connection: it reads one request, sends one answer and closes. */
final class Connection
{
    private const MAX_HEAD = 16_384;

    /** Room for the biggest value a store takes, even if every character of it is escaped. */
    private const MAX_BODY = 1_048_576;

    private const CHUNK = 65_536;

    private string $in = '';

    private string $out = '';

    private bool $answered = false;

    private bool $sent = false;

    private float $lastActive;

    /** @param resource $stream */
    public function __construct(public readonly mixed $stream)
    {
        $this->lastActive = microtime(true);
        stream_set_blocking($stream, false);
    }

    public function wantsToWrite(): bool
    {
        return $this->out !== '';
    }

    public function idleSince(float $seconds): bool
    {
        return microtime(true) - $this->lastActive > $seconds;
    }

    /**
     * Reads what has arrived, and answers once the request is complete.
     *
     * @param  Closure(Request): Response  $handle
     * @return bool false when the connection is finished
     */
    public function read(Closure $handle): bool
    {
        $bytes = @fread($this->stream, self::CHUNK);

        if ($bytes === false || ($bytes === '' && feof($this->stream))) {
            return false;
        }

        // Once there is an answer, ignore the rest. Closing too early would lose the answer.
        if ($this->answered || $bytes === '') {
            return true;
        }

        $this->lastActive = microtime(true);
        $this->in .= $bytes;

        try {
            $request = $this->request();
            $response = $request === null ? null : $handle($request);
        } catch (Refused $e) {
            $response = Response::text($e->status, $e->getMessage());
        }

        if ($response !== null) {
            $this->answered = true;
            $this->in = '';
            $this->out = $response->toBytes();
            $this->lastActive = microtime(true);
        }

        return true;
    }

    /** @return bool false when the connection is finished */
    public function write(): bool
    {
        $sent = @fwrite($this->stream, substr($this->out, 0, self::CHUNK));

        if ($sent === false) {
            return false;
        }

        if ($sent > 0) {
            $this->out = substr($this->out, $sent);
            $this->lastActive = microtime(true);
        }

        if ($this->out === '' && ! $this->sent) {
            $this->sent = true;
            stream_socket_shutdown($this->stream, STREAM_SHUT_WR);
        }

        return true;
    }

    public function close(): void
    {
        fclose($this->stream);
    }

    /** The request, or null while some of it is still to come. */
    private function request(): ?Request
    {
        $end = strpos($this->in, "\r\n\r\n");

        if (($end === false ? strlen($this->in) : $end) > self::MAX_HEAD) {
            throw new Refused(431, 'The headers are too long.');
        }

        if ($end === false) {
            return null;
        }

        $request = Request::parse(substr($this->in, 0, $end));

        if ($request->length() > self::MAX_BODY) {
            throw new Refused(413, 'That is too big to be a secret.');
        }

        $body = substr($this->in, $end + 4);

        return strlen($body) < $request->length() ? null : $request->withBody(substr($body, 0, $request->length()));
    }
}
