<?php

declare(strict_types=1);

namespace Trellis\Scoring;

use Trellis\Contract\Version;
use Trellis\Support\Num;

/**
 * Port of src/scoring/formula.ts (SPEC §7, §7.1, trellis-00d5) — the
 * provisional sloppiness formula: versioned constants and pure math helpers.
 *
 * `SCORING_FORMULA` pins every normalization threshold, term share, and
 * dimension weight under {@see Formula::SCORING_VERSION}
 * (`0.2.0-provisional`). The formula is **provisional** pending calibration
 * against the fixed corpus (SPEC §14); any recalibration bumps the scoring
 * version and its test expectations together. The formula takes **no
 * configuration input**: policy budgets (SPEC §6.5) gate pass/fail and can
 * never mutate these weights, and the strict audit-config schema rejects
 * scoring keys outright.
 *
 * Fixed formula rules (SPEC §7):
 *
 * - The index scores the **production** source set only; test-set metrics
 *   are reported raw and never offset production debt (§3.1, §3.4).
 * - Overlapping signals (complexity, erosion, size) are grouped into one
 *   `complexity-erosion` dimension so the same underlying tangle is never
 *   penalized multiple times.
 * - Densities normalize linearly to saturation. Counts use a bounded log
 *   curve with no finite saturation; clean additions cannot dilute their
 *   contribution. Counts and densities retain equal shares (§3.4).
 * - Every term is non-decreasing in its raw metric and every weight is
 *   positive, so the index is monotonic: no code change that worsens a raw
 *   metric may improve the index.
 *
 * Arithmetic is IEEE-754 double; rounding is `roundHalfUp(x) = ⌊x + 0.5⌋`,
 * deterministic across runs and platforms ("stable rounding").
 *
 * A formula term is either a density saturation (`saturatesAt`) or an
 * absolute-count log scale (`countScale`), plus its blend share; the key that
 * is present tells the two apart (upstream's `"countScale" in term`).
 *
 * @phpstan-type FormulaTerm array{metricId: string, countScale?: int, saturatesAt?: float, share: float}
 * @phpstan-type FormulaDimension array{dimension: string, weight: float, terms: list<FormulaTerm>}
 * @phpstan-type ApportionPart array{key: string, exact: float|int}
 */
final class Formula
{
    /**
     * The scoring version these constants are pinned under (SPEC §3.5).
     *
     * Alias of the contract's {@see Version::SCORING_VERSION} (upstream
     * imports it from src/contract/version.ts); the contract owns the value.
     */
    public const SCORING_VERSION = Version::SCORING_VERSION;

    /**
     * The provisional formula constants (SPEC §7.1). Changing any number here
     * is a recalibration: bump {@see Formula::SCORING_VERSION} and the test
     * expectations in the same change.
     *
     * Shape: `{version, provisional: true, dimensions: [{dimension, weight,
     * terms: [{metricId, countScale|saturatesAt, share}]}]}`; dimension
     * weights sum to 1 and each dimension's term shares sum to 1.
     */
    public const SCORING_FORMULA = [
        'version' => self::SCORING_VERSION,
        'provisional' => true,
        'dimensions' => [
            [
                'dimension' => 'complexity-erosion',
                'weight' => 0.5,
                'terms' => [
                    ['metricId' => 'erosion.eroded-count.production', 'countScale' => 20, 'share' => 0.5],
                    ['metricId' => 'erosion.eroded-share.production', 'saturatesAt' => 0.25, 'share' => 0.5],
                ],
            ],
            [
                'dimension' => 'duplication',
                'weight' => 0.3,
                'terms' => [
                    ['metricId' => 'duplication.density.production', 'saturatesAt' => 0.15, 'share' => 0.5],
                    ['metricId' => 'duplication.groups.production', 'countScale' => 15, 'share' => 0.5],
                ],
            ],
            [
                'dimension' => 'import-cycle',
                'weight' => 0.2,
                'terms' => [
                    ['metricId' => 'import-cycle.density', 'saturatesAt' => 0.1, 'share' => 0.5],
                    ['metricId' => 'import-cycle.groups', 'countScale' => 5, 'share' => 0.5],
                ],
            ],
        ],
    ];

    /** Clamp to the unit interval. */
    public static function clamp01(float|int $value): float
    {
        if ($value <= 0) {
            return 0.0;
        }
        if ($value >= 1) {
            return 1.0;
        }

        return (float) $value;
    }

    /** Normalize a raw metric to 0–100 points: linear up to `saturatesAt`, clamped beyond. */
    public static function normalizeTerm(float|int $value, float|int $saturatesAt): float
    {
        return self::clamp01($value / $saturatesAt) * 100;
    }

    /** Bounded logarithmic count burden: no finite cap and no workspace-size denominator. */
    public static function normalizeCount(float|int $value, float|int $scale): float
    {
        $burden = log1p(max(0.0, (float) $value) / $scale);

        return (100 * $burden) / (1 + $burden);
    }

    /** Stable rounding: `⌊x + 0.5⌋` (round half up) over IEEE-754 doubles. */
    public static function roundHalfUp(float|int $value): int
    {
        // Upstream is literally `Math.floor(value + 0.5)` (SPEC §7.1), which
        // differs from `Math.round` (Num::roundHalfUp) at 0.49999999999999994.
        return (int) floor($value + 0.5);
    }

    /**
     * Largest-remainder apportionment: round `total` with
     * {@see Formula::roundHalfUp()}, floor every part, then hand the
     * remaining points to the largest fractional parts (ties by `key`
     * ascending, so the result is deterministic regardless of input order).
     * The returned integers sum **exactly** to the rounded total — reported
     * contributions always add up to the index.
     *
     * The result maps each part's key to its points, in input order (the
     * peer of upstream's insertion-ordered `Map`).
     *
     * @param list<ApportionPart> $parts
     * @return array<string, int>
     */
    public static function apportionPoints(float|int $total, array $parts): array
    {
        $target = self::roundHalfUp($total);
        $floored = 0;
        foreach ($parts as $part) {
            $floored += (int) floor($part['exact']);
        }
        $byFraction = $parts;
        usort($byFraction, static function (array $a, array $b): int {
            $fractionA = $a['exact'] - floor($a['exact']);
            $fractionB = $b['exact'] - floor($b['exact']);
            if ($fractionA !== $fractionB) {
                return $fractionB <=> $fractionA;
            }

            return strcmp($a['key'], $b['key']);
        });
        $apportioned = [];
        foreach ($parts as $part) {
            $apportioned[$part['key']] = (int) floor($part['exact']);
        }
        $left = max(0, $target - $floored);
        foreach ($byFraction as $part) {
            if ($left <= 0) {
                break;
            }
            $apportioned[$part['key']] = ($apportioned[$part['key']] ?? 0) + 1;
            $left -= 1;
        }

        return $apportioned;
    }
}
