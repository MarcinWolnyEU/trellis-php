<?php

declare(strict_types=1);

namespace Trellis\Support;

/**
 * Text that comes from the audited workspace — file names, import specifiers,
 * symbol names, parser messages, notes quoted from CI files, a manifest's
 * package name — made safe for the place it is shown (no upstream file: a
 * trellis-php hardening, docs/parity/report.md).
 *
 * The threat is a stranger's pull request audited in CI whose report is
 * printed to a log or posted as a PR comment. Each output gets its own guard:
 *
 * - {@see self::text()} — the report itself: valid UTF-8, bounded length, so
 *   `json_encode` never refuses it and one value never fills the report.
 * - {@see self::visible()} — a terminal or a CI log: one value stays on one
 *   line, drives no terminal (ESC, BEL, CR, LF, C1, bidi overrides are shown,
 *   not acted on) and cannot start a GitHub Actions workflow command.
 * - {@see self::markdown()} / {@see self::codeSpan()} — Markdown posted as a
 *   PR comment: no HTML, link, image, emphasis, heading, fence, table break
 *   or `@mention` can come from the value.
 * - {@see self::guardStream()} — the last line of defence at the CLI's
 *   streams: whatever reaches stdout or stderr carries no raw control
 *   character other than LF and TAB, and no line starts a workflow command.
 */
final class Untrusted
{
    /** The longest source-derived string the report carries (2 KiB; a longer one is cut and marked). */
    public const MAX_TEXT = 2048;

    /** One C0 control, DEL, or one C1 control (the UTF-8 bytes `C2 80` to `C2 9F`). */
    private const CONTROL = '/[\x00-\x1f\x7f]|\xc2[\x80-\x9f]/';

    /**
     * The format characters that reorder or break a line without being controls: LRM/RLM (U+200E/F), the
     * line and paragraph separators (U+2028/9), the bidi embeddings and overrides (U+202A–E) and isolates
     * (U+2066–9) — the "Trojan Source" set.
     */
    private const FORMAT = '/\xe2\x80[\x8e\x8f\xa8-\xae]|\xe2\x81[\xa6-\xa9]/';

    /** The ASCII punctuation Markdown (CommonMark + GFM) or inline HTML can act on; each is backslash-escaped. */
    private const MARKDOWN = '/[\\\\`*_\[\]()<>!#|&~$]/';

    /** Zero-width space: put after `@` so GitHub never reads a mention (a backslash does not stop one). */
    private const ZWSP = "\u{200B}";

    /**
     * `$text` as it may appear in the report: valid UTF-8 (a byte that is not is replaced by U+FFFD — a report
     * `json_encode` refuses is no report), at most `$max` bytes, cut at a character boundary and marked with the
     * number of bytes left out.
     */
    public static function text(string $text, int $max = self::MAX_TEXT): string
    {
        if (strlen($text) <= $max) {
            return self::scrubbed($text);
        }
        $kept = mb_strcut($text, 0, $max, 'UTF-8');

        return self::scrubbed($kept) . '… [' . (strlen($text) - strlen($kept)) . ' more bytes not shown]';
    }

    /** `$text` with every byte that is not valid UTF-8 (an overlong form, a lone surrogate, a stray continuation byte) replaced by U+FFFD. */
    public static function scrubbed(string $text): string
    {
        return Path::scrubbed($text);
    }

    /**
     * Every string below `$value` (keys untouched) through {@see self::text()} — the choke point where measured
     * findings and metrics become report evidence. The shape is unchanged.
     */
    public static function textDeep(mixed $value, int $max = self::MAX_TEXT): mixed
    {
        if (is_string($value)) {
            return self::text($value, $max);
        }
        if (!is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::textDeep($item, $max);
        }

        return $value;
    }

    /**
     * `$text` with every control character shown instead of acted on, so one value stays on one line and cannot drive a
     * terminal: `\n`, `\r` and `\t` by name, any other C0 control or DEL as `\xNN` (two lowercase hex digits), a C1 control
     * (U+0080 to U+009F, which includes the CSI introducer) as `\u{NN}`, a bidi or line-separator format character as
     * `\u{NNNN}`. A value that would start a GitHub Actions workflow command (`::`, after leading blanks) or holds a legacy
     * `##[` command shows its first colon or hash as `\x3a` / `\x23`. Nothing else changes; applying it twice changes nothing.
     */
    public static function visible(string $text): string
    {
        if (preg_match(self::CONTROL, $text) === 1) {
            $text = (string) preg_replace_callback(self::CONTROL, static function (array $match): string {
                $byte = $match[0];
                $named = ["\n" => '\n', "\r" => '\r', "\t" => '\t'][$byte] ?? null;
                if ($named !== null) {
                    return $named;
                }

                return strlen($byte) === 1 ? sprintf('\x%02x', ord($byte)) : sprintf('\u{%x}', ord($byte[1]));
            }, $text);
        }
        if (preg_match(self::FORMAT, $text) === 1) {
            $text = (string) preg_replace_callback(
                self::FORMAT,
                static fn(array $match): string => sprintf('\u{%x}', mb_ord($match[0], 'UTF-8')),
                $text,
            );
        }

        return self::withoutWorkflowCommand($text);
    }

    /**
     * Every string below `$value` (keys untouched) through {@see self::visible()} — the whole of a report before a
     * renderer reads it, so no field can be missed. The shape is unchanged.
     *
     * @template T of array
     * @param T $value
     * @return T
     */
    public static function visibleDeep(array $value): array
    {
        /** @var T $visible */
        $visible = self::visibleAny($value);

        return $visible;
    }

    private static function visibleAny(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::visible($value);
        }
        if (!is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::visibleAny($item);
        }

        return $value;
    }

    /**
     * `$text` as inert Markdown inline text, safe in a table cell, a list item or a heading: first
     * {@see self::visible()} (one line, no controls), then every Markdown- or HTML-significant ASCII punctuation
     * character backslash-escaped (`\ ` * _ [ ] ( ) < > ! # | & ~ $` — so no tag, entity, link, image, emphasis,
     * fence, heading, math or cell break), and every `@` followed by a zero-width space (no `@mention`).
     */
    public static function markdown(string $text): string
    {
        $escaped = (string) preg_replace(self::MARKDOWN, '\\\\$0', self::visible($text));

        return str_replace('@', '@' . self::ZWSP, $escaped);
    }

    /**
     * `$text` as one inline code span: {@see self::visible()} text between backtick fences one longer than its longest
     * backtick run (padded with a space when it starts or ends with a backtick, as CommonMark requires), with `|`
     * escaped so a GFM table cell never splits inside it. Code spans render HTML, links and mentions literally.
     */
    public static function codeSpan(string $text): string
    {
        $body = str_replace('|', '\\|', self::visible($text));
        if ($body === '') {
            return '` `';
        }
        $longest = 0;
        preg_match_all('/`+/', $body, $runs);
        foreach ($runs[0] as $run) {
            $longest = max($longest, strlen($run));
        }
        $fence = str_repeat('`', $longest + 1);
        $pad = str_starts_with($body, '`') || str_ends_with($body, '`') ? ' ' : '';

        return $fence . $pad . $body . $pad . $fence;
    }

    /**
     * The backstop for everything the CLI writes: any raw C0 control other than LF and TAB, DEL, or C1 control is
     * shown as `\u00NN` (a valid JSON escape, so a JSON document stays a JSON document that decodes to the same value),
     * and a line that would start a GitHub Actions workflow command (`::` after leading blanks) shows its first colon
     * as `:`. Text without any of these is returned unchanged.
     */
    public static function guardStream(string $text): string
    {
        $guarded = (string) preg_replace_callback(
            '/[\x00-\x08\x0b-\x1f\x7f]|\xc2[\x80-\x9f]/',
            static fn(array $match): string => sprintf('\u%04x', strlen($match[0]) === 1 ? ord($match[0]) : ord($match[0][1])),
            $text,
        );

        return (string) preg_replace('/^([ \t]*):(?=:)/m', '$1\\u003a', $guarded);
    }

    /** {@see self::visible()}'s workflow-command rule: a leading `::` and any `##[` lose their first character's meaning. */
    private static function withoutWorkflowCommand(string $text): string
    {
        if (str_contains($text, '##[')) {
            $text = str_replace('##[', '#\x23[', $text);
        }

        return (string) preg_replace('/^([ \t]*):(?=:)/', '$1\\x3a', $text);
    }
}
