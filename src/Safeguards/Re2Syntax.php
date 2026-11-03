<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Whether RE2 compiles a pattern (no upstream file; round 26). GitLab compiles every pattern of a configuration with RE2 alone
 * (`Gitlab::UntrustedRegexp`: `RE2::Regexp.new`, no fallback), and CircleCI with RE2/J ("matches uses RE2/J regular expressions"; its language
 * server checks `matches:` and `/…/` filters with Go's `regexp`, "like the compiler"); a pattern RE2 does not compile makes the configuration invalid,
 * and the CI refuses the whole file ({@see CiRe2}, {@see CiRefusal}). The rules follow RE2's syntax page (github.com/google/re2/wiki/Syntax: every row
 * marked NOT SUPPORTED that is not Vim's) and its parser (`re2/parse.cc`: `Parse`, `ParsePerlFlags`, `ParseEscape`, `ParseCharClass`,
 * `MaybeParseRepeat`, `PushRepetition`). Refused:
 *
 * - PCRE's verbs and start-of-pattern items `(*…)`, and any repetition with nothing to repeat (`*a`, `(*`, `|+`): "missing argument to repetition
 *   operator";
 * - a repetition right after another (`a**`, `a{2}{3}`), which covers the possessive `x*+ x++ x?+ x{n}+ x{n,}+ x{n,m}+` (one lazy `?` is part of a
 *   repetition); a count above 1000, `{n,m}` with m < n, and counts nested in one another whose product is above 1000;
 * - a group other than `(…)`, `(?:…)`, `(?P<name>…)`, `(?<name>…)` (a name of ASCII word characters and bytes from 0x80 up, not used before in the
 *   pattern) and the flags `(?imsU-imsU)` /
 *   `(?flags:…)`: lookahead and lookbehind `(?= (?! (?<= (?<!`, atomic `(?>`, conditionals `(?(`, comments `(?#`, branch reset `(?|`, recursion and
 *   subroutine calls `(?R) (?1) (?+1) (?-1) (?&name) (?P>name)`, the named back reference `(?P=name)`, `(?'name'…)`, callouts `(?C`, code `(?{`;
 * - an escape other than `\a \f \n \r \t \v`, an octal `\0`, `\0nn` or `\1`-`\7` with one or two more octal digits, `\xHH` and `\x{…}`, `\d \s \w`
 *   and their complements, a Unicode class `\p`/`\P`, `\b \B \A \z`, `\C` (not RE2/J), `\Q…\E` and an escaped punctuation character: so the back
 *   references `\1`-`\9`, `\g…`, `\k…`, and `\K \Z \G \R \X \h \H \V \e \cK \N{…} \l \u \L \U \E \o`, …;
 * - in a class `[…]`: an escape other than the characters above, `\d \s \w` (and complements) and `\p`/`\P` (so also `\b`); a range that runs
 *   backwards or ends in a class; a `[:name:]` that is not one of RE2's; a missing `]`;
 * - the Unicode classes `Cn`, `LC` and `L&`, and a one-letter class that is not a general category;
 * - an unbalanced `(` or `)`, a `\` at the end, a text that is not UTF-8.
 *
 * Not modelled (round 27, from the review of round 26, which ran real RE2 and RE2/J 1.8; `LOOSE_ENDS.md` items 21 to 23). RE2 may refuse such a
 * pattern, and it is not refused here: a Unicode script name RE2 does not know, the size of the compiled program (RE2's `max_mem`), the depth of
 * nesting, and a capture name with a byte from 0x80 up that is not a word character (RE2 takes word characters only). With `$java`, RE2/J also
 * refuses `[[:]`, a count of 10 or more digits, a literal `{` followed by a repetition (`a{?`) and any capture name outside ASCII. The other way, a
 * pattern is refused here that the engine compiles: a capture name used twice (RE2 takes it; RE2/J does not), an empty `\Q\E` between an item's
 * repetition and another (`a*\Q\E*`: RE2 takes it), and, with `$java`, an escaped character outside ASCII (`\é`: RE2/J takes it).
 */
final class Re2Syntax
{
    /** The largest count of a repetition, alone or as the product of counts nested in one another (`maximum_repeat_count`). */
    private const MAX_COUNT = 1000;
    /** The names of `[[:name:]]` (`posix_groups`). */
    private const POSIX = ['alnum', 'alpha', 'ascii', 'blank', 'cntrl', 'digit', 'graph', 'lower', 'print', 'punct', 'space', 'upper', 'word', 'xdigit'];
    /** The Unicode general categories RE2 knows (`Cn`, `LC` and `L&` are NOT SUPPORTED). */
    private const CATEGORIES = ['C', 'Cc', 'Cf', 'Co', 'Cs', 'L', 'Ll', 'Lm', 'Lo', 'Lt', 'Lu', 'M', 'Mc', 'Me', 'Mn', 'N', 'Nd', 'Nl', 'No', 'P', 'Pc', 'Pd',
        'Pe', 'Pf', 'Pi', 'Po', 'Ps', 'S', 'Sc', 'Sk', 'Sm', 'So', 'Z', 'Zl', 'Zp', 'Zs'];
    /** The escapes of a control character, with the code point each stands for. */
    private const CONTROL = ['a' => 7, 'f' => 12, 'n' => 10, 'r' => 13, 't' => 9, 'v' => 11];
    /** The escapes that are an item of their own outside a class: the empty-width `\b \B \A \z`, `\C`, the Perl classes. */
    private const ITEMS = ['b', 'B', 'A', 'z', 'C', 'd', 'D', 's', 'S', 'w', 'W'];
    private const PERL_CLASSES = ['d', 'D', 's', 'S', 'w', 'W'];
    /** A count `{n}`, `{n,}` or `{n,m}` (`MaybeParseRepeat`, `ParseInteger`: no leading zero, at most nine digits); any other `{` is a character. */
    private const COUNT_RE = '~\G\{(0|[1-9]\d{0,8})(?:(,)(0|[1-9]\d{0,8})?)?\}~';

    private int $i = 0;
    /** What stands last in the current alternative: `none` (a repetition here has no argument), `item`, or `repeat`. */
    private string $last = 'none';
    /** The product of the counts in the last item. */
    private int $factor = 1;
    /** The largest product of counts in the current group so far. */
    private int $most = 1;
    /** @var list<int> for each open group, the largest product of counts of the group around it */
    private array $open = [];
    /** @var array<string, true> the names of the named groups */
    private array $names = [];
    /** Where the last `:]` of the pattern starts (a `[:name:]` needs one). */
    private readonly int|false $lastColon;

    private function __construct(private readonly string $pattern, private readonly bool $java)
    {
        $this->lastColon = strrpos($pattern, ':]');
    }

    /**
     * Whether RE2 refuses to compile a pattern: GitLab's RE2, or with `$java` CircleCI's RE2/J (which has no `\C`, and differs in the ways the class
     * docblock lists as not modelled).
     */
    public static function rejects(string $pattern, bool $java = false): bool
    {
        return preg_match('~~u', $pattern) !== 1 || !(new self($pattern, $java))->parsed();
    }

    private function parsed(): bool
    {
        for ($n = strlen($this->pattern); $this->i < $n;) {
            if (!$this->step($this->pattern[$this->i])) {
                return false;
            }
        }

        return $this->open === [];
    }

    /** Read the item at the position, which starts with `$c`; `false` when RE2 refuses it. */
    private function step(string $c): bool
    {
        return match ($c) {
            '(' => ($this->pattern[$this->i + 1] ?? '') === '?' ? $this->perl() : $this->opened($this->i + 1),
            ')' => $this->close(),
            '|' => $this->alternative(),
            '\\' => $this->escaped(),
            default => $this->operator($c),
        };
    }

    /** A repetition, a count, a class, or a character. */
    private function operator(string $c): bool
    {
        return match ($c) {
            '*', '+', '?' => $this->repeat(1, 0),
            '{' => $this->count(),
            '[' => $this->charClass(),
            default => $this->item($this->i + 1),
        };
    }

    /** One more item that a repetition may follow, ending before `$next`. */
    private function item(int $next): bool
    {
        $this->i = $next;
        $this->last = 'item';
        $this->factor = 1;

        return true;
    }

    /**
     * A repetition of `$length` bytes whose count is `$count` (0: `*`, `+`, `?`): it follows an item, and only an item (RE2: "missing argument to
     * repetition operator" after nothing, a `(` or a `|`; "bad repetition operator" after another repetition).
     */
    private function repeat(int $length, int $count): bool
    {
        if ($this->last !== 'item') {
            return false;
        }
        $this->i += $length;
        if (($this->pattern[$this->i] ?? '') === '?') {
            $this->i++;
        }
        $this->factor *= max(1, $count);
        $this->most = max($this->most, $this->factor);
        $this->last = 'repeat';

        return $this->factor <= self::MAX_COUNT;
    }

    /** `{`: a count, or a character. */
    private function count(): bool
    {
        if (preg_match(self::COUNT_RE, $this->pattern, $m, PREG_UNMATCHED_AS_NULL, $this->i) !== 1) {
            return $this->item($this->i + 1);
        }
        $low = (int) $m[1];
        $high = $m[2] === null ? $low : ($m[3] === null ? -1 : (int) $m[3]);
        if (max($low, $high) > self::MAX_COUNT || ($high !== -1 && $high < $low)) {
            return false;
        }

        return $this->repeat(strlen((string) $m[0]), $high === -1 ? $low : $high);
    }

    /** A group opens before `$next`: what follows is its first alternative. */
    private function opened(int $next): bool
    {
        $this->open[] = $this->most;
        $this->most = 1;
        $this->i = $next;
        $this->last = 'none';

        return true;
    }

    /** `)`: the group is one item, whose counts are the largest of its alternatives. */
    private function close(): bool
    {
        if ($this->open === []) {
            return false;
        }
        $inner = $this->most;
        $this->most = max(array_pop($this->open), $inner);
        $this->item($this->i + 1);
        $this->factor = $inner;

        return true;
    }

    private function alternative(): bool
    {
        $this->i++;
        $this->last = 'none';

        return true;
    }

    /** `(?`: a named group, or flags with or without a group (`ParsePerlFlags`); anything else is refused. */
    private function perl(): bool
    {
        if (preg_match('~\G(?:[=!]|<[=!])~', $this->pattern, $m, 0, $this->i + 2) === 1) {
            return false;
        }
        if (preg_match('~\GP?<~', $this->pattern, $m, 0, $this->i + 2) === 1) {
            return $this->named($this->i + 2 + strlen($m[0]));
        }
        if (preg_match('~\G[imsU]*(?:-[imsU]+)?([:)])~', $this->pattern, $m, 0, $this->i + 2) !== 1) {
            return false;
        }
        $next = $this->i + 2 + strlen($m[0]);
        if ($m[1] === ':') {
            return $this->opened($next);
        }
        $this->i = $next;
        // (flags alone add no item: a repetition after them repeats what stood before, RE2 merges `a*(?i)*` into one)
        $this->last = $this->last === 'none' ? 'none' : 'item';

        return true;
    }

    /** The name of `(?P<name>` or `(?<name>` from `$begin`: ASCII word characters and bytes from 0x80 up, not used before. */
    private function named(int $begin): bool
    {
        $end = strpos($this->pattern, '>', $begin);
        $name = $end === false ? '' : substr($this->pattern, $begin, $end - $begin);
        if ($end === false || preg_match('~^(?:\w|[\x80-\xFF])+$~', $name) !== 1 || isset($this->names[$name])) {
            return false;
        }
        $this->names[$name] = true;

        return $this->opened($end + 1);
    }

    /** `\` outside a class. */
    private function escaped(): bool
    {
        $c = $this->pattern[$this->i + 1] ?? '';
        if (in_array($c, self::ITEMS, true)) {
            return !($c === 'C' && $this->java) && $this->item($this->i + 2);
        }
        if ($c === 'Q') {
            return $this->quoted();
        }
        $next = $c === 'p' || $c === 'P' ? $this->unicode($this->i) : ($this->escape($this->i)[0] ?? 0);

        return $next > 0 && $this->item($next);
    }

    /** `\Q…\E`: literal text up to `\E` or the end; an empty one adds no item. */
    private function quoted(): bool
    {
        $end = strpos($this->pattern, '\E', $this->i + 2);
        $stop = $end === false ? strlen($this->pattern) : $end;
        $next = $end === false ? $stop : $end + 2;
        if ($stop > $this->i + 2) {
            return $this->item($next);
        }
        $this->i = $next;

        return true;
    }

    /**
     * `\` and what follows at `$at` (`ParseEscape`): the position after it and the code point it stands for; `null` when RE2 refuses it.
     *
     * @return array{0: int, 1: int}|null
     */
    private function escape(int $at): ?array
    {
        $c = $this->pattern[$at + 1] ?? '';
        if ($c === '') {
            return null;
        }
        if (ord($c) < 0x80 && preg_match('~[A-Za-z0-9]~', $c) !== 1) {
            return [$at + 2, ord($c)];
        }
        if (isset(self::CONTROL[$c])) {
            return [$at + 2, self::CONTROL[$c]];
        }

        return $c === 'x' ? $this->hex($at + 2) : $this->octal($at + 1);
    }

    /**
     * The digits of an octal escape from `$at`: `0` and up to two more, or `1`-`7` and one or two more (one digit alone is a back reference).
     *
     * @return array{0: int, 1: int}|null
     */
    private function octal(int $at): ?array
    {
        if (preg_match('~\G(?:0[0-7]{0,2}|[1-7][0-7]{1,2})~', $this->pattern, $m, 0, $at) !== 1) {
            return null;
        }

        return [$at + strlen($m[0]), (int) octdec($m[0])];
    }

    /**
     * The digits of `\x` from `$at`: two hex digits, or one or more in braces up to U+10FFFF.
     *
     * @return array{0: int, 1: int}|null
     */
    private function hex(int $at): ?array
    {
        if (preg_match('~\G(?:\{([0-9A-Fa-f]+)\}|([0-9A-Fa-f]{2}))~', $this->pattern, $m, PREG_UNMATCHED_AS_NULL, $at) !== 1) {
            return null;
        }
        $code = hexdec(ltrim((string) ($m[1] ?? $m[2]), '0') ?: '0');

        return $code > 0x10FFFF ? null : [$at + strlen((string) $m[0]), (int) $code];
    }

    /** `\p` or `\P` at `$at` (`ParseUnicodeGroup`): the position after the class, or 0 when RE2 does not know it. */
    private function unicode(int $at): int
    {
        if (preg_match('~\G\\\\[pP](?:\{([^}]*)\}|([\x00-\x7F]|[\xC0-\xFF][\x80-\xBF]*))~', $this->pattern, $m, PREG_UNMATCHED_AS_NULL, $at) !== 1) {
            return 0;
        }
        $name = (string) ($m[1] ?? $m[2]);
        $name = str_starts_with($name, '^') ? substr($name, 1) : $name;
        // (a name like a general category is one of them; any other is taken for a script, which is not checked)
        $known = preg_match('~^(?:.|[CLMNPSZ].)$~', $name) === 1 ? in_array($name, self::CATEGORIES, true) : preg_match('~^[A-Z][A-Za-z]*(?:_[A-Z][A-Za-z]*)*$~', $name) === 1;

        return $known ? $at + strlen((string) $m[0]) : 0;
    }

    /** `[…]` (`ParseCharClass`): a `]` right after `[` or `[^` is a member. */
    private function charClass(): bool
    {
        $at = $this->i + 1 + (($this->pattern[$this->i + 1] ?? '') === '^' ? 1 : 0);
        $n = strlen($this->pattern);
        for ($first = true; $at >= 0 && $at < $n && ($this->pattern[$at] !== ']' || $first); $first = false) {
            $at = $this->member($at);
        }

        return $at >= 0 && $at < $n && $this->item($at + 1);
    }

    /** One member of a class at `$at`: `[:name:]`, a `\p` class, a Perl class, a character or a range; the position after it, or -1. */
    private function member(int $at): int
    {
        $c = $this->pattern[$at];
        $next = $c === '[' ? $this->posix($at) : null;
        if ($next !== null) {
            return $next;
        }
        $after = $this->pattern[$at + 1] ?? '';
        if ($c === '\\' && ($after === 'p' || $after === 'P')) {
            return $this->unicode($at) ?: -1;
        }

        return $c === '\\' && in_array($after, self::PERL_CLASSES, true) ? $at + 2 : $this->range($at);
    }

    /** `[:name:]` at `$at` (`MaybeParseCCName`): the position after it, or -1 when RE2 does not know the name; `null` when no `:]` follows (a `[`). */
    private function posix(int $at): ?int
    {
        if (($this->pattern[$at + 1] ?? '') !== ':' || $this->lastColon === false || $this->lastColon < $at + 2) {
            return null;
        }
        $end = (int) strpos($this->pattern, ':]', $at + 2);
        $name = substr($this->pattern, $at + 2, min($end - $at - 2, 8));

        return $end - $at - 2 <= 8 && in_array(str_starts_with($name, '^') ? substr($name, 1) : $name, self::POSIX, true) ? $end + 2 : -1;
    }

    /** A character or a range `a-z` at `$at` (`ParseCCRange`; a `-` before `]` is a character): the position after it, or -1. */
    private function range(int $at): int
    {
        $low = $this->character($at);
        if ($low === null) {
            return -1;
        }
        if (($this->pattern[$low[0]] ?? '') !== '-' || ($this->pattern[$low[0] + 1] ?? ']') === ']') {
            return $low[0];
        }
        $high = $this->character($low[0] + 1);

        return $high === null || $high[1] < $low[1] ? -1 : $high[0];
    }

    /**
     * One character of a class at `$at`: an escape or a character of UTF-8; the position after it and its code point.
     *
     * @return array{0: int, 1: int}|null
     */
    private function character(int $at): ?array
    {
        if (!isset($this->pattern[$at])) {
            return null;
        }
        if ($this->pattern[$at] === '\\') {
            return $this->escape($at);
        }
        $byte = ord($this->pattern[$at]);
        $length = $byte < 0x80 ? 1 : ($byte < 0xE0 ? 2 : ($byte < 0xF0 ? 3 : 4));

        return [$at + $length, (int) mb_ord(substr($this->pattern, $at, $length), 'UTF-8')];
    }
}
