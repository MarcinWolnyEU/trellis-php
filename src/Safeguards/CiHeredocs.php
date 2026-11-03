<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Where the body of a heredoc ends (no upstream file; {@see CiCommands::logical()} drops the body, the lines between the line that opens
 * a heredoc and its terminator, because they are data and no command). Read the way bash reads them:
 *
 * - every `<<` outside quotes that is neither a here-string (`<<<`) nor CircleCI's `<< parameters.x >>` opens one, and a line can
 *   open several (`cat <<A <<B`): the bodies follow one after the other, in the order of the openers;
 * - the delimiter is a shell word with its quoting removed (`EOF`, `'EOF'`, `"EOF"`, `\EOF`, `E\OF`, `-EOF` after `<<-`);
 * - the terminator is a line that is **exactly** the delimiter. `<<-` strips leading tabs from the line first, and nothing else:
 *   a terminator with a space in front of it or after it, or with spaces in place of tabs, does not end the body;
 * - a body that is not ended before the last line of the value runs to it (bash ends it there too), and an opener whose delimiter is
 *   not a word is read the same way, so whatever follows it is never read as a command.
 *
 * Linear: each line after the opener is compared once, and the next heredoc of the line goes on from the line the last one ended at.
 */
final class CiHeredocs
{
    /**
     * The index of the last line of the heredocs opened by `$text`, the logical command that ends at line `$i` (just `$i` when it opens none).
     *
     * @param list<string> $lines
     */
    public static function end(string $text, array $lines, int $i): int
    {
        if (!str_contains($text, '<<')) {
            return $i;
        }
        $last = $i;
        foreach (self::scan($text)[0] as $at) {
            if ($text[$at] !== '<' || !self::opens($text, $at)) {
                continue;
            }
            $delimiter = self::delimiterAt($text, $at + 2);
            if ($delimiter === null) {
                return count($lines) - 1;
            }
            $last = self::terminator($lines, $last, $delimiter[0], $delimiter[1]);
        }

        return $last;
    }

    /** Whether `$text` opens a heredoc, as {@see self::end()} reads it: a shift in an arithmetic expansion, a here-string and a `<<` in quotes open none. */
    public static function opensIn(string $text): bool
    {
        foreach (str_contains($text, '<<') ? self::scan($text)[0] : [] as $at) {
            if ($text[$at] === '<' && self::opens($text, $at)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The index of the line that ends a body that starts after line `$from`, or the last line.
     *
     * @param list<string> $lines
     */
    private static function terminator(array $lines, int $from, string $delimiter, bool $tabs): int
    {
        for ($j = $from + 1, $count = count($lines); $j < $count; $j++) {
            if (($tabs ? ltrim($lines[$j], "\t") : $lines[$j]) === $delimiter) {
                return $j;
            }
        }

        return count($lines) - 1;
    }

    /** `<<` at `$i` that is neither a here-string (`<<<`) nor CircleCI's `<< name.x >>`. */
    private static function opens(string $text, int $i): bool
    {
        return substr($text, $i, 2) === '<<' && ($text[$i + 2] ?? '') !== '<' && ($text[$i - 1] ?? '') !== '<'
            && preg_match('~\G<<\s*[\w.-]+\s*>>~', $text, $m, 0, $i) !== 1;
    }

    /**
     * The delimiter after a `<<` (offset `$at`) with its quoting removed, and whether the opener was `<<-`; `null` when there is no word.
     *
     * @return array{0: string, 1: bool}|null
     */
    private static function delimiterAt(string $text, int $at): ?array
    {
        $tabs = ($text[$at] ?? '') === '-';
        $p = $at + ($tabs ? 1 : 0);
        $p += strspn($text, " \t", $p);
        $word = '';
        while ($p < strlen($text) && strpbrk($text[$p], " \t\n;&|<>()") === false) {
            $word .= self::piece($text, $p);
        }

        return $word === '' ? null : [$word, $tabs];
    }

    /** One piece of the delimiter word at `$p` with its quoting removed (a character, an escaped character or a quoted run); moves `$p` past it. */
    private static function piece(string $text, int &$p): string
    {
        $c = $text[$p];
        if ($c === chr(92)) {
            $p += 2;

            return $text[$p - 1] ?? '';
        }
        if ($c !== "'" && $c !== '"') {
            $p++;

            return $c;
        }
        $close = strpos($text, $c, $p + 1);
        $close = $close === false ? strlen($text) : $close;
        $run = substr($text, $p + 1, $close - $p - 1);
        $p = $close + 1;

        return $run;
    }
    /**
     * Walk `$text` the way a shell reads quotes, escapes and `#` comments.
     *
     * @return array{0: list<int>, 1: bool} the offsets of the characters outside quotes and comments, and whether a quote is open at the end
     */
    private static function scan(string $text): array
    {
        $outside = [];
        $quote = null;
        for ($i = 0, $length = strlen($text); $i < $length; $i++) {
            $c = $text[$i];
            if ($quote !== null) {
                [$i, $quote] = self::insideQuote($text, $i, $quote);
            } elseif ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '\\') {
                $i++;
            } elseif (self::startsComment($text, $i)) {
                break;
            } elseif (($end = self::arithmeticEnd($text, $i)) !== null) {
                // `$((1<<30))` and `(( x = 1 << 3 ))`: a shift is arithmetic, not a heredoc
                $i = $end;
            } else {
                $outside[] = $i;
            }
        }

        return [$outside, $quote !== null];
    }

    /**
     * The scan state after the character at `$i` inside `$quote`: a backslash escapes in double quotes, the quote closes.
     *
     * @return array{0: int, 1: string|null}
     */
    private static function insideQuote(string $text, int $i, string $quote): array
    {
        if ($text[$i] === '\\' && $quote === '"') {
            return [$i + 1, $quote];
        }

        return [$i, $text[$i] === $quote ? null : $quote];
    }

    /**
     * The offset of the last `)` of an arithmetic expansion `$(( … ))` or an arithmetic command `(( … ))` that opens at `$i`, or `null`.
     * The parentheses are counted, so a `$(( ($a) << 2 ))` ends where it does.
     */
    private static function arithmeticEnd(string $text, int $i): ?int
    {
        if (substr($text, $i, 2) === '$[') {
            return self::bracketEnd($text, $i + 1);
        }
        $open = self::arithmeticStart($text, $i);
        if ($open === null) {
            return null;
        }
        for ($j = $open, $depth = 0, $length = strlen($text); $j < $length; $j++) {
            $depth += ['(' => 1, ')' => -1][$text[$j]] ?? 0;
            if ($depth === 0) {
                return $j;
            }
        }

        return $length - 1;
    }

    /** The offset of the `]` that closes the `[` of an old-style arithmetic expansion `$[ … ]` at `$i` (`$[1<<30]`), or the last offset of the text. */
    private static function bracketEnd(string $text, int $i): int
    {
        for ($j = $i, $depth = 0, $length = strlen($text); $j < $length; $j++) {
            $depth += ['[' => 1, ']' => -1][$text[$j]] ?? 0;
            if ($depth === 0) {
                return $j;
            }
        }

        return $length - 1;
    }

    /** The offset of the first parenthesis of the arithmetic that opens at `$i` (`$((`, or `((` at the start of a command), or `null`. */
    private static function arithmeticStart(string $text, int $i): ?int
    {
        if (substr($text, $i, 3) === '$((') {
            return $i + 1;
        }
        $command = substr($text, $i, 2) === '((' && ($i === 0 || strpbrk($text[$i - 1], " \t;&|(") !== false);

        return $command ? $i : null;
    }
    /** A `#` at the start of a word begins a comment. */
    private static function startsComment(string $text, int $i): bool
    {
        return $text[$i] === '#' && ($i === 0 || ctype_space($text[$i - 1]));
    }
}
