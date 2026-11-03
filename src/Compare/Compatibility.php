<?php

declare(strict_types=1);

namespace Trellis\Compare;

use stdClass;
use Trellis\Contract\Report;
use Trellis\Contract\Version;
use Trellis\Support\Json;

/**
 * Port of src/compare/compatibility.ts — scored-basis compatibility (SPEC
 * §3.5, §9, §16.6 — plan `pl-43c5` step 6, trellis-bd0c).
 *
 * The **scored basis** is what the native sloppiness index and its raw
 * metrics/findings are computed from, and it is evaluated separately from
 * the advisory evidence basis ({@see Evidence}): advisory-only changes —
 * adding, removing, or upgrading an optional provider — can never make
 * two otherwise-compatible reports incompatible here (§16.6).
 *
 * Hard incompatibilities (fail closed, §9 — no score/metric/finding deltas
 * are ever silently computed):
 *
 * - `schema-version` — a side's version is not one this trellis reads
 *   (artifact loading rejects these earlier; kept as a defensive refusal),
 *   or an identity-bearing 1.2.0 report is paired with a historical schema;
 * - `analyzer-version` — the trellis releases differ;
 * - `scoring-version` — the formula versions differ, so the indices are
 *   not on one scale;
 * - `metric-set` — the **scored** metric catalogs differ. Pre-provider
 *   (1.0.0) reports read under their original interpretation (every metric
 *   is a score input); on evidence-carrying reports the catalog is
 *   the metrics owned by the declared **scored** analyses, so adding or
 *   removing an *advisory* analysis never trips this (§16.6);
 * - `configuration` — both source configurations were supplied and their
 *   `exclude`/`classify` semantics differ;
 * - `scored-measurement` — a scored analysis's **recorded** producer
 *   semantics differ (pinned tool/adapter version, mode, provider options,
 *   parser, normalized options) even when the version triple matches: the
 *   core version alone never establishes comparable measurements;
 * - `scoring-basis` — on an evidence-carrying pair the declared scored
 *   analysis sets differ, so the score's inputs are not the same set.
 *
 * Caveats (the comparison proceeds, explicitly):
 *
 * - `schema-span` — a 1.0.0 ↔ 1.1.0 pair: the pre-provider side predates
 *   the evidence area, so provider evidence is not compared on that side
 *   (it reads as unrequested), while the scored measurement body is
 *   unchanged between these additive versions and still compares;
 * - `configuration-unverifiable` — configurations were not supplied;
 * - `source-scope-changed` — the covered populations differ (normal code
 *   growth, or exclusion drift); a changed source revision is the expected
 *   input of a comparison, never a refusal.
 *
 * Shapes: `CompatibilityIssue` = `{code, message}` (`code` one of
 * {@see self::ISSUE_CODES}); `ComparisonCompatibility` = `{comparable,
 * issues, caveats}`. `CompareOptions` = `{baselineConfig?, currentConfig?}`
 * (parsed audit configurations): configuration semantics are part of
 * comparability (§3.5) but are not carried on the §6.4 report, so they are
 * decidable only when BOTH are supplied; then a difference in
 * `exclude`/`classify` is a hard `configuration` incompatibility. When either
 * is absent the comparison proceeds with a `configuration-unverifiable`
 * caveat.
 */
final class Compatibility
{
    /** Every compatibility fact code (hard issues and caveats). */
    public const ISSUE_CODES = [
        'schema-version',
        'schema-span',
        'analyzer-version',
        'scoring-version',
        'metric-set',
        'configuration',
        'configuration-unverifiable',
        'source-scope-changed',
        'scored-measurement',
        'scoring-basis',
    ];

    /**
     * Sorted unique strings (`[...new Set(values)].sort()`).
     *
     * @param list<string> $values
     * @return list<string>
     */
    private static function sortedUnique(array $values): array
    {
        $unique = array_values(array_unique(array_map('strval', $values)));
        usort($unique, strcmp(...));

        return $unique;
    }

    /**
     * The scored metric catalog (§16.6): the metric ids the score is computed
     * from. Pre-provider reports read under their original interpretation —
     * every metric is a score input; evidence-carrying reports declare the
     * catalog through the scored analyses' ownership.
     *
     * @param array<string, mixed> $report
     * @return list<string>
     */
    private static function scoredMetricIds(array $report): array
    {
        if ($report['schemaVersion'] === Version::PRE_PROVIDER_SCHEMA_VERSION) {
            return self::sortedUnique(array_keys(self::entries($report['metrics'])));
        }
        $ids = [];
        foreach (Report::carriedAnalyses($report) as $analysis) {
            if ($analysis['scoring'] === 'scored') {
                array_push($ids, ...$analysis['metricIds']);
            }
        }

        return self::sortedUnique($ids);
    }

    /**
     * The scored analyses of one evidence-carrying report that recorded an
     * analysis identity, keyed by provider id.
     *
     * @param array<string, mixed> $report
     * @return array<string, array{provider: array<string, mixed>, analysis: array<string, mixed>}>
     */
    private static function scoredProducers(array $report): array
    {
        $producers = [];
        foreach (Report::carriedAnalyses($report) as $analysis) {
            if ($analysis['scoring'] !== 'scored' || !array_key_exists('analysis', $analysis)) {
                continue;
            }
            $producers[$analysis['provider']['id']] = [
                'provider' => $analysis['provider'],
                'analysis' => $analysis['analysis'],
            ];
        }

        return $producers;
    }

    /**
     * The ids of every analysis a report declares as scored — the score's
     * declared inputs (§16.5).
     *
     * @param array<string, mixed> $report
     * @return list<string>
     */
    private static function scoredAnalysisIds(array $report): array
    {
        $ids = [];
        foreach (Report::carriedAnalyses($report) as $analysis) {
            if ($analysis['scoring'] === 'scored') {
                $ids[] = $analysis['provider']['id'];
            }
        }
        usort($ids, strcmp(...));

        return $ids;
    }

    /**
     * A stable fingerprint of the scored/covered source scope (SPEC §3.1).
     */
    private static function coverageFingerprint(mixed $coverage): string
    {
        $scopes = [];
        foreach (self::entries($coverage) as $scope => $entry) {
            $scopes[] = [(string) $scope, $entry['files'], $entry['sloc'] ?? null];
        }
        usort($scopes, static fn(array $a, array $b): int => strcmp($a[0], $b[0]));

        return Json::encode($scopes);
    }

    /**
     * Do two source configurations describe the same exclusion/classification
     * semantics?
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private static function sameSourceSemantics(array $a, array $b): bool
    {
        $excludes = static function (array $config): string {
            $exclude = array_values($config['source']['exclude']);
            usort($exclude, strcmp(...));

            return Json::encode($exclude);
        };
        $classify = static fn(array $config): string => Json::encode(
            Json::object(self::entries($config['source']['classify'])),
        );

        return $excludes($a) === $excludes($b) && $classify($a) === $classify($b);
    }

    /**
     * The version facts (§3.5): a defensive hard refusal when a side's schema
     * version is unreadable, a `schema-span` caveat for a supported 1.0.0 ↔
     * 1.1.0 pair, and hard issues for identity-schema or analyzer/scoring
     * mismatches.
     *
     * @param array<string, mixed> $baseline
     * @param array<string, mixed> $current
     * @param list<array{code: string, message: string}> $issues
     * @param list<array{code: string, message: string}> $caveats
     */
    private static function versionFacts(array $baseline, array $current, array &$issues, array &$caveats): void
    {
        $before = $baseline['schemaVersion'];
        $after = $current['schemaVersion'];
        // A version this trellis cannot read cannot be interpreted at all — the
        // artifact loader rejects these earlier; kept as a defensive refusal that
        // never touches the evidence area of an uninterpretable report.
        if (!Version::isSupportedSchemaVersion($before) || !Version::isSupportedSchemaVersion($after)) {
            $issues[] = [
                'code' => 'schema-version',
                'message' => "a report's schema version is not one this trellis reads ({$before} vs {$after}): the reports cannot be interpreted under one contract",
            ];

            return;
        }
        if ($before !== $after) {
            if ($before === '1.2.0' || $after === '1.2.0') {
                $issues[] = [
                    'code' => 'schema-version',
                    'message' => 'scoped hotspot identity requires a fresh schema 1.2.0 baseline; historical schemas lack identity provenance',
                ];
            } else {
                $caveats[] = [
                    'code' => 'schema-span',
                    'message' => "schema versions differ ({$before} vs {$after}): the pre-provider side predates the evidence area, so its provider evidence reads as unrequested; the scored measurement body is unchanged between these versions",
                ];
            }
        }
        foreach ([
            ['analyzer-version', 'analyzer versions', 'analyzerVersion'],
            ['scoring-version', 'scoring versions', 'scoringVersion'],
        ] as [$code, $label, $key]) {
            if ($baseline[$key] !== $current[$key]) {
                $issues[] = [
                    'code' => $code,
                    'message' => "{$label} differ ({$baseline[$key]} vs {$current[$key]}): measurement semantics are not compatible",
                ];
            }
        }
    }

    /**
     * The scored-catalog fact (§16.6): the scored metric catalogs must match —
     * advisory additions never trip it.
     *
     * @param array<string, mixed> $baseline
     * @param array<string, mixed> $current
     * @return array{code: string, message: string}|null
     */
    private static function catalogIssue(array $baseline, array $current): ?array
    {
        $baselineCatalog = self::scoredMetricIds($baseline);
        $currentCatalog = self::scoredMetricIds($current);
        if ($baselineCatalog === $currentCatalog) {
            return null;
        }

        return [
            'code' => 'metric-set',
            'message' => 'the scored metric catalogs differ (' . count($baselineCatalog) . ' vs ' . count($currentCatalog)
                . ' metric ids): the two runs did not measure the same scored metric set',
        ];
    }

    /**
     * The configuration facts: a hard `configuration` issue when both supplied
     * and different, else the unverifiable caveat.
     *
     * @param array<string, mixed> $options
     * @param list<array{code: string, message: string}> $issues
     * @param list<array{code: string, message: string}> $caveats
     */
    private static function configurationFacts(array $options, array &$issues, array &$caveats): void
    {
        $baselineConfig = $options['baselineConfig'] ?? null;
        $currentConfig = $options['currentConfig'] ?? null;
        if ($baselineConfig === null || $currentConfig === null) {
            $caveats[] = [
                'code' => 'configuration-unverifiable',
                'message' => 'audit configurations were not supplied: configuration compatibility could not be verified',
            ];

            return;
        }
        if (!self::sameSourceSemantics($baselineConfig, $currentConfig)) {
            $issues[] = [
                'code' => 'configuration',
                'message' => 'source configurations differ (exclude/classify): the audits measured different source semantics',
            ];
        }
    }

    /**
     * Per measurement (§16.6): a scored analysis whose recorded producer
     * semantics changed is a changed scored measurement, whatever the core
     * versions say — only analyses recorded on both sides can be compared.
     *
     * @param array<string, mixed> $baseline
     * @param array<string, mixed> $current
     * @return list<array{code: string, message: string}>
     */
    private static function scoredMeasurementIssues(array $baseline, array $current): array
    {
        $baselineScored = self::scoredProducers($baseline);
        $currentScored = self::scoredProducers($current);
        $issues = [];
        foreach (self::sortedUnique([...array_keys($baselineScored), ...array_keys($currentScored)]) as $id) {
            $before = $baselineScored[$id] ?? null;
            $after = $currentScored[$id] ?? null;
            if ($before === null || $after === null) {
                continue;
            }
            $differences = Evidence::producerSemanticsDifferences($before, $after);
            if ($differences !== []) {
                $issues[] = [
                    'code' => 'scored-measurement',
                    'message' => "scored analysis \"{$id}\" records different measurement semantics: " . implode(
                        '; ',
                        array_map(static fn(array $difference): string => $difference['message'], $differences),
                    ),
                ];
            }
        }

        return $issues;
    }

    /**
     * The declared scored-inputs fact (evidence-carrying pairs — pre-provider
     * reports declare none).
     *
     * @param array<string, mixed> $baseline
     * @param array<string, mixed> $current
     * @return array{code: string, message: string}|null
     */
    private static function scoringBasisIssue(array $baseline, array $current): ?array
    {
        if (
            $baseline['schemaVersion'] === Version::PRE_PROVIDER_SCHEMA_VERSION
            || $current['schemaVersion'] === Version::PRE_PROVIDER_SCHEMA_VERSION
        ) {
            return null;
        }
        $baselineIds = self::scoredAnalysisIds($baseline);
        $currentIds = self::scoredAnalysisIds($current);
        if ($baselineIds === $currentIds) {
            return null;
        }
        $label = static fn(array $ids): string => $ids === [] ? 'none' : implode(', ', $ids);

        return [
            'code' => 'scoring-basis',
            'message' => 'the declared scored analyses differ (' . $label($baselineIds) . ' vs ' . $label($currentIds)
                . "): the score's inputs are not the same set",
        ];
    }

    /**
     * Assess the scored-basis compatibility of two validated reports (see the
     * class docblock): the hard issues that fail the comparison closed, and
     * the caveats an otherwise-proceeded comparison must carry. Pure; the
     * evidence basis is assessed independently and never consulted here.
     *
     * @param array<string, mixed> $baseline
     * @param array<string, mixed> $current
     * @param array{baselineConfig?: array<string, mixed>, currentConfig?: array<string, mixed>} $options
     * @return array{comparable: bool, issues: list<array{code: string, message: string}>, caveats: list<array{code: string, message: string}>}
     */
    public static function assessScoredBasis(array $baseline, array $current, array $options = []): array
    {
        $issues = [];
        $caveats = [];

        self::versionFacts($baseline, $current, $issues, $caveats);
        if ($issues !== []) {
            return ['comparable' => false, 'issues' => $issues, 'caveats' => $caveats];
        }

        $catalog = self::catalogIssue($baseline, $current);
        if ($catalog !== null) {
            $issues[] = $catalog;
        }
        self::configurationFacts($options, $issues, $caveats);

        if (self::coverageFingerprint($baseline['sourceCoverage']) !== self::coverageFingerprint($current['sourceCoverage'])) {
            $caveats[] = [
                'code' => 'source-scope-changed',
                'message' => 'source coverage differs between the two reports: the compared populations are not identical',
            ];
        }

        array_push($issues, ...self::scoredMeasurementIssues($baseline, $current));
        $scoringBasis = self::scoringBasisIssue($baseline, $current);
        if ($scoringBasis !== null) {
            $issues[] = $scoringBasis;
        }

        return ['comparable' => $issues === [], 'issues' => $issues, 'caveats' => $caveats];
    }

    /**
     * A map that may arrive as `stdClass` (a dumped value) as a plain array.
     *
     * @return array<array-key, mixed>
     */
    private static function entries(mixed $map): array
    {
        return $map instanceof stdClass ? get_object_vars($map) : (array) $map;
    }
}
