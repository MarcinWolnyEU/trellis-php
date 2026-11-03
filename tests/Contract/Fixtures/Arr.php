<?php

declare(strict_types=1);

namespace Trellis\Tests\Contract\Fixtures;

/**
 * Test helpers for TypeScript object-spread idioms: `{ ...x, k: undefined }`
 * (an absent key) becomes `Arr::omit($x, 'k')`.
 */
final class Arr
{
    /**
     * @param array<array-key, mixed> $array
     * @return array<array-key, mixed>
     */
    public static function omit(array $array, string ...$keys): array
    {
        foreach ($keys as $key) {
            unset($array[$key]);
        }

        return $array;
    }

    /** `JSON.parse(JSON.stringify(value))` — a JSON round trip to plain arrays. */
    public static function roundTrip(mixed $value): mixed
    {
        return json_decode((string) json_encode($value), true);
    }
}
