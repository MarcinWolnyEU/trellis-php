<?php

declare(strict_types=1);

namespace Trellis\Support;

use JsonException;
use stdClass;

/**
 * JSON encode/decode with upstream (`JSON.stringify(value, null, 2)`) layout.
 *
 * PHP cannot tell an empty map from an empty list: `[]` always encodes as a
 * JSON list. Values that must serialize as JSON objects even when empty are
 * passed through {@see Json::object()} (or encoded via a contract schema's
 * dump, which does that conversion guided by the schema).
 */
final class Json
{
    // JSON.stringify leaves U+2028/U+2029 unescaped; PHP escapes them unless told not to.
    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS
        | JSON_THROW_ON_ERROR;

    /** Compact encoding, as `JSON.stringify(value)`. */
    public static function encode(mixed $value): string
    {
        return json_encode($value, self::FLAGS);
    }

    /** Two-space indented encoding, as `JSON.stringify(value, null, 2)`. */
    public static function pretty(mixed $value): string
    {
        $json = json_encode($value, self::FLAGS | JSON_PRETTY_PRINT);

        // String values never contain raw newlines, so leading whitespace is
        // always indentation: halve PHP's four-space steps.
        return (string) preg_replace_callback(
            '/^(?: {4})+/m',
            static fn(array $m): string => str_repeat(' ', intdiv(strlen($m[0]), 2)),
            $json,
        );
    }

    /**
     * Decode to associative arrays.
     *
     * @throws JsonException on malformed input
     */
    public static function decode(string $json): mixed
    {
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    /**
     * Mark an associative array as a JSON object so an empty map encodes as
     * `{}` rather than `[]`.
     *
     * @param array<string, mixed> $map
     * @return array<string, mixed>|stdClass
     */
    public static function object(array $map): array|stdClass
    {
        return $map === [] ? new stdClass() : $map;
    }
}
