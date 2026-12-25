<?php

declare(strict_types=1);

namespace STS\Keep\Ui;

final readonly class Response
{
    private const REASONS = [
        200 => 'OK',
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        404 => 'Not Found',
        405 => 'Method Not Allowed',
        409 => 'Conflict',
        413 => 'Content Too Large',
        422 => 'Unprocessable Content',
        431 => 'Request Header Fields Too Large',
        500 => 'Internal Server Error',
    ];

    /** Nothing may be cached, framed, or loaded from anywhere else. */
    private const HEADERS = [
        'Cache-Control' => 'no-store',
        'Content-Security-Policy' => "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; connect-src 'self'; form-action 'none'; base-uri 'none'; frame-ancestors 'none'",
        'Cross-Origin-Opener-Policy' => 'same-origin',
        'Cross-Origin-Resource-Policy' => 'same-origin',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
        'Connection' => 'close',
    ];

    public function __construct(
        public int $status,
        public string $body,
        public string $type,
    ) {}

    /** @param array<string, mixed> $data */
    public static function json(int $status, array $data): self
    {
        return new self($status, json_encode((object) $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'application/json');
    }

    public static function text(int $status, string $text): self
    {
        return new self($status, $text, 'text/plain; charset=utf-8');
    }

    public function toBytes(): string
    {
        $headers = ['Content-Type' => $this->type, 'Content-Length' => (string) strlen($this->body)] + self::HEADERS;
        $lines = array_map(fn (string $name, string $value) => "{$name}: {$value}", array_keys($headers), $headers);

        return "HTTP/1.1 {$this->status} ".(self::REASONS[$this->status] ?? 'Unknown')."\r\n".implode("\r\n", $lines)."\r\n\r\n".$this->body;
    }
}
