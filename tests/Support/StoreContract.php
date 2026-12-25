<?php

declare(strict_types=1);

namespace STS\Keep\Tests\Support;

use Closure;
use STS\Keep\Exceptions\KeyNotFound;
use STS\Keep\Stores\Store;

/** What every store must do. Each test asks for its own empty store. */
final class StoreContract
{
    /** @param Closure(): Store $make */
    public static function verify(string $name, Closure $make): void
    {
        describe($name, function () use ($make) {
            it('starts empty', function () use ($make) {
                expect($make()->read())->toBe([])->and($make()->names())->toBe([]);
            });

            it('reads back what was set', function (string $value) use ($make) {
                $store = $make();
                $store->set('VALUE', $value);

                expect($store->read(['VALUE']))->toBe(['VALUE' => $value])
                    ->and($store->names(['VALUE']))->toBe(['VALUE']);
            })->with([
                'simple' => ['abc'],
                'blank' => [''],
                'several lines' => ["-----BEGIN KEY-----\nab+/c=\n-----END KEY-----\n"],
                'braces and quotes' => ['{{ssm:/x}} "a" \'b\' ${C}'],
                'long' => [str_repeat('0123456789', 400)],
                'over 4 KB' => [str_repeat('0123456789', 500)],
            ]);

            it('reads many keys', function () use ($make) {
                $store = $make();
                $keys = array_map(fn (int $n) => sprintf('KEY_%02d', $n), range(1, 23));
                array_map(fn (string $key) => $store->set($key, "value of {$key}"), $keys);

                $names = $store->names($keys);
                sort($names);
                $values = $store->read($keys);
                ksort($values);

                expect($names)->toBe($keys)
                    ->and($values)->toBe(array_combine($keys, array_map(fn ($key) => "value of {$key}", $keys)));
            });

            it('ignores expected names that have no value', function () use ($make) {
                $store = $make();
                $store->set('A', '1');

                expect($store->read(['A', 'NOWHERE']))->toBe(['A' => '1'])
                    ->and($store->names(['A', 'NOWHERE']))->toBe(['A']);
            });

            it('keeps earlier values, newest first', function () use ($make) {
                $store = $make();
                $store->set('A', 'one');
                $store->set('A', '');
                $store->set('A', 'three');

                $history = $store->history('A');

                expect(array_map(fn ($version) => $version->value, $history))->toBe(['three', '', 'one'])
                    ->and(count(array_unique(array_map(fn ($version) => $version->id, $history))))->toBe(3)
                    ->and($store->read(['A']))->toBe(['A' => 'three']);
            });

            it('deletes a key and lets it be set again', function () use ($make) {
                $store = $make();
                $store->set('A', '1');
                $store->set('B', '2');
                $store->delete('A');

                expect($store->read(['A', 'B']))->toBe(['B' => '2'])
                    ->and($store->names(['A', 'B']))->toBe(['B']);

                $store->set('A', 'again');

                expect($store->read(['A', 'B'])['A'])->toBe('again');
            });

            it('says when a key does not exist', function () use ($make) {
                expect(fn () => $make()->delete('NOWHERE'))->toThrow(KeyNotFound::class, 'NOWHERE')
                    ->and(fn () => $make()->history('NOWHERE'))->toThrow(KeyNotFound::class, 'NOWHERE');
            });
        });
    }
}
