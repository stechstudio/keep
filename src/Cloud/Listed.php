<?php

declare(strict_types=1);

namespace STS\Keep\Cloud;

/** An app or environment in a Laravel Cloud listing. */
final readonly class Listed
{
    private function __construct(public string $id, public string $name, private string $slug) {}

    public static function from(mixed $data): ?self
    {
        $id = $data['id'] ?? null;
        $name = $data['attributes']['name'] ?? null;
        $slug = $data['attributes']['slug'] ?? $name;

        return is_string($id) && is_string($name) && is_string($slug) ? new self($id, $name, $slug) : null;
    }

    public function describe(): string
    {
        return "{$this->name} ({$this->id})";
    }

    public function matches(Reference $wanted): bool
    {
        return in_array($wanted->value, $wanted->isId ? [$this->id] : [$this->name, $this->slug], true);
    }
}
