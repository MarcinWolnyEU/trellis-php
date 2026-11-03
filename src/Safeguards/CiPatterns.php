<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The regular expressions of a CI condition (no upstream file; round 24). Round 23 matched a pattern only when it was made of plain characters, and every
 * other one could "match or not": `$MODE =~ /^f[u]ll$/` under `MODE: skip` was a rule that may match. A pattern is read here in a subset that RE2 (GitLab,
 * CircleCI), Ruby (Travis) and PCRE (Semaphore, and this code) read the same way over a text of ASCII without a line break or a vertical tab: characters, escaped punctuation, `\d \w
 * \s` and their complements, `.`, a bracket class of characters, ranges, those classes and escaped punctuation, groups `( )` and `(?: )`, alternatives,
 * the quantifiers `* + ? {n} {n,} {n,m}` (also lazy) after an item, and the anchors `^ $ \b`; the flag `i`. Anything else (a lookaround, a back
 * reference, a named or a POSIX class, an inline flag; round 26: PCRE's verbs `(*…)`, a possessive or a second quantifier, a byte outside printable
 * ASCII, a pattern RE2 does not compile, {@see Re2Syntax}) is **not read**: {@see self::compile()} gives `null`, and the condition that holds it is not
 * evaluated at all, for every CI. Where the dialects part, the text decides: RE2's `$` is the end of the text, PCRE's `$` is also before a final line
 * break, Ruby's `^` and `$` are line anchors, RE2's `\s` has no vertical tab, and RE2 and Ruby read UTF-8 where PCRE reads bytes. So a text with a line
 * break, a vertical tab or a byte outside ASCII is not matched at all ({@see CiRegex}: `null`), and the subset is read alike on every text it is run over.
 *
 * A pattern over a value the environment decides has to be shown to match some value: {@see self::samples()} writes a few texts out of the pattern (one
 * for each of its first alternatives, with the fewest repetitions and with one more) and keeps the ones that PCRE says match. They are the values the
 * variable takes in the worlds of {@see CiConditions}, beside the literals it is compared with. A text longer than {@see CiRegex::MAX_SUBJECT} is never
 * run, and (round 27) it is not written either: it is kept as its length, which is counted before anything is built ({@see self::joined()}), and a
 * pattern whose sample is that long is not read. Round 24 wrote every text out: the "one more" sample doubles at each level of `((a+)+)+…`, and a
 * 179-byte `.gitlab-ci.yml` that nests 26 of them needed 2^26 bytes for one text.
 */
final class CiPatterns
{
    /** The longest pattern read. */
    private const MAX_BYTES = 256;
    /**
     * One token, with a quantifier only in the token of the item it repeats (round 26): a quantifier after nothing, after `(` or `|`, after an anchor
     * or after another quantifier (but the one lazy `?` of a quantifier) is no token, so PCRE's verbs `(*…)` and its possessive `x*+ x++ x?+ x{n}+` are
     * outside the subset. A count has no leading zero (RE2 reads `{01}` as text); a class holds characters, ranges, `\d \w \s` (and complements) and
     * escaped punctuation, and no `&&` (Ruby's intersection).
     */
    private const TOKEN_RE = '~\G(?:(?:(?<lit>[^\\\\\[\](){}*+?.|^$])|\\\\(?<esc>[dwsDWS])|\\\\(?<quoted>[^\w\s])|(?<any>\.)'
        . '|(?<class>\[\^?(?:\\\\[dwsDWS]|\\\\[^\w\s]|[^\]\\\\\[&]|&(?!&))+\])|(?<close>\)))(?<quant>(?:[*+?]|\{(?:0|[1-9]\d?)(?:,(?:0|[1-9]\d?)?)?\})\??)?'
        . '|(?<open>\((?:\?:)?)(?!\?)|(?<alt>\|)|(?<anchor>[\^$]|\\\\b))~';
    private const ESCAPES = ['d' => '1', 'w' => 'a', 's' => ' ', 'D' => 'a', 'W' => '-', 'S' => 'a'];
    /** The characters a bracket class is tried with. */
    private const CANDIDATES = 'a1x-_./ Az0:';
    /** How many alternatives of a pattern get a sample of their own. */
    private const MAX_ALTERNATIVES = 3;

    /** @var list<array{0: string, 1: string}> the tokens of the pattern: a kind and its text */
    private array $tokens = [];
    private int $p = 0;
    /** Whether a run of a bracket class was not finished ({@see CiRegex}). */
    private bool $failed = false;

    private function __construct(private readonly int $choice, private readonly bool $more) {}

    /**
     * The pattern as PCRE reads it, or `null` when it is outside the subset that is read.
     *
     * @param string $flags the flags after the closing `/`: none, or `i`
     */
    public static function compile(string $pattern, string $flags = ''): ?string
    {
        // (round 28: once for the inspection, `CiRegex::remembered()`; round 29: a pattern over the length that is compiled is not made a key first)
        return strlen($pattern) > self::MAX_BYTES ? null : CiRegex::remembered("p{$flags}\0" . $pattern, static fn(): ?string => self::compiled($pattern, $flags));
    }

    /** {@see self::compile()}, worked out. */
    private static function compiled(string $pattern, string $flags): ?string
    {
        if (strlen($pattern) > self::MAX_BYTES || !in_array($flags, ['', 'i'], true) || self::tokens($pattern) === null || Re2Syntax::rejects($pattern)) {
            return null;
        }
        $compiled = '~' . str_replace('~', '\~', $pattern) . '~' . $flags;

        return CiRegex::compiles($compiled) ? $compiled : null;
    }

    /**
     * The pattern compiled to match `$prefix` followed by a text the pattern matches whole, or `null` when it is outside the subset that is read. A `^` of
     * the pattern is the start of the text (round 24: `~^s:(?:^main$)$~` matched nothing, and a CircleCI `matches` with an anchor was never true).
     *
     * @param string $prefix plain characters, no character of a pattern
     */
    public static function prefixed(string $pattern, string $prefix): ?string
    {
        if (self::compile($pattern) === null) {
            return null;
        }
        $body = '';
        for ($i = 0; $i < strlen($pattern) && preg_match(self::TOKEN_RE, $pattern, $m, PREG_UNMATCHED_AS_NULL, $i) === 1; $i += strlen($m[0])) {
            $body .= ($m['anchor'] ?? null) === '^' ? "(?<=^{$prefix})" : $m[0];
        }

        return '~^' . $prefix . '(?:' . str_replace('~', '\~', $body) . ')$~';
    }

    /**
     * A few texts the compiled pattern matches, written out of the pattern itself; none when it cannot be shown to match anything; `null` when a run of
     * the pattern was not finished ({@see CiRegex}: round 25, the pattern is then not read).
     *
     * @return list<string>|null
     */
    public static function samples(string $pattern, string $compiled): ?array
    {
        // (round 28: once for the inspection; the ledger's runs make the samples, and a later call would only find them in its memo)
        return CiRegex::within(null, static fn(): ?array => CiRegex::remembered("s\0" . $compiled . "\0" . $pattern, static fn(): ?array => self::written($pattern, $compiled)));
    }

    /** @return list<string>|null */
    private static function written(string $pattern, string $compiled): ?array
    {
        $tokens = self::tokens($pattern) ?? [];
        $found = [];
        foreach ([[0, false], [1, false], [2, false], [0, true]] as [$choice, $more]) {
            $reader = new self($choice, $more);
            $reader->tokens = $tokens;
            $text = $reader->alternatives();
            if ($reader->failed) {
                return null;
            }
            if ($text === null || $reader->p !== count($tokens)) {
                continue;
            }
            if (is_int($text)) {
                // (round 27: a text too long to run is not known to match; the ledger counts it as the run it was before)
                CiRegex::overlong($compiled, $text);

                return null;
            }
            // (round 24: a text that goes on after the written one, which an unanchored pattern matches as well: `/^a/` is no `== "a"`)
            foreach ([$text, $text . '~'] as $sample) {
                $matched = CiRegex::matches($compiled, $sample);
                if ($matched === null) {
                    return null;
                }
                if (!$matched) {
                    break;
                }
                $found[$sample] = true;
            }
        }

        return array_map(strval(...), array_keys($found));
    }

    /**
     * Whether some name passes a filter of names (the `branches:` of a Travis file, the `filters:` of a CircleCI job): it is one of `$only` (`null`: any
     * name is) and none of `$ignore`. An entry is a name, or a pattern in slashes, which matches the whole name with `$whole` (CircleCI) or a part of it
     * (Travis). `null` when an entry is not read.
     */
    public static function someName(mixed $only, mixed $ignore, bool $whole): ?bool
    {
        return CiRegex::within(null, static fn(): ?bool => self::someNameIn($only, $ignore, $whole));
    }

    private static function someNameIn(mixed $only, mixed $ignore, bool $whole): ?bool
    {
        $accepted = $only === null ? [['', ['zz-fresh', 'main', '0', 'Q_q']]] : self::filters($only, $whole);
        $refused = self::filters($ignore, $whole);
        if ($accepted === null || $refused === null) {
            return null;
        }
        $unknown = false;
        // (round 27: each name once, against each pattern once; with the same entry 8,000 times on each side a name was asked 64 million times)
        $patterns = array_unique(array_column($refused, 0));
        foreach (array_unique(array_merge(...array_column($accepted, 1))) as $name) {
            // (round 28: each name against each pattern, for each filter that is read, charged to the work meter before)
            CiRegex::work(count($patterns));
            $passes = self::passes((string) $name, $patterns);
            if ($passes === true) {
                return true;
            }
            $unknown = $unknown || $passes === null;
        }

        return $unknown ? null : false;
    }

    /**
     * The entries of a filter, each as the pattern it is and a few names it lets through; `null` when one is not read.
     *
     * @return list<array{0: string, 1: list<string>}>|null
     */
    private static function filters(mixed $value, bool $whole): ?array
    {
        $filters = [];
        // (round 29: each entry once for the call, its bytes charged to the work meter first: an alias of a long entry, 2,000 times, was quoted and kept
        // for each, a fatal at 128M; a filter is read again for each job that has it)
        $read = [];
        foreach (is_array($value) ? $value : [$value] as $entry) {
            $filter = is_scalar($entry) ? ($read[(string) $entry] ??= self::filter((string) $entry, $whole)) : null;
            if ($filter === null) {
                return null;
            }
            $filters[] = $filter;
        }

        return $filters;
    }

    /**
     * One entry of a filter, as the pattern it is and a few names it lets through; `null` when it is not read. Its bytes are charged first.
     *
     * @return array{0: string, 1: list<string>}|null
     */
    private static function filter(string $entry, bool $whole): ?array
    {
        CiRegex::bytes(strlen($entry));
        $inner = preg_match('~^/(.*)/$~s', $entry, $m) === 1 ? ($whole ? '^(?:' . $m[1] . ')$' : $m[1]) : null;
        $compiled = $inner === null ? '~^' . preg_quote($entry, '~') . '$~' : self::compile($inner);
        $names = $compiled === null ? null : ($inner === null ? [$entry] : self::samples($inner, $compiled));

        return $compiled === null || $names === null ? null : [$compiled, $names];
    }

    /**
     * Whether a name matches none of the compiled patterns; `null` when a run of one was not finished.
     *
     * @param array<string> $refused
     */
    private static function passes(string $name, array $refused): ?bool
    {
        foreach ($refused as $compiled) {
            $matched = CiRegex::matches($compiled, $name);
            if ($matched !== false) {
                return $matched === null ? null : false;
            }
        }

        return true;
    }

    /**
     * The tokens of a pattern, or `null` when a part of it is not one.
     *
     * @return list<array{0: string, 1: string}>|null
     */
    private static function tokens(string $pattern): ?array
    {
        $tokens = [];
        for ($i = 0, $n = strlen($pattern); $i < $n; $i += strlen($m[0])) {
            if (preg_match(self::TOKEN_RE, $pattern, $m, PREG_UNMATCHED_AS_NULL, $i) !== 1) {
                return null;
            }
            foreach (['lit', 'esc', 'quoted', 'any', 'class', 'open', 'close', 'alt', 'quant', 'anchor'] as $kind) {
                if (isset($m[$kind])) {
                    $tokens[] = [$kind, $m[$kind]];
                }
            }
        }

        return $tokens;
    }

    /** The text of one of the alternatives that stand here (the one the reader is asked for, or the last), up to a `)` or the end; a long one as its length. */
    private function alternatives(): string|int|null
    {
        $texts = [$this->sequence()];
        while (($this->tokens[$this->p][0] ?? '') === 'alt') {
            $this->p++;
            $texts[] = $this->sequence();
        }
        $texts = array_slice($texts, 0, self::MAX_ALTERNATIVES);

        return in_array(null, $texts, true) ? null : $texts[min($this->choice, count($texts) - 1)];
    }

    /** The text of the items up to a `|`, a `)` or the end; a long one as its length. */
    private function sequence(): string|int|null
    {
        $text = '';
        while (!in_array($this->tokens[$this->p][0] ?? 'close', ['close', 'alt'], true)) {
            $atom = $this->atom();
            if ($atom === null) {
                return null;
            }
            $text = self::joined($text, $atom, $this->repeats());
        }

        return $text;
    }

    /**
     * `$text` followed by `$atom` written `$times` times, or (round 27) the length of that text when it is longer than {@see CiRegex::MAX_SUBJECT}: the
     * length is counted before the text is built, and stops one past {@see CiRegex::MAX_BYTES} (a run that long was never made). A text that is a
     * length stays one.
     */
    private static function joined(string|int $text, string|int $atom, int $times): string|int
    {
        if ($times === 0) {
            return $text;
        }
        $length = min(CiRegex::MAX_BYTES + 1, (is_int($text) ? $text : strlen($text)) + (is_int($atom) ? $atom : strlen($atom)) * $times);

        return is_string($text) && is_string($atom) && $length <= CiRegex::MAX_SUBJECT ? $text . str_repeat($atom, $times) : $length;
    }

    /** The text of one item: a character, a class, a group (a long one as its length); `''` for an anchor. */
    private function atom(): string|int|null
    {
        [$kind, $text] = $this->tokens[$this->p++];
        if ($kind === 'open') {
            $inner = $this->alternatives();

            return ($this->tokens[$this->p++][0] ?? '') === 'close' ? $inner : null;
        }

        return match ($kind) {
            'lit', 'quoted' => $text,
            'esc' => self::ESCAPES[$text],
            'any' => 'x',
            'anchor' => '',
            'class' => $this->member($text),
            default => null,
        };
    }

    /** How often the item that was just read is written: the fewest times its quantifier allows, or one time more when more is asked for. */
    private function repeats(): int
    {
        if (($this->tokens[$this->p][0] ?? '') !== 'quant') {
            return 1;
        }
        $quantifier = rtrim($this->tokens[$this->p++][1], '?') ?: '?';
        $least = match ($quantifier[0]) {
            '*', '?' => 0,
            '+' => 1,
            default => (int) substr($quantifier, 1),
        };

        return $this->more ? $least + 1 : $least;
    }

    /** A character of a bracket class: one of its own, or one of a few that are tried. */
    private function member(string $class): ?string
    {
        foreach (str_split(self::CANDIDATES . preg_replace('~[\[\]\\\\^]~', '', $class)) as $candidate) {
            $matched = CiRegex::matches('~^' . str_replace('~', '\~', $class) . '$~', $candidate);
            $this->failed = $this->failed || $matched === null;
            if ($matched !== false) {
                return $matched === true ? $candidate : null;
            }
        }

        return null;
    }
}
