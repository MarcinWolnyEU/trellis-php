<?php

declare(strict_types=1);

namespace Trellis\Metrics;

use Trellis\Support\Num;

/**
 * Port of src/metrics/erosion.ts — structural erosion math (SPEC §5.2), pure
 * functions, no AST.
 *
 * Erosion weights complexity by size so a huge tangled function outranks a
 * tiny tangled one:
 *
 * - **Function mass** = `CC × sqrt(SLOC)`.
 * - **Eroded mass** = the mass of functions with `CC > EROSION_CC_THRESHOLD`
 *   (threshold 10, SPEC §5.2 "CC > 10" — strictly greater).
 * - **Eroded mass share** = `Σ eroded mass / Σ mass` over a scope; `null`
 *   when the scope has no mass (a 0/0 ratio is `not-applicable`, never 0).
 *
 * Aggregation from functions → packages → repo scope **sums masses**; a
 * scope's share is computed from the summed masses, never by averaging
 * package shares (a big package's erosion must not be diluted by tiny ones).
 *
 * Shapes (see {@see Types}): MassContribution `['mass' => float|int, 'eroded' => bool]`
 * — one function's contribution to a mass aggregate.
 */
final class Erosion
{
    /** Function mass: `CC × sqrt(SLOC)` (SPEC §5.2). */
    public static function functionMass(int|float $cc, int|float $sloc): float
    {
        return $cc * sqrt($sloc);
    }

    /** True when `$cc` exceeds the erosion threshold (strictly greater than 10). */
    public static function isEroded(int|float $cc): bool
    {
        return $cc > Types::EROSION_CC_THRESHOLD;
    }

    /**
     * Deterministic decimal rounding for emitted values (3 decimals for masses,
     * 6 for ratios), so reported numbers are stable and hand-checkable. Ranking
     * always uses the unrounded values.
     *
     * Exactly `Math.round(value * 10 ** decimals) / 10 ** decimals`: half
     * rounds toward +∞ ({@see Num::roundHalfUp()}, never PHP `round()`). The
     * result is an `int` when the quotient is integral (PHP `int / int`), so
     * `roundTo(2.0, 3)` is `2` — JSON prints the same either way. Non-finite
     * input passes through (`Math.round(±Infinity)` / `NaN` are themselves);
     * a scaled value at or beyond 2^52 is already integral and is not
     * re-rounded (avoids an int overflow in the cast).
     */
    public static function roundTo(float|int $value, int $decimals): float|int
    {
        $factor = 10 ** $decimals;
        $scaled = $value * $factor;
        if (is_float($scaled) && !is_finite($scaled)) {
            return $scaled / $factor;
        }
        if (abs($scaled) >= 2 ** 52) {
            return $scaled / $factor;
        }

        return Num::roundHalfUp($scaled) / $factor;
    }

    /**
     * Nearest-rank percentile of an ascending-sorted sample: `p50` of
     * `[1,2,3,4]` is the value at rank `ceil(0.5 × 4) = 2`, i.e. `2`. Returns
     * `null` for an empty sample (documented not-applicable state, SPEC §5.1).
     *
     * @param list<int|float> $sortedAsc
     */
    public static function nearestRank(array $sortedAsc, int|float $percentile): int|float|null
    {
        $n = count($sortedAsc);
        if ($n === 0) {
            return null;
        }
        $rank = max(1, (int) ceil(($percentile / 100) * $n));

        return $sortedAsc[$rank - 1] ?? null;
    }

    /**
     * The p50/p90/max distribution of a CC sample; `null` when empty.
     *
     * @param list<int|float> $ccValues
     * @return array{p50: int|float, p90: int|float, max: int|float}|null
     */
    public static function ccDistribution(array $ccValues): ?array
    {
        if ($ccValues === []) {
            return null;
        }
        $sorted = array_values($ccValues);
        usort($sorted, static fn(int|float $a, int|float $b): int => $a <=> $b);
        $p50 = self::nearestRank($sorted, 50);
        $p90 = self::nearestRank($sorted, 90);
        $max = $sorted[count($sorted) - 1];
        if ($p50 === null || $p90 === null) {
            return null;
        }

        return ['p50' => $p50, 'p90' => $p90, 'max' => $max];
    }

    /**
     * Sum masses into a MassAggregate (see the class docblock: summed masses,
     * share from the sums — never averaged percentages).
     *
     * @param list<array{mass: float|int, eroded: bool}> $contributions
     * @return array{files: int, sloc: int, functionCount: int, mass: float|int, erodedMass: float|int, erodedCount: int, erodedShare: float|int|null}
     */
    public static function aggregateMass(int $files, int $sloc, array $contributions): array
    {
        $mass = 0;
        $erodedMass = 0;
        $erodedCount = 0;
        foreach ($contributions as $contribution) {
            $mass += $contribution['mass'];
            if ($contribution['eroded']) {
                $erodedMass += $contribution['mass'];
                $erodedCount += 1;
            }
        }

        return [
            'files' => $files,
            'sloc' => $sloc,
            'functionCount' => count($contributions),
            'mass' => $mass,
            'erodedMass' => $erodedMass,
            'erodedCount' => $erodedCount,
            'erodedShare' => (float) $mass === 0.0 ? null : $erodedMass / $mass,
        ];
    }

    /**
     * Sum function-level aggregates into one package aggregate. Package
     * `sloc`/`files` come from file-level counts, so overlapping function
     * ranges never inflate them.
     *
     * @param list<array{mass: float|int, eroded: bool}> $contributions
     * @return array{packagePath: string, files: int, sloc: int, functionCount: int, mass: float|int, erodedMass: float|int, erodedCount: int, erodedShare: float|int|null}
     */
    public static function packageAggregate(string $packagePath, int $files, int $sloc, array $contributions): array
    {
        return ['packagePath' => $packagePath] + self::aggregateMass($files, $sloc, $contributions);
    }
}
