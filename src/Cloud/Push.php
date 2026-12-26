<?php

declare(strict_types=1);

namespace STS\Keep\Cloud;

use STS\Keep\Exceptions\CloudFailed;

/** What sending values to a Laravel Cloud environment would change there. */
final readonly class Push
{
    /** The most Cloud stores for one environment, counted as KEY=value. */
    private const MOST_BYTES = 25_000;

    /** @var array<string, string> */
    public array $added;

    /** @var array<string, string> */
    public array $changed;

    /** @var list<string> keys that only Cloud has */
    public array $extra;

    /**
     * @param  array<string, string>  $values
     * @param  array<string, string>  $current
     */
    private function __construct(private Client $client, private Target $target, private array $values, private array $current)
    {
        $this->added = array_diff_key($values, $current);
        $this->changed = array_filter(
            array_intersect_key($values, $current),
            fn (string $value, string $key) => $current[$key] !== $value,
            ARRAY_FILTER_USE_BOTH,
        );
        $this->extra = array_keys(array_diff_key($current, $values));
    }

    /** @param array<string, string> $values */
    public static function plan(Client $client, Link $link, array $values): self
    {
        $target = $client->find($link);

        return new self($client, $target, $values, $client->variables($target));
    }

    public function changesNothing(bool $prune): bool
    {
        return $this->added === [] && $this->changed === [] && ($this->extra === [] || ! $prune);
    }

    /** Adding comes before removing, so everything has to fit at the same time. */
    public function ensureItFits(): void
    {
        $most = number_format(self::MOST_BYTES);
        $own = $this->bytes($this->values);
        $all = $this->bytes($this->values + $this->current);

        if ($own > self::MOST_BYTES) {
            throw new CloudFailed('That is '.number_format($own)." bytes, and Laravel Cloud holds at most {$most} for one environment. Nothing was changed.");
        }

        if ($all > self::MOST_BYTES) {
            throw new CloudFailed('Together with what only Laravel Cloud has, that is '.number_format($all)." bytes, and it holds at most {$most} for one environment. Nothing was changed. Remove some of these in Laravel Cloud first: ".implode(', ', $this->extra).'.');
        }
    }

    /**
     * Cloud also counts quotes, so it may refuse a little less than this.
     *
     * @param  array<string, string>  $values
     */
    private function bytes(array $values): int
    {
        return array_sum(array_map(fn (string $key, string $value) => strlen("{$key}={$value}"), array_keys($values), $values));
    }

    /** Exactly where the values go. */
    public function destination(): string
    {
        return $this->target->name;
    }

    /** Sends the changes and reads everything back to check it. Only then does it remove anything. */
    public function apply(bool $prune): void
    {
        $this->client->set($this->target, $this->shrinkingFirst());
        $this->ensureStored(array_intersect_key($this->current, array_flip($this->extra)));

        if (! $prune || $this->extra === []) {
            return;
        }

        $this->client->delete($this->target, $this->extra);
        $left = array_keys(array_intersect_key($this->ensureStored(), array_flip($this->extra)));

        if ($left !== []) {
            throw new CloudFailed('Laravel Cloud still has: '.implode(', ', $left).'. Everything else was sent. Remove these in Laravel Cloud.');
        }
    }

    /**
     * Cloud takes a limited number at once. In this order, it never needs more room halfway than before or after.
     *
     * @return array<string, string> what to send, starting with what frees the most room
     */
    private function shrinkingFirst(): array
    {
        $send = $this->added + $this->changed;
        $grows = fn (string $key) => $this->bytes([$key => $send[$key]]) - $this->bytes(array_intersect_key($this->current, [$key => true]));

        uksort($send, fn (int|string $a, int|string $b) => $grows((string) $a) <=> $grows((string) $b));

        return $send;
    }

    /**
     * @param  array<string, string>  $kept  values that only Cloud has, and that must still be there
     * @return array<string, string> what Cloud has now
     */
    private function ensureStored(array $kept = []): array
    {
        $stored = $this->client->variables($this->target);
        $wrong = array_keys(array_diff_assoc($this->values, $stored));
        $lost = array_keys(array_diff_assoc($kept, $stored));

        if ($wrong !== []) {
            throw new CloudFailed('Laravel Cloud stored a different value for: '.implode(', ', $wrong).". It may remove spaces at the start or end. Don't deploy until this is fixed.");
        }

        if ($lost !== []) {
            throw new CloudFailed('Laravel Cloud no longer has the same value for: '.implode(', ', $lost).". Keep doesn't have these and didn't change them. Check them in Laravel Cloud before you deploy.");
        }

        return $stored;
    }
}
