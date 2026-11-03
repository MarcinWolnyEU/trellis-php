<?php

declare(strict_types=1);

namespace Trellis\Compare;

use Trellis\Contract\Version;

/**
 * Port of src/compare/compare.ts — baseline comparison of two §6.4 report
 * artifacts (SPEC §9, trellis-942c; per-basis compatibility — plan `pl-43c5`
 * step 6, trellis-bd0c).
 *
 * {@see self::compareReports()} is a pure function over two already-validated
 * reports — no Git, no SQLite, no filesystem. Loading the artifacts lives in
 * {@see Load}; policy evaluation lives in {@see Policy}. Compatibility is
 * evaluated **per basis** (§16.6), never per whole report:
 *
 * - the **scored basis** (`compatibility`, from {@see Compatibility}) gates
 *   the native index, raw-metric and finding deltas: analyzer/scoring
 *   versions, scored metric catalogs, supplied configurations, and the
 *   scored analyses' recorded measurement semantics. Incompatible pairs
 *   fail closed — `comparable: false`, no deltas computed, never silently
 *   compared. Advisory-only provider changes never enter this basis.
 * - the **evidence basis** (`evidence`, from {@see Evidence}) is assessed
 *   independently per carried provider: identical producer/scope semantics
 *   compare (a changed source revision is the expected input, caveated),
 *   and a changed provider/parser/options/selection basis is an explicit
 *   noncomparable dimension — never fictitious deltas or finding churn.
 *
 * The two bases are independent in both directions: an incompatible scored
 * pair still carries its per-provider evidence verdicts, and a
 * noncomparable provider dimension never fragments the native score
 * comparison. Pre-provider (schema 1.0.0) artifacts compare with each other
 * under their original interpretation, and a 1.0.0 ↔ 1.1.0 pair compares
 * the scored basis explicitly (`schema-span` caveat) while the pre-provider
 * side's provider evidence reads as unrequested — never a regression.
 *
 * `ReportComparison` shape (upstream key order):
 * `{compatibility, evidence}` when the scored basis is incompatible, else
 * `{compatibility, evidence, score, metrics, findings}` — `score` a
 * {@see Diff} `ScoreDelta`, `metrics` the per-metric deltas over the union
 * of metric ids on either report (advisory additions/removals appear with a
 * `null` side), sorted by id, and `findings` the three-way classification.
 */
final class Compare
{
    /**
     * Compare two validated §6.4 reports (see the class docblock for the
     * per-basis compatibility and matching rules). Pure: no I/O of any kind.
     *
     * @param array<string, mixed> $baseline
     * @param array<string, mixed> $current
     * @param array{baselineConfig?: array<string, mixed>, currentConfig?: array<string, mixed>} $options
     * @return array<string, mixed>
     */
    public static function compareReports(array $baseline, array $current, array $options = []): array
    {
        $compatibility = Compatibility::assessScoredBasis($baseline, $current, $options);
        // Evidence verdicts are only decidable over readable schema versions; an
        // uninterpretable pair carries its hard refusal and no evidence at all.
        $readable = Version::isSupportedSchemaVersion($baseline['schemaVersion'])
            && Version::isSupportedSchemaVersion($current['schemaVersion']);
        $evidence = $readable ? Evidence::compareEvidence($baseline, $current) : ['providers' => []];
        if (!$compatibility['comparable']) {
            return ['compatibility' => $compatibility, 'evidence' => $evidence];
        }

        return [
            'compatibility' => $compatibility,
            'evidence' => $evidence,
            'score' => [
                'baseline' => $baseline['score']['index'],
                'current' => $current['score']['index'],
                'delta' => $current['score']['index'] - $baseline['score']['index'],
            ],
            'metrics' => Diff::compareMetrics($baseline, $current),
            'findings' => Diff::compareFindings($baseline['findings'], $current['findings']),
        ];
    }
}
