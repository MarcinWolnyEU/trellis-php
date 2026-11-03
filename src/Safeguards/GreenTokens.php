<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The tokens of a GitHub expression (no upstream file; round 20 in {@see GreenCondition}, a class of its own in round 23 so that {@see GreenValues} reads the
 * same tokens): `&&`, `||`, a parenthesis, `!`, a status function with its parentheses, and an atom for anything else (a context, a literal, a comparison, a
 * call with its arguments). One pass over the text: linear.
 */
final class GreenTokens
{
    /** What is a token of its own: a blank, `&&`, `||`, a parenthesis, `!` (not `!=`), a status function; anything else is an atom. */
    private const TOKEN_RE = '~\s+|&&|\|\||[()]|!(?!=)|(?:success|failure|cancelled|always)\(\s*\)~A';

    /** @return list<string> the tokens: `&&`, `||`, `(`, `)`, `!`, a status function with its parentheses, or `atom` for anything else */
    public static function of(string $text): array
    {
        $tokens = [];
        for ($i = 0, $length = strlen($text); $i < $length;) {
            [$token, $i] = self::token($text, $i);
            $token === '' || $tokens[] = $token;
        }

        return $tokens;
    }

    /**
     * The token at `$i` (`''` for a blank) and the offset after it.
     *
     * @return array{0: string, 1: int}
     */
    private static function token(string $text, int $i): array
    {
        if (preg_match(self::TOKEN_RE, $text, $m, 0, $i) === 1) {
            return [(string) preg_replace('~\s+~', '', $m[0]), $i + strlen($m[0])];
        }
        $end = $i + (strcspn($text, '&|()', $i) ?: 1);
        // a call of a function of the expression syntax (`contains(github.ref, 'x')`) is one atom, with its arguments
        // (round 29: `\w$` reads the last two bytes at most; the whole text before the call was copied and matched for each call: quadratic)
        $call = ($text[$end] ?? '') === '(' && preg_match('~\w$~', substr($text, max(0, $end - 2), min(2, $end))) === 1;

        $to = $call ? self::callEnd($text, $end) : $end;

        return ['atom:' . trim(substr($text, $i, $to - $i)), $to];
    }
    /** The offset just past the `)` that closes the `(` at `$i` (quoted strings skipped; the end of the text when it is not closed). */
    private static function callEnd(string $text, int $i): int
    {
        $depth = 0;
        for ($length = strlen($text); $i < $length; $i++) {
            $c = $text[$i];
            if ($c === "'") {
                $close = strpos($text, "'", $i + 1);
                $i = $close === false ? $length : $close;
            } elseif ($c === '(' || $c === ')') {
                $depth += $c === '(' ? 1 : -1;
                if ($depth === 0) {
                    return $i + 1;
                }
            }
        }

        return $length;
    }
}
