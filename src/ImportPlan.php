<?php

declare(strict_types=1);

namespace STS\Keep;

use STS\Keep\Exceptions\KeepException;
use STS\Keep\Exceptions\StoreFailed;

/** What importing a .env file into an environment would do. */
final readonly class ImportPlan
{
    /**
     * @param  array<string, string>  $set  values to store
     * @param  list<string>  $same  already there, or in the parent, with the same value
     * @param  list<string>  $different  already there with another value, so left alone
     * @param  list<string>  $blank  blank in the file, so not set
     * @param  list<string>  $unusable  names Keep can't store
     */
    private function __construct(
        public array $set,
        public array $same,
        public array $different,
        public array $blank,
        public array $unusable,
    ) {}

    /**
     * @param  array<string, string>  $file
     * @param  array<string, Value>  $current
     */
    public static function make(array $file, array $current, string $environment, bool $overwrite): self
    {
        $plan = ['set' => [], 'same' => [], 'different' => [], 'blank' => [], 'unusable' => []];

        foreach ($file as $key => $value) {
            $key = (string) $key;
            $existing = $current[$key] ?? null;

            match (true) {
                ! KeyRule::validName($key) => $plan['unusable'][] = $key,
                $existing?->value === $value => $plan['same'][] = $key,
                $existing?->from === $environment && ! $overwrite => $plan['different'][] = $key,
                $value === '' => $plan['blank'][] = $key,
                default => $plan['set'][$key] = $value,
            };
        }

        return new self(...$plan);
    }

    /** @param list<string> $keys blank keys to store as blank */
    public function keepBlank(array $keys): self
    {
        return new self(
            $this->set + array_fill_keys(array_intersect($this->blank, $keys), ''),
            $this->same,
            $this->different,
            array_values(array_diff($this->blank, $keys)),
            $this->unusable,
        );
    }

    /**
     * Lists every name first, so a key that couldn't be stored shows up as missing.
     *
     * @return list<string> things the person should know, such as a cost
     */
    public function apply(Environment $environment): array
    {
        foreach ($this->set as $key => $value) {
            $environment->ensureStorable($key, $value);
        }

        $environment->register(...array_keys($this->set), ...$this->same, ...$this->different, ...$this->blank);

        $notes = [];
        $stored = [];

        foreach ($this->set as $key => $value) {
            try {
                $notes[] = $environment->set($key, $value);
            } catch (KeepException $e) {
                $left = array_diff(array_keys($this->set), $stored);

                throw new StoreFailed($e->getMessage()
                    .($stored === [] ? '' : ' Stored before that: '.implode(', ', $stored).'.')
                    .' Not stored: '.implode(', ', $left).'. When the problem is solved, run the same import again.', previous: $e);
            }

            $stored[] = $key;
        }

        return array_values(array_filter($notes));
    }
}
