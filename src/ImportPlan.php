<?php

declare(strict_types=1);

namespace STS\Keep;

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

    /** @return list<string> things the person should know, such as a cost */
    public function apply(Environment $environment): array
    {
        $notes = [];

        foreach ($this->set as $key => $value) {
            $notes[] = $environment->set($key, $value);
        }

        array_map($environment->register(...), [...$this->same, ...$this->different, ...$this->blank]);

        return array_values(array_filter($notes));
    }
}
