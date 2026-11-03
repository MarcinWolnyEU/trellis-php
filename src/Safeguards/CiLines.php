<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * From physical lines to one logical command (no upstream file; see {@see CiCommands}): a trailing `\` joins the next line, and a
 * line that leaves a quote, a command substitution (`$(`, `<(`, `>(`) or a backtick open joins the lines after it (newlines kept) until
 * it closes, at most {@see self::MAX_QUOTE_LINES} lines; if it does not close the lines are left alone. The work is linear in the bytes
 * charged to the {@see CiBudget}: the parts are appended to a list and joined once, and the quote state is carried from
 * chunk to chunk with `strcspn` jumps, never recomputed over the joined text.
 *
 * The quote state is `{quote, skip, ended, prev, depth, tick}`: the open quote (or `null`), whether the next character is escaped, whether
 * a `#` comment ended the scan, the last character read (a `#` starts a comment only after whitespace), the depth of the command
 * substitutions open outside quotes (their parentheses are counted, a subshell inside one too) and whether a backtick is open.
 */
final class CiLines
{
    /** The head of an arm of a `case` (`x)`, `a|b)`, after `in` or `;;` or at the start of a line): its `)` closes nothing. */
    private const ARM_HEAD_RE = '~(?:^|\n|\bin\s|;;)\s*(?!(?:fi|done|esac|else|then|do)$)[^\s()|;&]+(?:\|[^\s()|;&]+)*$~';
    /** The longest run of lines joined to close an open quote. */
    public const MAX_QUOTE_LINES = 100;
    /** The quote state of the empty text. */
    public const START = ['quote' => null, 'skip' => false, 'ended' => false, 'prev' => '', 'depth' => 0, 'tick' => false];

    /** The bytes {@see self::advance()} has scanned (a work counter the tests read: it must stay within a constant times the bytes charged). */
    private static int $scanned = 0;

    /** The bytes the quote scan has read since the last call with `$reset`. */
    public static function scanned(bool $reset = false): int
    {
        $count = self::$scanned;
        if ($reset) {
            self::$scanned = 0;
        }

        return $count;
    }

    /**
     * The logical command that starts with `$first` at line `$i`; `$i` becomes the index of its last physical line.
     *
     * @param list<string> $lines
     */
    public static function join(array $lines, int &$i, string $first, ?CiBudget $budget, bool &$unread = false): string
    {
        $count = count($lines);
        $parts = [];
        $state = self::START;
        $line = $first;
        $fresh = true;
        while (true) {
            $continues = $i + 1 < $count && self::joins($line, $state, $fresh);
            $state = $fresh ? self::add($parts, $line, $continues, $state) : self::endContinuation($parts, $continues, $state);
            if ($i + 1 >= $count) {
                break;
            }
            if ($continues) {
                $between = self::between($line, $lines[$i + 1], $unread);
                $line = trim($lines[++$i]);
                $budget?->bytes(strlen($line) + 1);
                $parts[] = $between;
                $state = self::advance($between, $state);
                $fresh = true;
                continue;
            }
            $closed = self::isOpen($state) ? self::closeQuote($lines, $i, $parts, $state, $budget) : null;
            if ($closed === null) {
                break;
            }
            [$i, $line, $state] = $closed;
            $fresh = false;
        }

        // a quote or a substitution that the cap or the end of the value left open: what follows is not read as it was written
        $unread = $unread || self::isOpen($state);

        return implode('', $parts);
    }

    /**
     * What stands between a line that ends in a continuation backslash and the next: a blank, or nothing. The shell removes the backslash and the line
     * break and nothing else: with no blank on either side the two lines are one word (`vendor/bin/php\` then `stan`); round 23: such a value is glued, and
     * is not read as it was written (`$unread`).
     */
    private static function between(string $line, string $next, bool &$unread): string
    {
        if (preg_match('~(?:^|\s)\\\\$~', $line) === 1 || preg_match('~^\S~', $next) !== 1) {
            return ' ';
        }
        $unread = true;

        return '';
    }

    /**
     * Append a line, without its continuation backslash, and read it.
     *
     * @param list<string> $parts
     * @param array{quote: string|null, skip: bool, ended: bool, prev: string, depth: int, tick: bool} $state
     * @return array{quote: string|null, skip: bool, ended: bool, prev: string, depth: int, tick: bool}
     */
    private static function add(array &$parts, string $line, bool $continues, array $state): array
    {
        $body = $continues ? substr($line, 0, -1) : $line;
        $parts[] = $body;
        if ($continues) {
            self::rtrimParts($parts);
        }

        return self::advance($body, $state);
    }

    /**
     * The last line joined by a quote ends in a backslash: it continues, and the backslash escapes nothing.
     *
     * @param list<string> $parts
     * @param array{quote: string|null, skip: bool, ended: bool, prev: string, depth: int, tick: bool} $state
     * @return array{quote: string|null, skip: bool, ended: bool, prev: string, depth: int, tick: bool}
     */
    private static function endContinuation(array &$parts, bool $continues, array $state): array
    {
        if ($continues) {
            $parts[] = substr((string) array_pop($parts), 0, -1);
            self::rtrimParts($parts);
            $state['skip'] = false;
        }

        return $state;
    }

    /**
     * Join the lines after `$i`, one `"\n"` apart, until the open quote of `$state` closes; `null` (and `$parts` as it was) when it does not.
     *
     * @param list<string> $lines
     * @param list<string> $parts
     * @param array{quote: string|null, skip: bool, ended: bool, prev: string, depth: int, tick: bool} $state
     * @return array{0: int, 1: string, 2: array{quote: string|null, skip: bool, ended: bool, prev: string, depth: int, tick: bool}}|null the index of the last line joined, that line, the state after it
     */
    private static function closeQuote(array $lines, int $i, array &$parts, array $state, ?CiBudget $budget): ?array
    {
        $mark = count($parts);
        for ($j = $i + 1; $j < count($lines) && $j <= $i + self::MAX_QUOTE_LINES; $j++) {
            $line = trim($lines[$j]);
            $budget?->bytes(strlen($line) + 1);
            $parts[] = "\n" . $line;
            $state = self::advance("\n" . $line, $state);
            if (!self::isOpen($state)) {
                return [$j, $line, $state];
            }
        }
        array_splice($parts, $mark);

        return null;
    }

    /**
     * The parts as if joined and right-trimmed: a part that trims to nothing is dropped and the one before it trimmed in turn.
     *
     * @param list<string> $parts
     */
    private static function rtrimParts(array &$parts): void
    {
        while ($parts !== []) {
            $last = array_key_last($parts);
            $parts[$last] = rtrim($parts[$last]);
            if ($parts[$last] !== '') {
                return;
            }
            array_pop($parts);
        }
    }

    /**
     * Whether a quote, a command substitution or a backtick is open.
     *
     * @param array{quote: string|null, skip: bool, ended: bool, prev: string, depth: int, tick: bool} $state
     */
    private static function isOpen(array $state): bool
    {
        return $state['quote'] !== null || $state['depth'] > 0 || $state['tick'];
    }

    /**
     * Whether the line continues onto the next: it ends in a backslash that escapes the line break, and the backslash is not in a comment.
     *
     * @param array{quote: string|null, skip: bool, ended: bool, prev: string, depth: int, tick: bool} $state the state before the line when it is `$fresh`, after it otherwise
     */
    private static function joins(string $line, array $state, bool $fresh): bool
    {
        return self::continues($line) && !self::inComment($line, $state, $fresh);
    }

    /**
     * Whether the end of the line is in a `#` comment: a comment never continues onto the next line, whatever it ends in (`echo x # \`).
     *
     * @param array{quote: string|null, skip: bool, ended: bool, prev: string, depth: int, tick: bool} $state the state before the line when it is `$fresh`, after it otherwise
     */
    private static function inComment(string $line, array $state, bool $fresh): bool
    {
        return str_contains($line, '#') && ($fresh ? self::advance($line, $state) : $state)['ended'];
    }

    /** True when `$line` ends in a backslash that is not itself escaped: the next line continues it. */
    private static function continues(string $line): bool
    {
        return str_ends_with($line, '\\') && !str_ends_with($line, '\\\\');
    }

    /**
     * The quote state after `$chunk` is appended to the text that led to `$state`: the same reading as {@see CiHeredocs}
     * (a backslash escapes the next character outside quotes and in double quotes, a `#` after whitespace outside quotes ends the
     * scan), taken one chunk at a time.
     *
     * @param array{quote: string|null, skip: bool, ended: bool, prev: string, depth: int, tick: bool} $state
     * @return array{quote: string|null, skip: bool, ended: bool, prev: string, depth: int, tick: bool}
     */
    public static function advance(string $chunk, array $state): array
    {
        $length = strlen($chunk);
        self::$scanned += $length;
        $i = 0;
        // a `#` comment ends at the newline: a substitution or a quote that is still open goes on
        if ($length > 0 && $chunk[0] === "\n") {
            $state['ended'] = false;
        }
        while ($i < $length && !$state['ended']) {
            if ($state['skip']) {
                $state['skip'] = false;
                $i++;
            } elseif ($state['quote'] !== null) {
                $i = self::inQuote($chunk, $i, $state);
            } else {
                $i = self::outside($chunk, $i, $state);
            }
        }
        if ($length > 0) {
            $state['prev'] = $chunk[$length - 1];
        }

        return $state;
    }

    /**
     * Read inside a quote from `$i`: to its end, or past the closing quote (or the backslash that escapes in double quotes).
     *
     * @param array{quote: string|null, skip: bool, ended: bool, prev: string, depth: int, tick: bool} $state
     */
    private static function inQuote(string $chunk, int $i, array &$state): int
    {
        $i += strcspn($chunk, $state['quote'] === '"' ? '"\\' : "'", $i);
        if ($i >= strlen($chunk)) {
            return $i;
        }
        if ($chunk[$i] === '\\') {
            $state['skip'] = true;
        } else {
            $state['quote'] = null;
        }

        return $i + 1;
    }

    /**
     * A backtick, or a parenthesis that opens or closes a command substitution: `$(`, `<(`, `>(` and the `(` of an array assignment (`a=(`, `a+=(`) open one; a plain `(` counts only inside one.
     *
     * @param array{quote: string|null, skip: bool, ended: bool, prev: string, depth: int, tick: bool} $state
     */
    private static function substitution(string $c, string $before, array &$state, string $head): void
    {
        if ($c === '`') {
            $state['tick'] = !$state['tick'];
        } elseif ($c === '(') {
            $state['depth'] += self::opensGroup($state['depth'], $before) ? 1 : 0;
        } elseif ($c === ')' && !($state['depth'] > 0 && preg_match(self::ARM_HEAD_RE, $head) === 1)) {
            $state['depth'] = max(0, $state['depth'] - 1);
        }
    }

    /** Whether a `(` after `$before` opens a substitution or an array: inside one, or after `$`, `<`, `>` or `=`. */
    private static function opensGroup(int $depth, string $before): bool
    {
        return $depth > 0 || ($before !== '' && str_contains('$<>=', $before));
    }

    /**
     * Read outside quotes from `$i`: to the next quote, backslash, `#`, backtick or parenthesis, and what that character does.
     *
     * @param array{quote: string|null, skip: bool, ended: bool, prev: string, depth: int, tick: bool} $state
     */
    private static function outside(string $chunk, int $i, array &$state): int
    {
        $i += strcspn($chunk, "\"'\\#$<>()`", $i);
        if ($i >= strlen($chunk)) {
            return $i;
        }
        $c = $chunk[$i];
        $before = $i > 0 ? $chunk[$i - 1] : $state['prev'];
        if ($c === '#') {
            $state['ended'] = $before === '' || ctype_space($before);
        } elseif ($c === '\\') {
            $state['skip'] = true;
        } elseif ($c === '"' || $c === "'") {
            $state['quote'] = $c;
        } else {
            self::substitution($c, $before, $state, substr($chunk, max(0, $i - 120), min($i, 120)));
        }

        return $i + 1;
    }
}
