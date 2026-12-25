<?php

declare(strict_types=1);

namespace STS\Keep\Ui;

final readonly class Request
{
    /** @param array<string, string> $headers by lowercase name */
    public function __construct(
        public string $method,
        public string $path,
        private array $headers = [],
        public string $body = '',
    ) {}

    /**
     * Reads the line and headers before a body.
     *
     * @throws Refused
     */
    public static function parse(string $head): self
    {
        $lines = explode("\r\n", $head);

        if (preg_match('#^([A-Z]+) (/[^\s?]*)(?:\?\S*)? HTTP/1\.[01]$#D', array_shift($lines), $first) !== 1) {
            throw new Refused(400);
        }

        $headers = [];

        foreach ($lines as $line) {
            if (preg_match('/^([A-Za-z0-9-]+):[ \t]*(.*?)[ \t]*$/D', $line, $header) !== 1) {
                throw new Refused(400);
            }

            $name = strtolower($header[1]);

            if (isset($headers[$name]) && in_array($name, ['host', 'content-length'], true)) {
                throw new Refused(400);
            }

            $headers[$name] = $header[2];
        }

        if (isset($headers['transfer-encoding']) || ! ctype_digit($headers['content-length'] ?? '0')) {
            throw new Refused(400);
        }

        return new self($first[1], $first[2], $headers);
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    public function length(): int
    {
        return (int) $this->header('Content-Length');
    }

    public function withBody(string $body): self
    {
        return new self($this->method, $this->path, $this->headers, $body);
    }
}
