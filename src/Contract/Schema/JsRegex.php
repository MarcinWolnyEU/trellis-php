<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

/**
 * JavaScript regular-expression sources run through PCRE (no upstream file —
 * zod schemas take JS `RegExp` literals).
 *
 * Schema patterns are written as **JS sources without delimiters**
 * (`^[a-z][a-z0-9-]*$`), so the same text upstream uses is the text ported.
 * Compilation picks a delimiter that cannot clash with the source and adds
 * PCRE's `D` modifier so `$` matches only at the very end, as in JS (PCRE's
 * default `$` also matches before a trailing newline). Sources stay in
 * non-unicode mode, like the upstream literals (no `u` flag).
 *
 * JS and PCRE agree on the constructs the contracts use (anchors, classes,
 * groups, quantifiers, `\d`). Exotic syntax may differ (e.g. JS accepting an
 * empty class `[]`); user-supplied patterns are validated by compiling them
 * here, so what validates is exactly what later matches.
 */
final class JsRegex
{
    private const DELIMITER = "\x01";

    /** Compile a JS regex source to a PCRE pattern; `null` when PCRE rejects it. */
    public static function compile(string $source): ?string
    {
        if (str_contains($source, self::DELIMITER)) {
            return null;
        }
        $pattern = self::DELIMITER . $source . self::DELIMITER . 'D';
        set_error_handler(static fn(): bool => true);
        try {
            $ok = preg_match($pattern, '');
        } finally {
            restore_error_handler();
        }

        return $ok === false ? null : $pattern;
    }

    /** Whether a compiled pattern matches `$subject` (JS `RegExp.prototype.test`). */
    public static function test(string $pattern, string $subject): bool
    {
        return preg_match($pattern, $subject) === 1;
    }

    /** `RegExp.prototype.toString()` for a flagless source: `/source/` with `/` escaped. */
    public static function display(string $source): string
    {
        $escaped = '';
        $length = strlen($source);
        $inClass = false;
        for ($i = 0; $i < $length; $i++) {
            $char = $source[$i];
            if ($char === '\\' && $i + 1 < $length) {
                $escaped .= $char . $source[++$i];
                continue;
            }
            if ($char === '[') {
                $inClass = true;
            } elseif ($char === ']') {
                $inClass = false;
            } elseif ($char === '/' && !$inClass) {
                $escaped .= '\\/';
                continue;
            }
            $escaped .= $char;
        }

        return '/' . $escaped . '/';
    }
}
