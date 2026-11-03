<?php

declare(strict_types=1);

namespace Trellis\Metrics;

/**
 * Port of src/metrics/duplication-induced.ts — original SA-IS implementation:
 * induced L/S sorting with LMS substring naming.
 *
 * The reduced problem has at most half the input length, bounding recursion
 * by log2(n). No Fallow or other implementation source is copied. Numeric
 * scans, comparisons and allocations all use the frozen candidate work
 * guard, with upstream's unit weights; O(n) slot passes pay in blocks
 * ({@see DuplicationWork::prepay()}), and the data-dependent units of induced
 * placements and substring comparisons are settled with the next block.
 *
 * PHP representation: numeric arrays are packed int lists (16 bytes per
 * cell); the L/S type array is a byte string (`"\0"` = L, `"\1"` = S), still
 * reserved as one cell per position; the empty-slot marker is `-1`.
 */
final class DuplicationInduced
{
    private const EMPTY = -1;

    /**
     * Suffix array of `$tokens`, whose last element is a unique zero sentinel
     * and every other element is in `1..$upper`.
     *
     * @param array<int, int> $tokens
     * @return array<int, int>
     */
    public static function inducedSuffixes(array $tokens, int $upper, DuplicationWork $work): array
    {
        $n = count($tokens);
        if ($n === 1) {
            return $work->array(1);
        }
        $work->reserve($n);
        $types = str_repeat("\0", $n);
        $counts = $work->array($upper + 1);
        $buckets = $work->array($upper + 1);
        $sa = $work->array($n);
        self::prepare($tokens, $types, $counts, $work);
        $lms = self::lmsPositions($types, $n, $work);
        $lmsCount = count($lms);
        self::induce($tokens, $types, $counts, $buckets, $sa, $lms, $work);
        [$reduced, $names] = self::nameSubstrings($tokens, $types, $sa, $lms, $work);
        $reducedCount = count($reduced);
        if ($names === $reducedCount) {
            $reducedSa = $work->array($reducedCount);
            $paid = 0;
            for ($i = 0; $i < $reducedCount; $i++) {
                if ($i === $paid) {
                    $paid = $work->prepay($i, $reducedCount, 2);
                }
                $reducedSa[$reduced[$i]] = $i;
            }
        } else {
            $reducedSa = self::inducedSuffixes($reduced, $names - 1, $work);
        }
        $reducedSaCount = count($reducedSa);
        unset($reduced);
        $work->reserve($lmsCount);
        $ordered = [];
        $paid = 0;
        for ($i = 0; $i < $lmsCount; $i++) {
            if ($i === $paid) {
                $paid = $work->prepay($i, $lmsCount, 3);
            }
            $ordered[] = $lms[$reducedSa[$i]];
        }
        $work->release($reducedCount + $reducedSaCount);
        unset($reducedSa);
        self::induce($tokens, $types, $counts, $buckets, $sa, $ordered, $work);
        $work->release($n + count($counts) + count($buckets) + $lmsCount + $lmsCount);

        return $sa;
    }

    /**
     * Classify every position L (`"\0"`) or S (`"\1"`), right to left, and
     * count every token.
     *
     * @param array<int, int> $tokens
     * @param array<int, int> $counts
     */
    private static function prepare(array $tokens, string &$types, array &$counts, DuplicationWork $work): void
    {
        $n = count($tokens);
        $work->charge();
        $types[$n - 1] = "\1";
        $next = $tokens[$n - 1];
        $nextSmall = true;
        $paid = $n - 2;
        for ($i = $n - 2; $i >= 0; $i--) {
            if ($i === $paid) {
                $paid = $work->prepayDown($i, 0, 5);
            }
            $current = $tokens[$i];
            $small = $current < $next || ($current === $next && $nextSmall);
            if ($small) {
                $types[$i] = "\1";
            }
            $next = $current;
            $nextSmall = $small;
        }
        $paid = 0;
        for ($i = 0; $i < $n; $i++) {
            if ($i === $paid) {
                $paid = $work->prepay($i, $n, 3);
            }
            $counts[$tokens[$i]]++;
        }
    }

    /**
     * Bucket heads (`$end` false) or exclusive bucket ends (`$end` true).
     *
     * @param array<int, int> $counts
     * @param array<int, int> $buckets
     */
    private static function resetBuckets(array $counts, array &$buckets, bool $end, DuplicationWork $work): void
    {
        $offset = 0;
        $size = count($counts);
        $paid = 0;
        for ($i = 0; $i < $size; $i++) {
            if ($i === $paid) {
                $paid = $work->prepay($i, $size, 2);
            }
            $count = $counts[$i];
            $buckets[$i] = $end ? $offset + $count : $offset;
            $offset += $count;
        }
    }

    /**
     * Seed `$lms` (in the given order) at their bucket ends, then induce every
     * L-type suffix left to right and every S-type suffix right to left.
     *
     * @param array<int, int> $tokens
     * @param array<int, int> $counts
     * @param array<int, int> $buckets
     * @param array<int, int> $sa
     * @param list<int> $lms
     */
    private static function induce(
        array $tokens,
        string $types,
        array $counts,
        array &$buckets,
        array &$sa,
        array $lms,
        DuplicationWork $work,
    ): void {
        $n = count($sa);
        $work->charge($n);
        $sa = array_fill(0, $n, self::EMPTY);
        self::resetBuckets($counts, $buckets, true, $work);
        self::seedLms($tokens, $buckets, $sa, $lms, $work);
        self::resetBuckets($counts, $buckets, false, $work);
        self::induceLTypes($tokens, $types, $buckets, $sa, $work);
        self::resetBuckets($counts, $buckets, true, $work);
        self::induceSTypes($tokens, $types, $buckets, $sa, $work);
    }

    /**
     * Place `$lms` (right to left, so the given order survives) at the ends
     * of their buckets.
     *
     * @param array<int, int> $tokens
     * @param array<int, int> $buckets exclusive bucket ends, consumed
     * @param array<int, int> $sa
     * @param list<int> $lms
     */
    private static function seedLms(array $tokens, array &$buckets, array &$sa, array $lms, DuplicationWork $work): void
    {
        $paid = count($lms) - 1;
        for ($i = count($lms) - 1; $i >= 0; $i--) {
            if ($i === $paid) {
                $paid = $work->prepayDown($i, 0, 5);
            }
            $position = $lms[$i];
            $token = $tokens[$position];
            $slot = $buckets[$token] - 1;
            $buckets[$token] = $slot;
            $sa[$slot] = $position;
        }
    }

    /**
     * L-type suffixes, left to right, into bucket heads.
     *
     * @param array<int, int> $tokens
     * @param array<int, int> $buckets bucket heads, consumed
     * @param array<int, int> $sa
     */
    private static function induceLTypes(array $tokens, string $types, array &$buckets, array &$sa, DuplicationWork $work): void
    {
        $n = count($sa);
        $owed = 0;
        $paid = 0;
        for ($i = 0; $i < $n; $i++) {
            if ($i === $paid) {
                $paid = $work->prepay($i, $n, 2, $owed);
                $owed = 0;
            }
            $position = $sa[$i];
            if ($position > 0 && $types[$position - 1] === "\0") {
                $owed += 4;
                $token = $tokens[$position - 1];
                $sa[$buckets[$token]] = $position - 1;
                $buckets[$token]++;
            }
        }
        if ($owed > 0) {
            $work->charge($owed);
        }
    }

    /**
     * S-type suffixes, right to left, into bucket ends.
     *
     * @param array<int, int> $tokens
     * @param array<int, int> $buckets exclusive bucket ends, consumed
     * @param array<int, int> $sa
     */
    private static function induceSTypes(array $tokens, string $types, array &$buckets, array &$sa, DuplicationWork $work): void
    {
        $n = count($sa);
        $owed = 0;
        $paid = $n - 1;
        for ($i = $n - 1; $i >= 0; $i--) {
            if ($i === $paid) {
                $paid = $work->prepayDown($i, 0, 2, $owed);
                $owed = 0;
            }
            $position = $sa[$i];
            if ($position > 0 && $types[$position - 1] === "\1") {
                $owed += 4;
                $token = $tokens[$position - 1];
                $slot = $buckets[$token] - 1;
                $sa[$slot] = $position - 1;
                $buckets[$token] = $slot;
            }
        }
        if ($owed > 0) {
            $work->charge($owed);
        }
    }

    /**
     * Leftmost-S positions in position order.
     *
     * @return list<int>
     */
    private static function lmsPositions(string $types, int $n, DuplicationWork $work): array
    {
        $count = 0;
        $paid = 1;
        for ($i = 1; $i < $n; $i++) {
            if ($i === $paid) {
                $paid = $work->prepay($i, $n, 2);
            }
            if ($types[$i] === "\1" && $types[$i - 1] === "\0") {
                $count++;
            }
        }
        $work->reserve($count);
        $positions = [];
        $paid = 1;
        for ($i = 1; $i < $n; $i++) {
            if ($i === $paid) {
                $paid = $work->prepay($i, $n, 3);
            }
            if ($types[$i] === "\1" && $types[$i - 1] === "\0") {
                $positions[] = $i;
            }
        }

        return $positions;
    }

    /**
     * Name the sorted LMS substrings; equal substrings share a name.
     *
     * @param array<int, int> $tokens
     * @param array<int, int> $sa
     * @param list<int> $lms
     * @return array{0: array<int, int>, 1: int} the reduced string (LMS position order) and the name count
     */
    private static function nameSubstrings(array $tokens, string $types, array $sa, array $lms, DuplicationWork $work): array
    {
        $n = count($tokens);
        $ordinal = self::lmsOrdinals($n, $lms, $work);
        $reduced = $work->array(count($lms));
        $name = -1;
        $previous = -1;
        $owed = 0;
        $paid = 0;
        for ($k = 0; $k < $n; $k++) {
            if ($k === $paid) {
                $paid = $work->prepay($k, $n, 2, $owed);
                $owed = 0;
            }
            $position = $sa[$k];
            $index = $ordinal[$position];
            if ($index === 0) {
                continue;
            }
            if ($previous < 0 || !self::sameSubstring($tokens, $types, $ordinal, $previous, $position, $owed)) {
                $name++;
            }
            $owed += 1;
            $reduced[$index - 1] = $name;
            $previous = $position;
        }
        if ($owed > 0) {
            $work->charge($owed);
        }
        $work->release($n);

        return [$reduced, $name + 1];
    }

    /**
     * Position → 1-based LMS ordinal (`0` for a non-LMS position).
     *
     * @param list<int> $lms
     * @return array<int, int>
     */
    private static function lmsOrdinals(int $n, array $lms, DuplicationWork $work): array
    {
        $ordinal = $work->array($n);
        $lmsCount = count($lms);
        $paid = 0;
        for ($i = 0; $i < $lmsCount; $i++) {
            if ($i === $paid) {
                $paid = $work->prepay($i, $lmsCount, 2);
            }
            $ordinal[$lms[$i]] = $i + 1;
        }

        return $ordinal;
    }

    /**
     * Whether the LMS substrings at `$previous` and `$position` are equal:
     * equal tokens and types up to the next LMS position on both sides.
     * Seven units per compared offset, the mismatching one included, are
     * added to `$owed`.
     *
     * @param array<int, int> $tokens
     * @param array<int, int> $ordinal {@see self::lmsOrdinals()}
     */
    private static function sameSubstring(array $tokens, string $types, array $ordinal, int $previous, int $position, int &$owed): bool
    {
        for ($offset = 0; ; $offset++) {
            $owed += 7;
            $a = $previous + $offset;
            $b = $position + $offset;
            if ($tokens[$a] !== $tokens[$b] || $types[$a] !== $types[$b]) {
                return false;
            }
            if ($offset > 0) {
                $left = $ordinal[$a] > 0;
                $right = $ordinal[$b] > 0;
                if ($left || $right) {
                    return $left && $right;
                }
            }
        }
    }
}
