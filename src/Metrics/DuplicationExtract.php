<?php

declare(strict_types=1);

namespace Trellis\Metrics;

/**
 * Port of src/metrics/duplication-extract.ts — maximal LCP intervals, with
 * linear context counting instead of occurrence pairs.
 *
 * A single stack sweep visits every branching LCP interval of depth at least
 * {@see Duplication::DUPLICATION_MIN_TOKENS} once. For each interval,
 * left-context, right-context and joint-context counts identify exactly which
 * occurrences have a partner differing on **both** sides:
 * `total - sameLeft - sameRight + samePair > 0`. This keeps the maximal-pair
 * semantics without a Cartesian occurrence expansion. A unique negative
 * context marks each file start; the indexed unique terminators mark ends.
 * Every emitted member therefore shares the interval's exact content/length,
 * and participates in at least one left-and-right maximal pair. Interval
 * visits, context probes, temporary map cells, groups and occurrences are
 * charged.
 *
 * PHP: the joint context is an integer key `left * (alphabetSize + 1) +
 * right` (upstream: the string `"left:right"`), injective because `right`
 * is a rank in `1..alphabetSize`.
 */
final class DuplicationExtract
{
    /**
     * @param list<int> $sa
     * @param array<int, int> $lcp
     * @return array<int, list<RawGroup>> raw groups by member length, lengths in first-emission order
     */
    public static function extractCloneGroups(RankedTokens $data, array $sa, array $lcp, DuplicationWork $work): array
    {
        $work->enter('extraction');
        $n = count($sa);
        // The interval stack is bounded by n entries per array; its cells are reserved up front.
        $work->reserve(2 * $n);
        $starts = [];
        $depths = [];
        $size = 0;
        $groups = [];
        $min = Duplication::DUPLICATION_MIN_TOKENS;
        $owed = 0;
        $paid = 1;
        for ($rank = 1; $rank <= $n; $rank++) {
            if ($rank === $paid) {
                $paid = $work->prepay($rank, $n + 1, 3, $owed);
                $owed = 0;
            }
            $depth = $rank < $n ? $lcp[$rank] : 0;
            // closeIntervals
            $begin = $rank - 1;
            while ($size > 0 && $depths[$size - 1] > $depth) {
                $owed += 3;
                $size--;
                $begin = $starts[$size];
                self::emitInterval($data, $sa, $begin, $rank, $depths[$size], $groups, $work);
            }
            if ($depth >= $min && ($size === 0 || $depths[$size - 1] < $depth)) {
                $owed += 2;
                $starts[$size] = $begin;
                $depths[$size] = $depth;
                $size++;
            }
        }
        if ($owed > 0) {
            $work->charge($owed);
        }
        $work->release(2 * $n);
        $work->checkpoint();

        return $groups;
    }

    /**
     * Count contexts over ranks [`$begin`, `$end`), then retain every
     * occurrence with a partner that differs on both sides.
     *
     * @param list<int> $sa
     * @param array<int, list<RawGroup>> $groups
     */
    private static function emitInterval(
        RankedTokens $data,
        array $sa,
        int $begin,
        int $end,
        int $length,
        array &$groups,
        DuplicationWork $work,
    ): void {
        $work->charge();
        $contexts = self::countContexts($data, $sa, $begin, $end, $length, $work);
        $group = self::intervalMembers($data, $sa, $begin, $end, $length, $contexts, $work);
        [$left, $right, $pairs] = $contexts;
        $work->release(2 * (count($left) + count($right) + count($pairs)));
        if ($group !== null) {
            $work->charge();
            $groups[$length][] = $group;
        }
    }

    /**
     * Count the left, right and joint (left, right) contexts of every
     * occurrence in ranks [`$begin`, `$end`): loop visit (1) + context probe
     * (5) + three map increments (2 each, a new cell reserved).
     *
     * @param list<int> $sa
     * @return array{array<int, int>, array<int, int>, array<int, int>} left, right and pair counts
     */
    private static function countContexts(RankedTokens $data, array $sa, int $begin, int $end, int $length, DuplicationWork $work): array
    {
        $tokens = $data->tokens;
        $fileOf = $data->fileOf;
        $fileStart = $data->fileStart;
        $multiplier = $data->alphabetSize + 1;
        $left = [];
        $right = [];
        $pairs = [];
        $paid = $begin;
        for ($rank = $begin; $rank < $end; $rank++) {
            if ($rank === $paid) {
                $paid = $work->prepay($rank, $end, 12);
            }
            $position = $sa[$rank];
            $file = $fileOf[$position];
            $l = $position === $fileStart[$file] ? -$file - 1 : $tokens[$position - 1];
            $r = $tokens[$position + $length];
            $pair = $l * $multiplier + $r;
            if (isset($left[$l])) {
                $left[$l]++;
            } else {
                $work->reserve(2);
                $left[$l] = 1;
            }
            if (isset($right[$r])) {
                $right[$r]++;
            } else {
                $work->reserve(2);
                $right[$r] = 1;
            }
            if (isset($pairs[$pair])) {
                $pairs[$pair]++;
            } else {
                $work->reserve(2);
                $pairs[$pair] = 1;
            }
        }

        return [$left, $right, $pairs];
    }

    /**
     * The group of the interval's occurrences that have a partner differing
     * on both sides (`total - sameLeft - sameRight + samePair > 0`), or null
     * when none has: loop visit (5) + context probe (5).
     *
     * @param list<int> $sa
     * @param array{array<int, int>, array<int, int>, array<int, int>} $contexts {@see self::countContexts()}
     */
    private static function intervalMembers(
        RankedTokens $data,
        array $sa,
        int $begin,
        int $end,
        int $length,
        array $contexts,
        DuplicationWork $work,
    ): ?RawGroup {
        [$left, $right, $pairs] = $contexts;
        $tokens = $data->tokens;
        $fileOf = $data->fileOf;
        $fileStart = $data->fileStart;
        $multiplier = $data->alphabetSize + 1;
        $group = null;
        $total = $end - $begin;
        $paid = $begin;
        for ($rank = $begin; $rank < $end; $rank++) {
            if ($rank === $paid) {
                $paid = $work->prepay($rank, $end, 10);
            }
            $start = $sa[$rank];
            $file = $fileOf[$start];
            $l = $start === $fileStart[$file] ? -$file - 1 : $tokens[$start - 1];
            $r = $tokens[$start + $length];
            $partners = $total - $left[$l] - $right[$r] + $pairs[$l * $multiplier + $r];
            if ($partners === 0) {
                continue;
            }
            $work->retainOccurrence();
            if ($group === null) {
                $work->retainGroup();
                $group = new RawGroup($length, $start, $file);
            }
            if ($start < $group->repStart) {
                $group->repStart = $start;
                $group->repFile = $file;
            }
            $group->members[$start] = $file;
        }

        return $group;
    }
}
