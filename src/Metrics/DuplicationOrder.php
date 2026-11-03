<?php

declare(strict_types=1);

namespace Trellis\Metrics;

/**
 * Port of src/metrics/duplication-order.ts — preserve the old stable-sort tie
 * order without using hashes to detect clones.
 *
 * The legacy engine discovered groups by first-seen 100-token hash bucket,
 * then by the first maximal pair's positions. Only ordinal compatibility uses
 * that key; suffix/LCP content and context checks remain authoritative. It
 * scans windows and group offsets, and finds the earliest representative's
 * partner using contexts; it never expands pairs or uses hashes as
 * clone-equivalence proof.
 *
 * The rolling hash is upstream's 32-bit polynomial (`Math.imul` by 31,
 * wrapping), computed here in the unsigned 32-bit residue ring — identical
 * values to upstream's `hash >>> 0`.
 */
final class DuplicationOrder
{
    private const MASK = 0xFFFFFFFF;

    /**
     * Sort every same-length raw group list by the legacy discovery key
     * (stable for equal keys).
     *
     * @param array<int, list<RawGroup>> $groups
     * @param list<TokenStream> $streams
     */
    public static function orderRawGroups(array &$groups, array $streams, RankedTokens $data, DuplicationWork $work): void
    {
        [$hashes, $first] = self::windowOrders($streams, $data, $work);
        foreach ($groups as $length => $sameLength) {
            $work->charge();
            foreach ($sameLength as $group) {
                $work->reserve(3);
                $group->order = self::groupOrder($group, $data, $hashes, $first, $work);
            }
            usort($sameLength, static function (RawGroup $a, RawGroup $b) use ($work): int {
                $work->charge(7);
                /** @var array{0: int, 1: int, 2: int} $x every group's order was set above */
                $x = $a->order;
                /** @var array{0: int, 1: int, 2: int} $y */
                $y = $b->order;

                return ($x[0] <=> $y[0]) ?: (($x[1] <=> $y[1]) ?: ($x[2] <=> $y[2]));
            });
            foreach ($sameLength as $group) {
                $group->order = null;
            }
            $work->release(count($sameLength) * 3);
            $groups[$length] = $sameLength;
        }
        $work->release(count($data->tokens) + count($first) * 2);
        $work->checkpoint();
    }

    /** `31 ** DUPLICATION_MIN_TOKENS` mod 2^32. */
    private static function windowFactor(DuplicationWork $work): int
    {
        $factor = 1;
        $work->charge(Duplication::DUPLICATION_MIN_TOKENS);
        for ($i = 0; $i < Duplication::DUPLICATION_MIN_TOKENS; $i++) {
            $factor = ($factor * 31) & self::MASK;
        }

        return $factor;
    }

    /**
     * Every 100-token window hash (by window start in the concatenated
     * stream) and the first-seen start of every distinct hash.
     *
     * @param list<TokenStream> $streams
     * @return array{0: array<int, int>, 1: array<int, int>}
     */
    private static function windowOrders(array $streams, RankedTokens $data, DuplicationWork $work): array
    {
        $hashes = $work->array(count($data->tokens));
        $first = [];
        $factor = self::windowFactor($work);
        $factorLow = $factor & 0xFFFF;
        $factorHigh = $factor >> 16;
        $window = Duplication::DUPLICATION_MIN_TOKENS;
        foreach ($streams as $file => $stream) {
            $work->charge();
            $kinds = $stream->kinds;
            $count = count($kinds);
            $base = $data->fileStart[$file] + 1 - $window;
            $hash = 0;
            $paid = 0;
            for ($index = 0; $index < $count; $index++) {
                if ($index === $paid) {
                    $paid = $work->prepay($index, $count, 6);
                }
                $hash = ($hash * 31 + $kinds[$index]) & self::MASK;
                if ($index >= $window) {
                    // The dropped term kind * 31^100 mod 2^32, split in 16-bit halves (no 64-bit overflow).
                    $dropped = $kinds[$index - $window];
                    $hash = ($hash - (($dropped * $factorLow) + ((($dropped * $factorHigh) & 0xFFFF) << 16))) & self::MASK;
                }
                if ($index + 1 < $window) {
                    continue;
                }
                $position = $base + $index;
                $hashes[$position] = $hash;
                if (!isset($first[$hash])) {
                    $work->reserve(2);
                    $first[$hash] = $position;
                }
            }
        }

        return [$hashes, $first];
    }

    private static function leftContext(int $start, int $file, RankedTokens $data): int
    {
        return $start === $data->fileStart[$file] ? -$file - 1 : $data->tokens[$start - 1];
    }

    /** Earliest member differing from the representative on both sides (`PHP_INT_MAX` when none). */
    private static function firstPartner(RawGroup $group, RankedTokens $data, DuplicationWork $work): int
    {
        $repLeft = self::leftContext($group->repStart, $group->repFile, $data);
        $repRight = $data->tokens[$group->repStart + $group->length];
        $partner = PHP_INT_MAX;
        $work->charge(6 * count($group->members));
        foreach ($group->members as $start => $file) {
            if (self::leftContext($start, $file, $data) !== $repLeft && $data->tokens[$start + $group->length] !== $repRight) {
                $partner = min($partner, $start);
            }
        }

        return $partner;
    }

    /**
     * @param array<int, int> $hashes
     * @param array<int, int> $first
     * @return array{0: int, 1: int, 2: int}
     */
    private static function groupOrder(RawGroup $group, RankedTokens $data, array $hashes, array $first, DuplicationWork $work): array
    {
        $bucket = PHP_INT_MAX;
        $offset = 0;
        $windows = $group->length - Duplication::DUPLICATION_MIN_TOKENS + 1;
        $paid = 0;
        for ($i = 0; $i < $windows; $i++) {
            if ($i === $paid) {
                $paid = $work->prepay($i, $windows, 3);
            }
            $order = $first[$hashes[$group->repStart + $i]];
            if ($order < $bucket) {
                $bucket = $order;
                $offset = $i;
            }
        }
        $partner = self::firstPartner($group, $data, $work);

        return [$bucket, $group->repStart + $offset, $partner === PHP_INT_MAX ? PHP_INT_MAX : $partner + $offset];
    }
}
