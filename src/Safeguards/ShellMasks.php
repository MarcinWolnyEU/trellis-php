<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Which segments of a command line a final `|| true` masks (no upstream file; see {@see ShellSegments}).
 * A masked segment runs, but its failure is discarded, so it does not gate.
 *
 * What masks, besides a final `|| true` (`noop`; `|| echo …` is `echo`, and after an `&&` it is `rescued`): a command run in the
 * background (`a &`, with its and-or list), a negated command (`! a`: it passes when `a` fails), every segment that is not in the tail
 * position ({@see TailPosition}) after a `set +e` or in a shell that starts with errexit off (the exit status of a script is its last
 * command's), when the shell has no `pipefail` (`$pipefail` false and no `set -o pipefail` before it) every segment of a
 * pipeline but the last (a pipeline exits with its last command), and, when the script reads one pipe position only
 * (`${PIPESTATUS[n]}`, `$only`), every other command of a pipeline.
 */
final class ShellMasks
{
    /**
     * Adds one to the difference array over `[$from, $to)`.
     *
     * @param array<int, int> $diff
     */
    private static function addRange(array &$diff, int $from, int $to): void
    {
        $diff[$from] = ($diff[$from] ?? 0) + 1;
        $diff[$to] = ($diff[$to] ?? 0) - 1;
    }

    /**
     * The indexes of segments that are not gating. A final `|| true` (or `|| :`, `|| exit 0`, `|| echo …`)
     * masks every segment of its and-or list — including pipelines, up to the previous `;`, `&` or newline,
     * and a whole `( … )` / `{ …; }` group inside it. One pass: ranges are marked in a difference array.
     *
     * @param list<array{text: string, op: string}> $segments
     * @param bool $pipefail whether the shell fails a pipeline when any of its commands fails
     * @param int|null $only the one pipe position whose status is read (`null`: every position counts)
     * @param int $flags {@see ShellMarks::FLAG_MID}, {@see ShellMarks::FLAG_LAST}, {@see ShellMarks::FLAG_COND_OK}, {@see ShellMarks::FLAG_OFF}
     * @param array<string, true> $reasons filled with why a segment is masked: `pipe`, `errexit`, `negation`, `background`, `noop`, `position`,
     *        `andor`, `condition`, `dead` (the contexts of {@see ErrexitContexts})
     * @return array<int, true>
     */
    public static function of(array $segments, bool $pipefail = true, ?int $only = null, int $flags = 0, array &$reasons = []): array
    {
        $contexts = ErrexitContexts::reasons($segments, $pipefail, $flags);
        $diff = [];
        $listStarts = [0];
        $ands = [false];
        $errexitOff = ($flags & ShellMarks::FLAG_OFF) !== 0;
        $position = 0;
        $lost = null;
        $sets = SetOptions::effects($segments, ($flags & ShellMarks::FLAG_NESTED) !== 0);
        $negations = self::negations($segments);
        foreach ($segments as $i => $segment) {
            [$pipefail, $errexitOff] = self::afterSet($sets[$i] ?? null, $pipefail, $errexitOff);
            $after = $errexitOff && self::lostAfterOff($segments, $lost, $flags, $i);
            $why = self::failsAlone($segment, $segments[$i + 1]['text'] ?? '', $pipefail, $after, [$position, $only], $negations[$i]) ?? ($contexts[$i] ?? null);
            $why === null || self::mask($diff, $reasons, $i, $why);
            $position = $segment['op'] === '|' ? $position + 1 : 0;
            self::lists($diff, $listStarts, $ands, $reasons, $segments, $i);
        }

        // an explicit exit on the failure (`|| exit 1`) is not errexit: no context masks it
        return array_diff_key(self::positive($diff, count($segments)), array_flip(ErrexitContexts::explicit($segments, ($flags & ShellMarks::FLAG_COND_OK) !== 0)));
    }

    /**
     * For each segment, whether the pipeline it is a stage of is negated: a leading `!` inverts the status of the whole pipeline
     * (`! a | check` passes when `check` fails).
     *
     * @param list<array{text: string, op: string}> $segments
     * @return array<int, bool>
     */
    private static function negations(array $segments): array
    {
        $found = [];
        $negated = false;
        foreach ($segments as $i => $segment) {
            $negated = $negated || self::negates($segment['text']);
            $found[$i] = $negated;
            $negated = $negated && $segment['op'] === '|';
        }

        return $found;
    }

    /**
     * `pipefail` and whether errexit is off after a segment, given what a `set` in it does ({@see SetOptions}).
     *
     * @param array{pipefail: bool|null, errexit: bool|null}|null $set
     * @return array{0: bool, 1: bool}
     */
    private static function afterSet(?array $set, bool $pipefail, bool $errexitOff): array
    {
        return [$set['pipefail'] ?? $pipefail, !($set['errexit'] ?? !$errexitOff)];
    }

    /**
     * Mask segment `$i` for the reason `$why`.
     *
     * @param array<int, int> $diff
     * @param array<string, true> $reasons
     */
    private static function mask(array &$diff, array &$reasons, int $i, string $why): void
    {
        self::addRange($diff, $i, $i + 1);
        $reasons[$why] = true;
    }

    /**
     * Whether segment `$i` is lost in a shell with errexit off: the line is not the last of its value, or a statement follows it in its group
     * ({@see TailPosition}, computed once for the line).
     *
     * @param list<array{text: string, op: string}> $segments
     * @param array<int, true>|null $lost
     */
    private static function lostAfterOff(array $segments, ?array &$lost, int $flags, int $i): bool
    {
        return ($flags & ShellMarks::FLAG_MID) !== 0 || isset(($lost ??= TailPosition::lost($segments))[$i]);
    }

    /**
     * The and-or lists at segment `$i`: a group opens or closes one, a background segment or a `|| true` after it masks its list, and a
     * `;`, `&` or newline starts the next. `$ands` says for each open list whether it has an `&&` yet (the reason of `a && b || echo warn`).
     *
     * @param array<int, int> $diff
     * @param array<int, int> $listStarts
     * @param array<int, bool> $ands
     * @param array<string, true> $reasons
     * @param list<array{text: string, op: string}> $segments
     */
    private static function lists(array &$diff, array &$listStarts, array &$ands, array &$reasons, array $segments, int $i): void
    {
        $op = $segments[$i]['op'];
        self::groups($listStarts, $ands, $segments[$i]['text'], $i);
        $top = count($listStarts) - 1;
        $ands[$top] = $ands[$top] || $op === '&&';
        if ($op === '&' || self::noopFollows($segments, $i)) {
            self::addRange($diff, $listStarts[$top], $i + 1);
            $reasons[$op === '&' ? 'background' : self::discardReason($segments[$i + 1]['text'], $ands[$top])] = true;
        }
        if (in_array($op, [';', "\n", ';;', '&'], true)) {
            $listStarts[$top] = $i + 1;
            $ands[$top] = false;
        }
    }

    /**
     * The reason a `|| …` that discards the failure masks its list: a `true`, `:` or `exit 0` (`noop`), a list `a && b || echo …` whose
     * failure branch only prints (`rescued`), or a plain `|| echo …` (`echo`).
     */
    private static function discardReason(string $right, bool $hasAnd): string
    {
        return preg_match('~^(?:true|:|exit 0)$~', $right) === 1 ? 'noop' : ($hasAnd ? 'rescued' : 'echo');
    }

    /**
     * Whether a segment of a pipeline is at another position than the only one the script reads (`${PIPESTATUS[$only]}`).
     *
     * @param array{text: string, op: string} $segment
     */
    private static function outsidePosition(array $segment, int $position, ?int $only): bool
    {
        return $only !== null && ($segment['op'] === '|' || $position > 0) && $position !== $only;
    }

    /**
     * The indexes below `$length` whose running total of `$diff` is positive.
     *
     * @param array<int, int> $diff
     * @return array<int, true>
     */
    private static function positive(array $diff, int $length): array
    {
        $masked = [];
        $running = 0;
        for ($i = 0; $i < $length; $i++) {
            $running += $diff[$i] ?? 0;
            if ($running > 0) {
                $masked[$i] = true;
            }
        }

        return $masked;
    }

    /**
     * Why a segment's own failure is lost, or `null`: it feeds a pipe in a shell without `pipefail` (`pipe`), it follows `set +e` and
     * is not the last command (`errexit`), or it is negated (`negation`: `! a` passes when `a` fails). The consumer of a pipe that
     * exits with an error when the report it reads has errors (`cs2pr`, which annotates a checkstyle report and fails the step)
     * keeps the failure.
     *
     * @param array{text: string, op: string} $segment
     * @param array{0: int, 1: int|null} $read the pipe position of the segment, and the only position whose status is read (`null`: all)
     */
    private static function failsAlone(array $segment, string $next, bool $pipefail, bool $afterErrexitOff, array $read, bool $negated): ?string
    {
        // ${PIPESTATUS[n]} reads the status of one position itself: `pipefail` does not matter to it, the other positions are lost
        if ($segment['op'] === '|' && !$pipefail && $read[1] === null && preg_match('~^(?:\S*/)?cs2pr(?:\s|$)~', $next) !== 1) {
            return 'pipe';
        }
        if ($afterErrexitOff) {
            return 'errexit';
        }
        if (self::outsidePosition($segment, $read[0], $read[1])) {
            return 'position';
        }

        return $negated ? 'negation' : null;
    }

    /** Whether a segment starts with `!` (the negation of a command, or of a whole pipeline when it is its first stage). */
    private static function negates(string $text): bool
    {
        return $text === '!' || str_starts_with($text, '! ');
    }

    /**
     * What the `set` commands of `$text` do to an option of the shell (`pipefail`, `errexit`): `true` when the last one that names it
     * turns it on, `false` when it turns it off, `null` when none does. A turn off counts wherever it is written, a turn on only as a plain
     * command of the top level ({@see SetOptions}).
     */
    public static function option(string $text, string $option, bool $nested = false): ?bool
    {
        return SetOptions::option($text, $option, $nested);
    }
    /**
     * Track the start of the and-or list: a group (`( … )`, `{ …; }`) opens a list of its own and closing it returns to the outer one.
     *
     * @param array<int, int> $listStarts
     * @param array<int, bool> $ands
     */
    private static function groups(array &$listStarts, array &$ands, string $text, int $i): void
    {
        if (ShellLexer::opens($text)) {
            $listStarts[] = $text === '(' ? $i + 1 : $i;
            $ands[] = false;
        }
        if (ShellLexer::closes($text) && count($listStarts) > 1) {
            array_pop($listStarts);
            array_pop($ands);
        }
    }

    /**
     * Segment `$i` is followed by `||` and a final command that discards the failure.
     *
     * @param list<array{text: string, op: string}> $segments
     */
    private static function noopFollows(array $segments, int $i): bool
    {
        $next = $segments[$i + 1] ?? null;

        return $segments[$i]['op'] === '||' && $next !== null && preg_match(ErrexitContexts::NOOP_RE, $next['text']) === 1
            && $next['op'] !== '|';
    }
}
