<?php

declare(strict_types=1);

namespace Trellis\Metrics;

/**
 * Port of src/metrics/duplication-suffix.ts — bounded suffix-array/LCP
 * primitives. Induced sorting ({@see DuplicationInduced}) replaces prefix
 * doubling after the pinned Zod acceptance probe exceeded the frozen work
 * ceiling; Kasai's linear LCP follows.
 */
final class DuplicationSuffix
{
    /**
     * Suffix array of ranked `$tokens` (every value in `1..$alphabetSize`):
     * adds the global least sentinel, sorts by induced sorting, then drops the
     * sentinel's suffix.
     *
     * @param list<int> $tokens
     * @return list<int>
     */
    public static function suffixArray(array $tokens, int $alphabetSize, DuplicationWork $work): array
    {
        $work->enter('index');
        $length = count($tokens);
        $work->reserve($length + 1);
        $work->charge(2 * $length);
        $terminated = $tokens;
        $terminated[] = 0;
        $full = DuplicationInduced::inducedSuffixes($terminated, $alphabetSize, $work);
        unset($terminated);
        $fullLength = count($full);
        $work->reserve($length);
        $work->charge(2 * $length);
        $sa = array_slice($full, 1);
        $work->release($length + 1 + $fullLength);
        unset($full);
        $work->checkpoint();

        return $sa;
    }

    /**
     * Kasai's linear LCP; distinct terminators force a mismatch at every file
     * boundary. `lcp[rank]` is the common prefix of the suffixes at `rank - 1`
     * and `rank` (`lcp[0] = 0`).
     *
     * @param list<int> $tokens
     * @param list<int> $sa
     * @return array<int, int>
     */
    public static function longestCommonPrefixes(array $tokens, array $sa, DuplicationWork $work): array
    {
        $work->enter('index');
        $n = count($sa);
        $inverse = $work->array($n);
        $lcp = $work->array($n);
        self::invertSuffixArray($sa, $inverse, $work);
        $length = count($tokens);
        $common = 0;
        $owed = 0;
        $paid = 0;
        for ($position = 0; $position < $length; $position++) {
            if ($position === $paid) {
                $paid = $work->prepay($position, $length, 3, $owed);
                $owed = 0;
            }
            $rank = $inverse[$position];
            if ($rank === 0) {
                $common = 0;
                continue;
            }
            $previous = $sa[$rank - 1];
            // extendPrefix: three units per probe, failed probe included.
            while ($position + $common < $length && $previous + $common < $length) {
                $owed += 3;
                if ($tokens[$position + $common] !== $tokens[$previous + $common]) {
                    break;
                }
                $common++;
            }
            $lcp[$rank] = $common;
            if ($common > 0) {
                $common--;
            }
        }
        if ($owed > 0) {
            $work->charge($owed);
        }
        $work->release($n);
        unset($inverse);
        $work->checkpoint();

        return $lcp;
    }

    /**
     * Fill the (pre-allocated) inverse suffix array: `inverse[sa[rank]] = rank`,
     * two units per slot, paid in blocks.
     *
     * @param list<int> $sa
     * @param array<int, int<0, max>> $inverse zero-initialized, one cell per position
     */
    private static function invertSuffixArray(array $sa, array &$inverse, DuplicationWork $work): void
    {
        $n = count($sa);
        $paid = 0;
        for ($rank = 0; $rank < $n; $rank++) {
            if ($rank === $paid) {
                $paid = $work->prepay($rank, $n, 2);
            }
            $inverse[$sa[$rank]] = $rank;
        }
    }
}
