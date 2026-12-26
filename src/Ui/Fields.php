<?php

declare(strict_types=1);

namespace STS\Keep\Ui;

/** What the page sent, checked for the right types. */
final readonly class Fields
{
    /** @param array<mixed> $data */
    private function __construct(private array $data) {}

    public static function fromJson(string $json): self
    {
        $data = json_decode($json);

        return is_object($data) ? new self(get_object_vars($data)) : throw new Refused(400);
    }

    public function text(string $name): string
    {
        return $this->optionalText($name) ?? throw new Refused(400, "[{$name}] is missing.");
    }

    public function optionalText(string $name): ?string
    {
        $value = $this->data[$name] ?? null;

        return $value === null || is_string($value) ? $value : throw new Refused(400, "[{$name}] must be text.");
    }

    public function flag(string $name): bool
    {
        $value = $this->data[$name] ?? false;

        return is_bool($value) ? $value : throw new Refused(400, "[{$name}] must be true or false.");
    }

    /** @return list<string> */
    public function texts(string $name): array
    {
        $value = $this->data[$name] ?? [];

        return is_array($value) && array_filter($value, is_string(...)) === $value
            ? array_values($value)
            : throw new Refused(400, "[{$name}] must be a list of text.");
    }

    public function group(string $name): ?self
    {
        $value = $this->data[$name] ?? null;

        return match (true) {
            $value === null => null,
            is_object($value) => new self(get_object_vars($value)),
            default => throw new Refused(400, "[{$name}] must be an object."),
        };
    }
}
