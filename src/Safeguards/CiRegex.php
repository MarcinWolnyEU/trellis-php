<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;

/**
 * Every run of a pattern a CI file supplies, once, within a budget (no upstream file; round 25). Round 24 ran the pattern of a GitLab condition once
 * in each world (up to {@see CiConditions::MAX_WORLDS}), and a pattern that backtracks badly ran into PCRE's backtrack limit every time: a 497-byte
 * `.gitlab-ci.yml` took a minute. A run is now:
 *
 * - **remembered**: each distinct pattern and text is run once per inspection ({@see CiFiles} holds the ledger; outside an inspection a ledger lives
 *   for the one question asked, {@see self::within()});
 * - **bounded** (round 26: a rule for every pattern, whatever path it came from): the ledger is the only source of PCRE options and limits. It puts
 *   `(*LIMIT_MATCH=…)` ({@see self::MAX_STEPS}) in front of the pattern, and it runs no pattern that has a start-of-pattern item or a verb `(*…)` of
 *   its own anywhere, an option setting `(?…)`, a flag other than `i`, or a byte outside printable ASCII ({@see self::runnable()}): such a run is
 *   `null`. (Round 25 said the limit in front "can only lower the limit"; PCRE2 keeps the last `LIMIT_MATCH` of a pattern, so a pattern's own
 *   `(*LIMIT_MATCH=1000000)` after it lifted the bound, and a 510 KB `.gitlab-ci.yml` took 148 s.) The `pcre.*` settings of the process are left
 *   alone. An inspection makes at most {@see self::MAX_RUNS} runs (distinct pattern–text pairs) over at most {@see self::MAX_BYTES} bytes;
 *   {@see self::compiles()} runs each pattern {@see CiPatterns} reads once more, over the empty text, outside that count and the memo, bounded by
 *   the same `LIMIT_MATCH`;
 * - **three-valued**: a run that PCRE does not finish (`preg_match` gives `false`, or `preg_last_error()` is not `PREG_NO_ERROR`), a text longer than
 *   {@see self::MAX_SUBJECT}, a text with a line break, a vertical tab or a byte outside ASCII (round 26: there RE2, Ruby and PCRE read `^`, `$`,
 *   `\s`, `.` and case differently, see {@see CiPatterns}), and every run past the budget are **neither a match nor a non-match**: `null`, and the condition that holds
 *   the pattern is not read, so it costs its credit.
 */
final class CiRegex
{
    /** A text the dialects read alike: ASCII without a line break or a vertical tab. */
    private const TEXT_RE = '~^[^\n\x0B\x80-\xFF]*$~D';
    /** The most steps one run may take (PCRE's match limit, set in the pattern). */
    public const MAX_STEPS = 10_000;
    /** The most distinct runs one inspection makes. */
    public const MAX_RUNS = 20_000;
    /** The most bytes of pattern and text one inspection runs over. */
    public const MAX_BYTES = 4_194_304;
    /** The longest text a pattern is run over. */
    public const MAX_SUBJECT = 4096;
    /** The most units of work one inspection spends on the products of the lists of its CI files ({@see self::work()}; round 28). */
    public const MAX_WORK = 524_288;
    /** The plain copies or lookups that are one unit of work ({@see self::copies()}). */
    public const COPIES = 16;
    /** The bytes of the strings of a file, worked on inside a loop over another list, that are one unit of work ({@see self::bytes()}; round 29). */
    public const BYTES = 1024;
    /** The most bytes of keys {@see self::remembered()} keeps for an inspection (round 30). */
    public const MAX_KEPT = 131_072;
    /** Why a CI file is a limit of the meter: it spent it, or it comes after the file that did ({@see CiFiles::read()}, round 29). */
    public const SPENT = 'the CI files of this repository describe more than ' . self::MAX_WORK . ' units of work (the runs of an if:, a condition in each world, a list read against another, the bytes of a value read for each item of a list)';
    /** Why a CI file after a limit of another kind is not read ({@see self::stop()}, round 30); the limit follows. */
    public const AFTER = 'a CI file read before this one is a limit, and no CI file after a limit is read: ';

    /** @var array<string, array<array-key, bool|null>> the outcome of each run, by pattern and text (and of each text too long to write, by its length) */
    private array $memo = [];
    private int $runs = 0;
    private int $bytes = 0;
    private int $work = 0;
    /**
     * The copies ({@see self::copies()}) and the bytes ({@see self::bytes()}) charged so far that make no whole unit yet (round 29: a charge of fewer than
     * one unit was lost; round 30: each whole unit is added to {@see self::$work} when it is made, so the units are what round 29 counted).
     */
    private int $copied = 0;
    private int $scanned = 0;
    /** @var array<string, mixed> what was worked out once for the inspection ({@see self::remembered()}) */
    private array $remembered = [];
    /** The bytes of the keys of {@see self::$remembered}. */
    private int $kept = 0;
    /** The first limit of a CI file of the inspection ({@see self::stop()}), or `null`. */
    private ?string $limit = null;
    private static ?self $current = null;

    /**
     * Run `$run` with `$ledger` as the ledger of the runs it makes; with no ledger, the one in effect, else a new one for the duration of the call.
     *
     * @template T
     * @param Closure(): T $run
     * @return T
     */
    public static function within(?self $ledger, Closure $run): mixed
    {
        $previous = self::$current;
        self::$current = $ledger ?? $previous ?? new self();
        try {
            return $run();
        } finally {
            self::$current = $previous;
        }
    }

    /**
     * Whether a compiled pattern (`~…~flags`, made by {@see CiPatterns}) matches a text; `null` when that is not known: PCRE did not finish the run, the
     * text is too long, or the budget is spent.
     */
    public static function matches(string $compiled, string $subject): ?bool
    {
        $ledger = self::$current ?? new self();
        // (round 29: by pattern, then by text, so a text is never copied into a key: a value of 100 KB was joined to the pattern for each world, and a
        // compiled pattern holds no NUL byte, so the pairs are the ones `pattern NUL text` told apart)
        if (isset($ledger->memo[$compiled]) && array_key_exists($subject, $ledger->memo[$compiled])) {
            return $ledger->memo[$compiled][$subject];
        }
        // (past the budget nothing is run, and nothing more is remembered)
        if ($ledger->runs >= self::MAX_RUNS || $ledger->bytes + strlen($compiled) + 1 + strlen($subject) > self::MAX_BYTES) {
            return null;
        }

        return $ledger->memo[$compiled][$subject] = $ledger->run($compiled, $subject);
    }

    /**
     * A run over a text of `$length` bytes, longer than {@see self::MAX_SUBJECT}, that {@see CiPatterns} did not write out (round 27). It is not made
     * and its outcome is not known; the ledger counts it as it counted that run when the text was written (once per pattern and length, while the
     * budget holds it), so every later run is refused exactly when it was.
     */
    public static function overlong(string $compiled, int $length): void
    {
        $ledger = self::$current ?? new self();
        $key = "\0" . $compiled;
        $cost = strlen($compiled) + $length + 1;
        if (!(isset($ledger->memo[$key]) && array_key_exists($length, $ledger->memo[$key])) && $ledger->runs < self::MAX_RUNS && $ledger->bytes + $cost <= self::MAX_BYTES) {
            $ledger->runs++;
            $ledger->bytes += $cost;
            $ledger->memo[$key][$length] = null;
        }
    }

    /**
     * Charge `$units` of work before it is done (round 28): the ledger is also the one meter of every loop whose work is a product of two or more lists
     * of a CI file (the worlds of a condition by its tokens, the jobs by the events, the entries of a list by those of another, the steps by the
     * variables of `env:`). A unit is one item of the inner list read once (a world described or read, a token or a node read in one world, an entry
     * read against another, a byte of a value parsed again), or {@see self::COPIES} plain copies ({@see self::copies()}): work, never time, each at
     * most about two microseconds on the machine it was sized on (round 28, `docs/parity/safeguards.md`). Past {@see self::MAX_WORK} a {@see CiLimitError}:
     * the file being read is a limit, and (round 29) so is every later CI file of the inspection, whatever it charges ({@see CiFiles::read()}). With no
     * ledger in effect nothing is counted.
     */
    public static function work(int $units): void
    {
        // (round 30: each charge is one call, and the copies and the bytes are added to the units as they make a whole one: the meter is charged for each
        // world read, and round 29's three counters, added up again in a call of their own at each charge, made a world of gh-jobsev a third slower)
        $ledger = self::$current;
        if ($ledger !== null && $units > 0 && ($ledger->work += $units) > self::MAX_WORK) {
            throw new CiLimitError(self::SPENT);
        }
    }

    /**
     * Charge `$items` plain copies or lookups before they are made (a variable of a map copied or looked through, a world of variables built):
     * {@see self::COPIES} of them are one unit of {@see self::work()}, since each costs a small part of what a world read costs. Round 29: the copies of
     * every charge are added up, so many charges of fewer than {@see self::COPIES} are counted too.
     */
    public static function copies(int $items): void
    {
        $ledger = self::$current;
        if ($ledger !== null && $items > 0) {
            $ledger->copied += $items;
            $whole = intdiv($ledger->copied, self::COPIES);
            $ledger->copied -= $whole * self::COPIES;
            if (($ledger->work += $whole) > self::MAX_WORK) {
                throw new CiLimitError(self::SPENT);
            }
        }
    }

    /**
     * Charge `$bytes` bytes of the strings of a file before they are worked on inside a loop over another list of the file (round 29): copied, scanned,
     * matched, joined, compared, hashed as a key or encoded once for each job, step, command or entry, or kept with each. A list times the length of a
     * string is a product too, and a scalar alias (`*s`) makes one long value stand in every item at no cost to the YAML cost model. {@see self::BYTES}
     * of them are one unit of {@see self::work()}, added up over the charges.
     */
    public static function bytes(int $bytes): void
    {
        $ledger = self::$current;
        if ($ledger !== null && $bytes > 0) {
            $ledger->scanned += $bytes;
            $whole = intdiv($ledger->scanned, self::BYTES);
            $ledger->scanned -= $whole * self::BYTES;
            if (($ledger->work += $whole) > self::MAX_WORK) {
                throw new CiLimitError(self::SPENT);
            }
        }
    }

    /** {@see self::bytes()} of a value that is a string (anything else is no bytes of the file). */
    public static function bytesOf(mixed $value): void
    {
        self::bytes(is_string($value) ? strlen($value) : 0);
    }

    /**
     * What `$compute` gives, worked out once for the ledger in effect (round 28: a condition and its patterns were read again for each question asked, a
     * rule of GitLab's `workflow:` once for each job: thirty patterns took 4.7 ms each time). Only for what depends on its key and on the ledger alone (a
     * parsed condition, the compiled form and the samples of a pattern), so a later call gives what the first gave. With no ledger, worked out each time.
     * Round 30: a value is charged to the meter before it is worked out, one unit for each byte of its key (a parse of an `if:` or a condition, a
     * pattern compiled, its samples written: about 0.2 to 1.7 µs a byte), and the keys kept add up to at most {@see self::MAX_KEPT} bytes; past it a
     * value is worked out, and charged, again each time. What is kept for a key is at most about 220 bytes for each of its bytes (the tree of an `if:`
     * of 2,000 atoms or `!`), so the memo holds at most about 30 MB: round 29 kept every parsed `if:` of the inspection, a fatal at 128M.
     *
     * @template T
     * @param Closure(): T $compute
     * @return T
     */
    public static function remembered(string $key, Closure $compute): mixed
    {
        $ledger = self::$current;
        if ($ledger !== null && array_key_exists($key, $ledger->remembered)) {
            /** @var T $value */
            $value = $ledger->remembered[$key];

            return $value;
        }
        self::work(strlen($key));
        $value = $compute();
        if ($ledger !== null && $ledger->kept + strlen($key) <= self::MAX_KEPT) {
            $ledger->kept += strlen($key);
            $ledger->remembered[$key] = $value;
        }

        return $value;
    }

    /** The units of work charged to this ledger so far ({@see self::work()}, {@see self::copies()}, {@see self::bytes()}). */
    public function worked(): int
    {
        return $this->work;
    }

    /**
     * End CI reading for the inspection: a CI file was a limit, `$why` (round 30). Such a file has not charged all its commands, uses and bytes to the
     * budgets of the inspection, whatever its limit was, so no later CI file is read, as round 29 did for the meter alone: round 29's node and byte
     * charges made a file a limit that round 27 read, and a later file that round 27 refused for the command budget was read and credited.
     */
    public function stop(string $why): void
    {
        $this->limit ??= $why;
    }

    /** Why no later CI file of the inspection is read ({@see CiFiles::read()}): the meter is spent (round 29), or a CI file was a limit ({@see self::stop()}). */
    public function stopped(): ?string
    {
        return $this->worked() > self::MAX_WORK ? self::SPENT : ($this->limit === null ? null : self::AFTER . $this->limit);
    }

    /** Whether CI reading has ended ({@see self::stopped()}); then the YAML budget is spent too ({@see Context::loadSafeguardContext()}). */
    public function spent(): bool
    {
        return $this->stopped() !== null;
    }

    /**
     * Whether PCRE compiles a pattern the ledger would run (round 26: {@see CiPatterns::compile()} asks here, so no pattern of a CI file reaches PCRE
     * by another path). It is run once over the empty text, with the ledger's limit.
     */
    public static function compiles(string $compiled): bool
    {
        return self::runnable($compiled) && @preg_match(self::bounded($compiled), '') !== false && preg_last_error() === PREG_NO_ERROR;
    }

    private function run(string $compiled, string $subject): ?bool
    {
        $this->runs++;
        $this->bytes += strlen($compiled) + strlen($subject) + 1;
        if (strlen($subject) > self::MAX_SUBJECT || !self::runnable($compiled) || preg_match(self::TEXT_RE, $subject) !== 1) {
            return null;
        }
        $found = @preg_match(self::bounded($compiled), $subject);

        return $found === false || preg_last_error() !== PREG_NO_ERROR ? null : $found === 1;
    }

    /**
     * Whether the ledger runs a pattern at all (round 26): `~…~` with at most the flag `i`, printable ASCII, and **no PCRE option or limit of its own**:
     * no start-of-pattern item or verb `(*…)` anywhere, and no `(?` but a group `(?:` or a lookbehind `(?<=` (which {@see CiPatterns::prefixed()}
     * writes). Round 25 put its limit before the pattern, and a pattern's own `(*LIMIT_MATCH=1000000)` came after it and won.
     */
    private static function runnable(string $compiled): bool
    {
        return preg_match('~^\~[\x20-\x7E]*\~i?$~D', $compiled) === 1 && preg_match('~\(\*|\(\?(?!:|<=)~', $compiled) !== 1;
    }

    /** The pattern with the ledger's limit in front: the only limit it runs under. */
    private static function bounded(string $compiled): string
    {
        return '~(*LIMIT_MATCH=' . self::MAX_STEPS . ')' . substr($compiled, 1);
    }
}
