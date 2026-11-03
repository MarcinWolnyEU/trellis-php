<?php

declare(strict_types=1);

namespace Trellis\Standards;

/**
 * JavaScript string semantics the standards ports rely on (no upstream file;
 * module-local helper for drift.ts, drift-report.ts and brand.ts).
 *
 * Upstream reads files with `Buffer#toString()` (UTF-8 decode, invalid
 * sequences become U+FFFD) and matches them with JS regexes whose `\s` is
 * the ECMAScript WhiteSpace + LineTerminator set. These helpers reproduce
 * that so the matchers see the same text upstream does.
 *
 * @internal
 */
final class JsText
{
    /** ECMAScript `\s` as a PCRE character-class body (use with the `u` modifier). */
    public const WS = '\t\n\x{0B}\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

    /** ECMAScript `.` (any code point except a LineTerminator) as a PCRE class. */
    public const DOT = '[^\n\r\x{2028}\x{2029}]';

    /** `Buffer#toString()`: valid UTF-8 passes through; invalid sequences become U+FFFD. */
    public static function decodeUtf8(string $bytes): string
    {
        if (preg_match('//u', $bytes) === 1) {
            return $bytes;
        }
        $json = json_encode($bytes, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $decoded = $json === false ? null : json_decode($json);

        return is_string($decoded) ? $decoded : $bytes;
    }

    /** `String#trim()`. */
    public static function trim(string $text): string
    {
        return preg_replace('/^[' . self::WS . ']+|[' . self::WS . ']+$/uD', '', $text) ?? trim($text);
    }

    /** `String#trimEnd()`. */
    public static function trimEnd(string $text): string
    {
        return preg_replace('/[' . self::WS . ']+$/uD', '', $text) ?? rtrim($text);
    }

    /** `text.replace(/\s+/g, " ")`. */
    public static function collapseWhitespace(string $text): string
    {
        return preg_replace('/[' . self::WS . ']+/u', ' ', $text) ?? $text;
    }

    /** `String#length` for display padding (code points; equal to UTF-16 units in the BMP). */
    public static function length(string $text): int
    {
        return mb_strlen($text, 'UTF-8');
    }

    /** Right-pad `$text` to `$width` for fixed-width columns. */
    public static function pad(string $text, int $width): string
    {
        $length = self::length($text);

        return $length >= $width ? $text : $text . str_repeat(' ', $width - $length);
    }
}
