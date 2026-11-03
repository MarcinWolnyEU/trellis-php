<?php

declare(strict_types=1);

namespace Trellis\Report;

use Trellis\Support\Untrusted;

/**
 * JavaScript string semantics the report renderers rely on (no single
 * upstream peer: upstream repeats `pad` in audit-terminal.ts and
 * audit-terminal-providers.ts, `padStart` in audit-terminal.ts, and `cell` in
 * audit-markdown.ts and compare-render.ts; they are shared here once).
 *
 * Column widths are measured like JS `String.prototype.length` (UTF-16 code
 * units), so a padded column lines up exactly where upstream's does even if a
 * value ever carries non-ASCII text.
 *
 * @internal shared by the Report renderers only
 */
final class Text
{
    /** JS whitespace, as matched by `String.prototype.trimStart()`. */
    private const JS_WHITESPACE = '[\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]';

    /** `s.length`: the number of UTF-16 code units. */
    public static function length(string $s): int
    {
        if (preg_match('/[\x80-\xff]/', $s) !== 1) {
            return strlen($s);
        }

        return intdiv(strlen(mb_convert_encoding($s, 'UTF-16LE', 'UTF-8')), 2);
    }

    /** Right-pad `$s` to `$width` for fixed-width columns. */
    public static function pad(string $s, int $width): string
    {
        $length = self::length($s);

        return $length >= $width ? $s : $s . str_repeat(' ', $width - $length);
    }

    /** Left-pad `$s` to `$width` for right-aligned numeric columns. */
    public static function padStart(string $s, int $width): string
    {
        $length = self::length($s);

        return $length >= $width ? $s : str_repeat(' ', $width - $length) . $s;
    }

    /**
     * A free-text value as inert Markdown for a table cell, a list item or a heading ({@see Untrusted::markdown()}):
     * one line, no control character, every Markdown/HTML-significant character escaped and no `@mention`.
     * Upstream escapes only `|` and newlines; a report posted as a PR comment must not carry HTML, links or mentions.
     */
    public static function cell(string $text): string
    {
        return Untrusted::markdown($text);
    }

    /** A free-text value as one inline code span that is safe inside a table cell ({@see Untrusted::codeSpan()}). */
    public static function code(string $text): string
    {
        return Untrusted::codeSpan($text);
    }

    /** `$text` shown, never acted on, by a terminal or a CI log ({@see Untrusted::visible()}). */
    public static function visible(string $text): string
    {
        return Untrusted::visible($text);
    }

    /** `s.trimStart()` with JavaScript's whitespace set. */
    public static function trimStart(string $s): string
    {
        return (string) preg_replace('/^' . self::JS_WHITESPACE . '+/u', '', $s);
    }

    /**
     * The width of the widest value, never below `$minimum` — the
     * `Math.max(minimum, ...values.map((v) => v.length))` column idiom.
     *
     * @param list<string> $values
     */
    public static function columnWidth(int $minimum, array $values): int
    {
        $width = $minimum;
        foreach ($values as $value) {
            $width = max($width, self::length($value));
        }

        return $width;
    }
}
