<?php

declare(strict_types=1);

namespace Trellis\Scoring;

use InvalidArgumentException;
use Trellis\Support\Num;

/**
 * Port of src/scoring/sloppiness.ts (SPEC §7, trellis-00d5) — the provisional
 * sloppiness score: a pure function of the contract `MetricValue`s emitted by
 * the analyzers (`src/Metrics/`). No filesystem, no configuration, no
 * safeguard results: same metrics in ⇒ byte-equal score out (SPEC §3.5), and
 * policy budgets can never mutate the versioned weights
 * ({@see Formula::SCORING_FORMULA}, §6.5).
 *
 * Rules implemented here (all documented in SPEC §7.1):
 *
 * - Only the **production** source set is scored; test-set metrics never
 *   offset production debt. Import cycles are repo-level by construction.
 * - Every contribution is traceable: each dimension lists the raw metric
 *   ids, values, saturation thresholds, and blend shares that produced its
 *   points, and the contract `score` view references only metrics present
 *   in the input (§6.4 invariant).
 * - **Missing analysis is never zero debt**: a dimension whose required
 *   metrics are `incomplete`, `unsupported`, or absent scores at its full
 *   weight (worst case), and the headline is flagged `partial` — an
 *   apparently complete score is never published from partial analysis
 *   (§3.4). A `not-applicable` ratio with complete zero counts is a
 *   genuinely empty scope and scores 0; the companion count term (always
 *   finite when measured) independently confirms zero debt.
 * - `partial` is true when any input metric is `incomplete` or any required
 *   metric is absent. Callers pass the full analyzer metric set; the report
 *   assembler must emit every metric so the §6.4 invariant (`partial` equals
 *   the report's completeness rollup) holds.
 * - The formula consumes only summed-mass repo metrics (§5.2 numerator/
 *   denominator sums). Per-package ratios in metric `detail` are
 *   explanatory and are never averaged into the index.
 *
 * Data shapes (plain arrays, upstream key order):
 *
 * - ScoredTerm: the formula term (`metricId`, `countScale`|`saturatesAt`,
 *   `share`) + `present` (false when the metric was absent), `state` (the
 *   metric's analysis state or `missing`), `rawValue` (the raw value
 *   consumed, or `null`), `normalized` (exact 0–100 float; 100 on
 *   missing/incomplete — never zero debt).
 * - DimensionScore: `dimension`, `weight`, `state` (`scored` | `degraded`),
 *   `normalized` (exact 0–100 before weighting), `exactPoints`
 *   (`weight × normalized`), `points` (apportioned integer; all dimensions
 *   sum exactly to the index), `metricIds` (present inputs, sorted), `terms`,
 *   `explanation` (deterministic trace from raw metrics to points).
 * - SloppinessScore: `scoringVersion`, `provisional: true`,
 *   `direction: 'lower-is-better'`, `index` (0–100 int — LOWER IS BETTER,
 *   never a percentage of bad code), `partial`, `missing` (absent required
 *   ids, sorted), `dimensions` (sorted by id), `score` (the contract §6.4
 *   `{index, direction, partial, contributions: [{dimension, points,
 *   metricIds}]}`).
 *
 * @phpstan-import-type FormulaTerm from Formula
 * @phpstan-import-type FormulaDimension from Formula
 * @phpstan-type MetricValue array{id: string, state: string, unit: string, value?: int|float, numerator?: int|float, denominator?: int|float, reason?: string, detail?: array<string, mixed>}
 * @phpstan-type ScoredTerm array{metricId: string, countScale?: int, saturatesAt?: float, share: float, present: bool, state: string, rawValue: int|float|null, normalized: float}
 * @phpstan-type DimensionScore array{dimension: string, weight: float, state: string, normalized: float, exactPoints: float, points: int, metricIds: list<string>, terms: list<ScoredTerm>, explanation: string}
 * @phpstan-type ScoreContribution array{dimension: string, points: int, metricIds: list<string>}
 * @phpstan-type Score array{index: int, direction: string, partial: bool, contributions: list<ScoreContribution>}
 * @phpstan-type SloppinessScore array{scoringVersion: string, provisional: true, direction: string, index: int, partial: bool, missing: list<string>, dimensions: list<DimensionScore>, score: Score}
 */
final class Sloppiness
{
    /**
     * Score the sloppiness index from raw contract metrics (see the class
     * docblock for the rules). Pure and synchronous; the input order does not
     * affect the result. Throws when the input carries duplicate metric ids —
     * a caller bug the deterministic pipeline must never paper over.
     *
     * @param list<MetricValue> $metrics
     * @return SloppinessScore
     */
    public static function scoreSloppiness(array $metrics): array
    {
        $byId = self::metricsById($metrics);
        $scored = array_map(
            static fn(array $dimension): array => self::scoreDimension($dimension, $byId),
            Formula::SCORING_FORMULA['dimensions'],
        );
        usort($scored, static fn(array $a, array $b): int => strcmp($a['dimension'], $b['dimension']) < 0 ? -1 : 1);
        $missing = self::missingMetricIds($scored);
        $partial = $missing !== [] || self::anyIncomplete($metrics);
        $total = 0.0;
        foreach ($scored as $dimension) {
            $total += $dimension['exactPoints'];
        }
        $index = min(100, max(0, Formula::roundHalfUp($total)));
        $dimensions = self::withApportionedPoints($scored, $total);

        return [
            'scoringVersion' => Formula::SCORING_VERSION,
            'provisional' => true,
            'direction' => 'lower-is-better',
            'index' => $index,
            'partial' => $partial,
            'missing' => $missing,
            'dimensions' => $dimensions,
            'score' => [
                'index' => $index,
                'direction' => 'lower-is-better',
                'partial' => $partial,
                'contributions' => array_map(
                    static fn(array $dimension): array => [
                        'dimension' => $dimension['dimension'],
                        'points' => $dimension['points'],
                        'metricIds' => $dimension['metricIds'],
                    ],
                    $dimensions,
                ),
            ],
        ];
    }

    /**
     * Index the input by metric id; a duplicate id is a caller bug and throws.
     *
     * @param list<MetricValue> $metrics
     * @return array<string, MetricValue>
     */
    private static function metricsById(array $metrics): array
    {
        $byId = [];
        foreach ($metrics as $metric) {
            if (array_key_exists($metric['id'], $byId)) {
                throw new InvalidArgumentException(sprintf('duplicate metric id "%s" in scoring input', $metric['id']));
            }
            $byId[$metric['id']] = $metric;
        }

        return $byId;
    }

    /**
     * The required metric ids absent from the input, sorted.
     *
     * @param list<DimensionScore> $scored
     * @return list<string>
     */
    private static function missingMetricIds(array $scored): array
    {
        $missing = [];
        foreach ($scored as $dimension) {
            foreach ($dimension['terms'] as $term) {
                if (!$term['present']) {
                    $missing[] = $term['metricId'];
                }
            }
        }
        usort($missing, strcmp(...));

        return $missing;
    }

    /**
     * Whether any input metric is `incomplete` (the score is then `partial`).
     *
     * @param list<MetricValue> $metrics
     */
    private static function anyIncomplete(array $metrics): bool
    {
        foreach ($metrics as $metric) {
            if ($metric['state'] === 'incomplete') {
                return true;
            }
        }

        return false;
    }

    /**
     * The scored dimensions with their integer `points` apportioned from the
     * exact total, so all dimensions sum exactly to the index.
     *
     * @param list<DimensionScore> $scored
     * @return list<DimensionScore>
     */
    private static function withApportionedPoints(array $scored, float $total): array
    {
        $apportioned = Formula::apportionPoints(
            $total,
            array_map(
                static fn(array $dimension): array => ['key' => $dimension['dimension'], 'exact' => $dimension['exactPoints']],
                $scored,
            ),
        );
        $dimensions = [];
        foreach ($scored as $dimension) {
            $dimension['points'] = $apportioned[$dimension['dimension']] ?? 0;
            $dimensions[] = $dimension;
        }

        return $dimensions;
    }

    /**
     * Score one dimension from the metric lookup.
     *
     * @param FormulaDimension $dimension
     * @param array<string, MetricValue> $byId
     * @return DimensionScore
     */
    private static function scoreDimension(array $dimension, array $byId): array
    {
        $terms = array_map(
            static fn(array $term): array => self::scoreTerm($term, $byId[$term['metricId']] ?? null),
            $dimension['terms'],
        );
        $degraded = false;
        foreach ($terms as $term) {
            if ($term['state'] !== 'complete' && $term['state'] !== 'not-applicable') {
                $degraded = true;
            }
        }
        $normalized = 100.0;
        if (!$degraded) {
            $normalized = 0.0;
            foreach ($terms as $term) {
                $normalized += $term['share'] * $term['normalized'];
            }
        }
        $explanation = $degraded
            ? self::degradedExplanation($dimension['dimension'], $terms)
            : sprintf(
                '%s = weight %s × normalized %s [%s]',
                $dimension['dimension'],
                Num::jsString($dimension['weight']),
                self::formatNumber($normalized),
                implode('; ', array_map(self::termTrace(...), $terms)),
            );
        $metricIds = [];
        foreach ($terms as $term) {
            if ($term['present']) {
                $metricIds[] = $term['metricId'];
            }
        }
        usort($metricIds, strcmp(...));

        return [
            'dimension' => $dimension['dimension'],
            'weight' => $dimension['weight'],
            'state' => $degraded ? 'degraded' : 'scored',
            'normalized' => $normalized,
            'exactPoints' => $dimension['weight'] * $normalized,
            'points' => 0, // filled by apportionment in scoreSloppiness
            'metricIds' => $metricIds,
            'terms' => $terms,
            'explanation' => $explanation,
        ];
    }

    /**
     * Score one term against its metric, under the documented state rules.
     *
     * @param FormulaTerm $term
     * @param MetricValue|null $metric
     * @return ScoredTerm
     */
    private static function scoreTerm(array $term, ?array $metric): array
    {
        if ($metric === null) {
            return $term + ['present' => false, 'state' => 'missing', 'rawValue' => null, 'normalized' => 100.0];
        }
        if ($metric['state'] === 'not-applicable') {
            return $term + ['present' => true, 'state' => $metric['state'], 'rawValue' => null, 'normalized' => 0.0];
        }
        if ($metric['state'] !== 'complete' || !isset($metric['value'])) {
            return $term + [
                'present' => true,
                'state' => $metric['state'],
                'rawValue' => $metric['value'] ?? null,
                'normalized' => 100.0,
            ];
        }
        $value = $metric['value'];

        return $term + [
            'present' => true,
            'state' => 'complete',
            'rawValue' => $value,
            'normalized' => array_key_exists('countScale', $term)
                ? Formula::normalizeCount($value, $term['countScale'])
                : Formula::normalizeTerm($value, $term['saturatesAt'] ?? 1.0),
        ];
    }

    /**
     * The deterministic per-term trace: `metricId value/saturation → normalized (×share)`.
     *
     * @param ScoredTerm $term
     */
    private static function termTrace(array $term): string
    {
        $raw = $term['rawValue'] === null ? $term['state'] : self::formatNumber($term['rawValue']);
        $shape = array_key_exists('countScale', $term)
            ? sprintf('bounded-log(%s, scale=%s)', $raw, Num::jsString($term['countScale']))
            : sprintf('%s/%s', $raw, self::formatNumber($term['saturatesAt'] ?? 0.0));

        return sprintf(
            '%s %s → %s (×%s)',
            $term['metricId'],
            $shape,
            self::formatNumber($term['normalized']),
            Num::jsString($term['share']),
        );
    }

    /**
     * The explanation for a degraded dimension (missing analysis is never zero debt).
     *
     * @param list<ScoredTerm> $terms
     */
    private static function degradedExplanation(string $dimension, array $terms): string
    {
        $causes = [];
        foreach ($terms as $term) {
            if ($term['state'] !== 'complete' && $term['state'] !== 'not-applicable') {
                $causes[] = $term['metricId'] . ' ' . $term['state'];
            }
        }

        return sprintf(
            '%s degraded (%s): scored at maximum 100 — missing analysis is never treated as zero debt',
            $dimension,
            implode(', ', $causes),
        );
    }

    /** Deterministic number formatting for explanations (≤6 decimal places): `String(Number(v.toFixed(6)))`. */
    private static function formatNumber(float|int $value): string
    {
        return Num::jsString((float) Num::toFixed((float) $value, 6));
    }
}
