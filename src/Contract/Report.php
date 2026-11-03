<?php

declare(strict_types=1);

namespace Trellis\Contract;

use Trellis\Contract\Schema\DiscriminatedUnionSchema;
use Trellis\Contract\Schema\ObjectSchema;
use Trellis\Contract\Schema\RefinementContext;
use Trellis\Contract\Schema\Schema;
use Trellis\Contract\Schema\SchemaCache;
use Trellis\Contract\Schema\Z;

/**
 * Port of src/contract/report.ts — audit report contract (SPEC §6.4, §16.6).
 *
 * The report carries the three §3.5 versions, source coverage, the rolled-up
 * completeness state, raw metrics (separate from score contributions), the
 * 0–100 sloppiness index (lower is better — never a percentage of bad code),
 * deterministically ordered findings, and safeguard evidence (never folded
 * into the score). Since schema `1.1.0` it also carries the **per-analysis
 * evidence area** (§6.6): every measured analysis's provenance/status plus
 * the declarations that keep completeness honest.
 *
 * Cross-field honesty invariants enforced here (SPEC §3.4, §6 intro, §16.2):
 *
 * - `completeness` must equal the rollup of metric states — a report with an
 *   `incomplete` metric can never claim to look `complete`. Provider states
 *   never roll into this native rollup (§16.2).
 * - Every score contribution must trace to metrics present on the report
 *   (§7: every point is traceable) — and, on evidence-carrying reports, to a
 *   **scored** analysis: advisory evidence never enters the score (§16.5).
 * - `metrics` map keys must equal the carried metric `id`s.
 *
 * Version-aware reading (§16.6): the contract is a discriminated union on
 * `schemaVersion`. Each supported version keeps its own interpretation:
 *
 * - **1.0.0 (pre-provider)** — the original report: no evidence area (a
 *   report claiming one is rejected, never relabeled), and `score.partial`
 *   is true exactly when the metric-state rollup is `incomplete`.
 * - **1.1.0 (evidence-carrying)** — overall evidence completeness
 *   (`evidence.completeness`) is **independent** from score completeness
 *   (`score.partial`, computed only from the declared scored inputs).
 * - **1.2.0 (scoped hotspots)** — requires explicit identified/ambiguous
 *   identity on native hotspots; all evidence/score rules remain unchanged.
 *
 * Unknown or newer-incompatible schema versions fail at the discriminator
 * with the supported versions named, instead of loading with guessed
 * semantics.
 *
 * Determinism (SPEC §3.5): the measurement payload excludes run metadata
 * (`run.auditedAt`, `run.durationMs`) from equality and fingerprint inputs —
 * use {@see self::measurementPayload()} to obtain it.
 */
final class Report
{
    /** Per-dimension points, traceable to the raw metrics that produced them (SPEC §7). */
    public static function scoreContribution(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'dimension' => Primitives::dottedId(),
            'points' => Primitives::finiteNumber()->min(0)->max(100),
            'metricIds' => Z::array(Primitives::dottedId()),
        ]));
    }

    public static function score(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'index' => Primitives::finiteNumber()->min(0)->max(100),
            'direction' => Z::literal('lower-is-better'),
            'partial' => Z::boolean(),
            'contributions' => Z::array(self::scoreContribution()),
        ]));
    }

    /** Where the audit ran. Commit identity, when present, is metadata only (§8). */
    public static function repoMetadata(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'root' => Z::string()->min(1),
            'identity' => Z::string()->min(1)->optional(),
        ]));
    }

    /**
     * Run metadata — timestamps and timings. Recorded for operators but NEVER
     * part of the deterministic measurement payload (§3.5).
     */
    public static function runMetadata(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'auditedAt' => Z::isoDatetime()->optional(),
            'durationMs' => Primitives::finiteNumber()->nonnegative()->optional(),
        ]));
    }

    /**
     * The measurement body every report version shares (everything but
     * `schemaVersion`), in upstream key order.
     *
     * @return array<string, Schema>
     */
    private static function reportBody(): array
    {
        return [
            'analyzerVersion' => Primitives::versionString(),
            'scoringVersion' => Primitives::versionString(),
            'repo' => self::repoMetadata(),
            'sourceCoverage' => Coverage::sourceCoverage(),
            'completeness' => Z::enum(['complete', 'incomplete']),
            'metrics' => Z::record(Primitives::dottedId(), Metric::metricValue()),
            'score' => self::score(),
            'findings' => Z::array(Finding::historicalFinding()),
            'safeguards' => Z::array(Safeguard::safeguardResult()),
            'run' => self::runMetadata()->optional(),
        ];
    }

    /**
     * Shared §6.4 honesty checks (every version): metric keys match their ids,
     * `completeness` equals the metric-state rollup (§3.3 — provider states
     * never roll in), and every contribution traces to a metric present on the
     * report (§7).
     *
     * @param array<string, mixed> $report
     */
    private static function validateMeasurementHonesty(array $report, RefinementContext $ctx): void
    {
        foreach ($report['metrics'] as $key => $metric) {
            $key = (string) $key;
            if ($key !== $metric['id']) {
                $ctx->addIssue("metrics key \"{$key}\" must equal the metric id \"{$metric['id']}\"", ['metrics', $key, 'id']);
            }
        }
        $rolledUp = States::rollUpCompleteness(array_map(
            static fn(array $metric): string => $metric['state'],
            array_values($report['metrics']),
        ));
        if ($report['completeness'] !== $rolledUp) {
            $ctx->addIssue(
                "completeness \"{$report['completeness']}\" does not match the metric-state rollup \"{$rolledUp}\"",
                ['completeness'],
            );
        }
        foreach ($report['score']['contributions'] as $i => $contribution) {
            foreach ($contribution['metricIds'] as $metricId) {
                if (!array_key_exists($metricId, $report['metrics'])) {
                    $ctx->addIssue(
                        "contribution \"{$contribution['dimension']}\" references unknown metric \"{$metricId}\"",
                        ['score', 'contributions', $i, 'metricIds'],
                    );
                }
            }
        }
    }

    /**
     * The pre-provider report (schema `1.0.0`, §16.6): the original §6.4
     * shape. Stored artifacts keep their original interpretation — no evidence
     * area (a report claiming one is rejected), and the headline folds
     * completeness: `score.partial` is true exactly when a metric is
     * incomplete.
     */
    public static function preProviderAuditReport(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'schemaVersion' => Z::literal(Version::PRE_PROVIDER_SCHEMA_VERSION),
            ...self::reportBody(),
        ])->superRefine(static function (array $report, RefinementContext $ctx): void {
            self::validateMeasurementHonesty($report, $ctx);
            if ($report['score']['partial'] !== ($report['completeness'] === 'incomplete')) {
                $ctx->addIssue('score.partial must be true exactly when a metric is incomplete', ['score', 'partial']);
            }
        }));
    }

    /**
     * Metric ownership: every native analysis entry declares the metric ids
     * it owns; each owned id must be present in the report's metrics map, each
     * map key must have exactly one owning entry, and no id may be owned
     * twice. Returns the ownership map (metric id → owning provider id and
     * scoring role) for the contributor checks.
     *
     * @param list<array<string, mixed>> $analyses
     * @param array<string, array<string, mixed>> $metrics
     * @return array<string, array{providerId: string, scoring: string}>
     */
    private static function validateMetricOwnership(array $analyses, array $metrics, RefinementContext $ctx): array
    {
        $owners = [];
        foreach ($analyses as $i => $analysis) {
            foreach ($analysis['metricIds'] as $metricId) {
                if (isset($owners[$metricId])) {
                    $ctx->addIssue(
                        "metric \"{$metricId}\" is owned by both \"{$owners[$metricId]['providerId']}\" and \"{$analysis['provider']['id']}\"",
                        ['evidence', 'analyses', $i, 'metricIds'],
                    );
                    continue;
                }
                $owners[$metricId] = ['providerId' => $analysis['provider']['id'], 'scoring' => $analysis['scoring']];
                if (!array_key_exists($metricId, $metrics)) {
                    $ctx->addIssue(
                        "analysis \"{$analysis['provider']['id']}\" owns metric \"{$metricId}\" which is absent from the report",
                        ['evidence', 'analyses', $i, 'metricIds'],
                    );
                }
            }
        }
        foreach (array_keys($metrics) as $key) {
            $key = (string) $key;
            if (!isset($owners[$key])) {
                $ctx->addIssue("metric \"{$key}\" has no owning analysis", ['metrics', $key]);
            }
        }

        return $owners;
    }

    /**
     * Score contributors (§16.5): every contribution traces to a metric owned
     * by a scored analysis.
     *
     * @param list<array<string, mixed>> $contributions
     * @param array<string, array{providerId: string, scoring: string}> $owners
     */
    private static function validateScoreContributors(array $contributions, array $owners, RefinementContext $ctx): void
    {
        foreach ($contributions as $i => $contribution) {
            foreach ($contribution['metricIds'] as $metricId) {
                if (($owners[$metricId]['scoring'] ?? null) !== 'scored') {
                    $ctx->addIssue(
                        "contribution \"{$contribution['dimension']}\" must trace to metric \"{$metricId}\" owned by a scored analysis",
                        ['score', 'contributions', $i, 'metricIds'],
                    );
                }
            }
        }
    }

    /**
     * The completeness split (§16.2): overall evidence completeness must equal
     * the analyses/metric-state rollup, and score completeness — computed only
     * from the declared scored inputs — must equal `score.partial`.
     *
     * @param array<string, mixed> $report
     */
    private static function validateCompletenessIndependence(array $report, RefinementContext $ctx): void
    {
        $analyses = $report['evidence']['analyses'];
        $scoreCompleteness = Evidence::rollUpScoreCompleteness($analyses, $report['metrics']);
        if ($report['score']['partial'] !== ($scoreCompleteness === 'incomplete')) {
            $ctx->addIssue(
                'score.partial must be true exactly when a declared scored input is incomplete — an advisory analysis never flips a complete score',
                ['score', 'partial'],
            );
        }
        $evidenceCompleteness = Evidence::rollUpEvidenceCompleteness($analyses, array_values($report['metrics']));
        if ($report['evidence']['completeness'] !== $evidenceCompleteness) {
            $ctx->addIssue(
                "evidence completeness \"{$report['evidence']['completeness']}\" does not match the analyses/metric-state rollup \"{$evidenceCompleteness}\"",
                ['evidence', 'completeness'],
            );
        }
    }

    /**
     * The evidence-carrying report (schemas `1.1.0` and `1.2.0`, §6.6): the
     * measurement body plus the additive evidence area. Overall evidence
     * completeness and score completeness are independent quantities (§16.2);
     * every metric is owned by exactly one native analysis entry; every
     * contribution traces to a metric owned by a **scored** analysis; schema
     * 1.2.0 hotspots carry identity and historical findings never do.
     */
    public static function evidenceAuditReport(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'schemaVersion' => Z::enum([Version::PRE_IDENTITY_SCHEMA_VERSION, Version::SCHEMA_VERSION]),
            ...self::reportBody(),
            'findings' => Z::array(Finding::finding()),
            'evidence' => Evidence::evidenceArea(),
        ])->superRefine(static function (array $report, RefinementContext $ctx): void {
            self::validateMeasurementHonesty($report, $ctx);
            $owners = self::validateMetricOwnership($report['evidence']['analyses'], $report['metrics'], $ctx);
            self::validateScoreContributors($report['score']['contributions'], $owners, $ctx);
            self::validateCompletenessIndependence($report, $ctx);
            foreach ($report['findings'] as $index => $finding) {
                $hasIdentity = array_key_exists('identity', $finding);
                $needsIdentity = $report['schemaVersion'] === Version::SCHEMA_VERSION
                    && $finding['kind'] === 'complexity.hotspot';
                if ($hasIdentity !== $needsIdentity) {
                    $ctx->addIssue(
                        $needsIdentity ? 'schema 1.2.0 hotspots require identity' : 'historical findings cannot carry identity',
                        ['findings', $index, 'identity'],
                    );
                }
            }
        }));
    }

    /**
     * The versioned §6.4 audit report: every supported schema version, each
     * read with its own interpretation. Unknown or newer-incompatible versions
     * fail at the `schemaVersion` discriminator with the supported versions
     * named — never loaded with guessed semantics.
     */
    public static function auditReport(): DiscriminatedUnionSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): DiscriminatedUnionSchema => Z::discriminatedUnion(
            'schemaVersion',
            [self::preProviderAuditReport(), self::evidenceAuditReport()],
        ));
    }

    /**
     * The analyses a report carries (§6.6): the per-analysis provenance/status
     * entries. Pre-provider reports carry none and are never relabeled as
     * provider-aware — their missing evidence reads as absent, never as
     * provider provenance (§16.6).
     *
     * @param array<string, mixed> $report a parsed audit report
     * @return list<array<string, mixed>>
     */
    public static function carriedAnalyses(array $report): array
    {
        return $report['schemaVersion'] === Version::PRE_PROVIDER_SCHEMA_VERSION
            ? []
            : $report['evidence']['analyses'];
    }

    /**
     * The deterministic measurement payload (SPEC §3.5, §6.4): the report minus
     * run metadata. Same files + same configuration + same analyzer/scoring
     * versions ⇒ equal payload. Use this (never the raw report) as the input to
     * equality checks and fingerprinting.
     *
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    public static function measurementPayload(array $report): array
    {
        unset($report['run']);

        return $report;
    }
}
