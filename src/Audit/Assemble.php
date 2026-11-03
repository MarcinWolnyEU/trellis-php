<?php

declare(strict_types=1);

namespace Trellis\Audit;

use LogicException;
use Trellis\Contract\Evidence;
use Trellis\Contract\Report;
use Trellis\Contract\States;
use Trellis\Contract\Version;
use Trellis\Discovery\Inventory;
use Trellis\Discovery\SourceInventory;
use Trellis\Scoring\Sloppiness;
use Trellis\Support\Untrusted;
use Trellis\Syntax\SyntaxInventory;

/**
 * Port of src/audit/assemble.ts — report assembly (SPEC §6.4, §6.6,
 * trellis-ef85): the pure fold from analysis results to the versioned audit
 * report.
 *
 * {@see self::assembleReport()} takes the discovery/syntax inventories, the
 * measured analyzers' results (the selected execution list — see
 * {@see Audit::measureAnalyses()}), the safeguard inspection, and the
 * provisional sloppiness score, and produces the §6.4 report:
 *
 * - every analyzer metric is emitted exactly once (a duplicate id is a core
 *   bug and throws — the deterministic pipeline never papers it over);
 * - findings are deterministically ordered: kinds grouped lexicographically
 *   with each analyzer's internal (already deterministic) order preserved,
 *   so hotspots keep their mass rank within their kind (SPEC §3.2);
 * - source coverage pairs discovery's per-scope file counts with the
 *   measured code-line counts from the one shared parse (§3.1);
 * - `repo.identity` is the root manifest's `name` when one exists — metadata
 *   only (§8); history owns collision-resistant identity;
 * - the report carries the per-analysis evidence area (§6.6, trellis-a24d):
 *   one entry per measured analysis with its provenance, status and observed
 *   coverage, its declared scoring role, and the metric ids it owns — native
 *   measured output (values, findings) stays in the report's own areas and is
 *   never duplicated per entry. The area's completeness is the independent
 *   overall-evidence rollup; score completeness comes from the scoring input
 *   alone, so the two can never paper over each other (§16.2);
 * - the assembled report is validated against the versioned report schema
 *   before it leaves the core, so the §6.4 cross-field honesty invariants
 *   (completeness rollup, `partial` flag, traceable contributions, metric
 *   ownership, evidence status) can never be violated by a published report.
 *
 * The fold is generic over the measured results (`MeasuredAnalysis` — the
 * structural minimum `{metrics, findings}` every measured analyzer's product
 * satisfies): assembly consumes whatever the selected execution list produced
 * rather than a hardcoded four-analyzer set.
 *
 * This module does no I/O, reads no clock, and never scores: same analysis
 * results in ⇒ equal report out (SPEC §3.5). Run metadata (`auditedAt`,
 * `durationMs`) is attached by the caller and is excluded from the
 * deterministic measurement payload (§6.4).
 *
 * Shapes (plain arrays, upstream keys):
 *
 * - `MeasuredAnalysis` `{metrics: list<MetricValue>, findings: list<Finding>, …}`;
 * - `MeasuredAnalysisEvidence` = a `MeasuredAnalysis` (the product's keys)
 *   plus `result` (the contract `AnalysisResult`, internal products
 *   stripped), `scoring` (`'scored'|'advisory'`) and `metricIds` (owned ids);
 * - `AuditMeasurements` `{source: SourceInventory, syntax: SyntaxInventory,
 *   analyses: list<MeasuredAnalysisEvidence>, providers?: list<AnalysisResult>,
 *   safeguards: SafeguardInspection}`;
 * - `AssemblyMetadata` `{auditedAt?: string, durationMs?: int}`.
 *
 * @phpstan-import-type MetricValue from Sloppiness
 * @phpstan-type MeasuredAnalysisEvidence array{metrics: list<array<string, mixed>>, findings: list<array<string, mixed>>, result: array<string, mixed>, scoring: string, metricIds: list<string>}
 * @phpstan-type AuditMeasurements array{source: SourceInventory, syntax: SyntaxInventory, analyses: list<MeasuredAnalysisEvidence>, providers?: list<array<string, mixed>>, safeguards: array{results: list<array<string, mixed>>, findings: list<array<string, mixed>>}}
 */
final class Assemble
{
    /**
     * Collect every analyzer metric exactly once, sorted by id (the report's
     * `metrics` map is built in this order). Throws on a duplicate id — an
     * analyzer contract violation the deterministic core must never hide —
     * and on a metric lacking the scoring input's core fields (string
     * `id`/`state`/`unit`, numeric `value`/`numerator`/`denominator`, string
     * `reason`, map `detail`; the full contract is validated at assembly).
     *
     * @param list<array{metrics: list<array<string, mixed>>}> $sources
     * @return list<MetricValue>
     */
    public static function collectMetrics(array $sources): array
    {
        $seen = [];
        $metrics = [];
        foreach ($sources as $source) {
            foreach ($source['metrics'] as $metric) {
                $metrics[] = self::metricValue($metric);
            }
        }
        foreach ($metrics as $metric) {
            if (isset($seen[$metric['id']])) {
                throw new LogicException("duplicate metric id \"{$metric['id']}\" across analyzers");
            }
            $seen[$metric['id']] = true;
        }
        usort($metrics, static fn(array $a, array $b): int => strcmp($a['id'], $b['id']) <=> 0);

        return $metrics;
    }

    /**
     * One analyzer metric checked against the fields the scoring input reads.
     *
     * @param array<string, mixed> $metric
     * @return MetricValue
     */
    private static function metricValue(array $metric): array
    {
        if (!is_string($metric['id'] ?? null) || !is_string($metric['state'] ?? null) || !is_string($metric['unit'] ?? null)) {
            throw new LogicException('an analyzer emitted a metric without a string id, state and unit');
        }
        self::checkOptionalFields($metric, $metric['id']);

        return $metric;
    }

    /**
     * The optional metric fields, when present, carry the types the scoring
     * input reads: numeric `value` / `numerator` / `denominator`, a string
     * `reason`, a map `detail`.
     *
     * @param array<string, mixed> $metric
     */
    private static function checkOptionalFields(array $metric, string $id): void
    {
        foreach (['value', 'numerator', 'denominator'] as $field) {
            if (array_key_exists($field, $metric) && !is_int($metric[$field]) && !is_float($metric[$field])) {
                throw new LogicException("metric \"{$id}\" carries a non-numeric {$field}");
            }
        }
        if (array_key_exists('reason', $metric) && !is_string($metric['reason'])) {
            throw new LogicException("metric \"{$id}\" carries a non-string reason");
        }
        if (array_key_exists('detail', $metric) && !is_array($metric['detail'])) {
            throw new LogicException("metric \"{$id}\" carries a non-map detail");
        }
    }

    /**
     * Order findings deterministically (SPEC §3.2): grouped by kind in
     * lexicographic order, with each producer's internal order preserved
     * within its kind (a stable sort — analyzer rankings such as hotspot mass
     * are never scrambled).
     *
     * @param list<array{findings: list<array<string, mixed>>}> $sources
     * @return list<array<string, mixed>>
     */
    public static function orderFindings(array $sources): array
    {
        $findings = [];
        foreach ($sources as $source) {
            foreach ($source['findings'] as $finding) {
                $findings[] = $finding;
            }
        }
        usort($findings, static fn(array $a, array $b): int => strcmp($a['kind'], $b['kind']) <=> 0);

        return $findings;
    }

    /**
     * Pair discovery's per-scope file counts with the measured code-line counts
     * (§6.4 `sourceCoverage`). Classified scopes carry `sloc`; `excluded` and
     * `unsupported` surface is counted, never parsed.
     *
     * @return array<string, array{files: int, sloc?: int, note?: string}>
     */
    public static function reportCoverage(SourceInventory $source, SyntaxInventory $syntax): array
    {
        $coverage = Inventory::toSourceCoverage($source);
        $sloc = [];
        foreach ($syntax->files as $file) {
            $sloc[$file->sourceSet] = ($sloc[$file->sourceSet] ?? 0) + $file->lines['code'];
        }
        foreach (['production', 'test', 'generated', 'vendored', 'declaration-only'] as $set) {
            if (isset($coverage[$set]) && isset($sloc[$set])) {
                $coverage[$set]['sloc'] = $sloc[$set];
            }
        }

        return $coverage;
    }

    /**
     * Assemble and validate the §6.4 audit report (see the class docblock).
     * Pure: no I/O, no clock, no scoring — the `SloppinessScore` is an input.
     * Throws (a `SchemaError`) when the assembled report would violate the
     * contract (including the §6.4 honesty invariants and the evidence-area
     * cross-field checks), so a misleading report can never leave the core.
     *
     * @param AuditMeasurements $measurements
     * @param array<string, mixed> $scoring a `SloppinessScore`
     * @param array{auditedAt?: string, durationMs?: int} $meta
     * @return array<string, mixed>
     */
    public static function assembleReport(array $measurements, array $scoring, array $meta = []): array
    {
        $metrics = self::collectMetrics($measurements['analyses']);
        $findings = self::orderFindings([...$measurements['analyses'], $measurements['safeguards']]);
        $metricMap = [];
        foreach ($metrics as $metric) {
            $metricMap[$metric['id']] = $metric;
        }
        $report = [
            'schemaVersion' => Version::SCHEMA_VERSION,
            'analyzerVersion' => Version::ANALYZER_VERSION,
            'scoringVersion' => $scoring['scoringVersion'],
            'repo' => self::repoMetadata($measurements['source']),
            'sourceCoverage' => self::reportCoverage($measurements['source'], $measurements['syntax']),
            'completeness' => States::rollUpCompleteness(array_map(
                static fn(array $metric): string => $metric['state'],
                $metrics,
            )),
            'evidence' => self::assembleEvidence($measurements['analyses'], $measurements['providers'] ?? [], $metrics),
            'metrics' => $metricMap,
            'score' => $scoring['score'],
            'findings' => $findings,
            'safeguards' => $measurements['safeguards']['results'],
        ];
        $run = [];
        if (array_key_exists('auditedAt', $meta)) {
            $run['auditedAt'] = $meta['auditedAt'];
        }
        if (array_key_exists('durationMs', $meta)) {
            $run['durationMs'] = $meta['durationMs'];
        }
        if ($run !== []) {
            $report['run'] = $run;
        }

        /** @var array<string, mixed> */
        return Report::evidenceAuditReport()->parse($report);
    }

    /**
     * Repo metadata: the absolute root plus the root manifest's `name` when
     * declared (§8 — metadata only).
     *
     * @return array{root: string, identity?: string}
     */
    private static function repoMetadata(SourceInventory $source): array
    {
        $repo = ['root' => Untrusted::scrubbed($source->root)];
        foreach ($source->packages as $package) {
            if ($package['path'] === '.') {
                if (array_key_exists('name', $package)) {
                    $repo['identity'] = Untrusted::text($package['name']); // the audited manifest's text: bounded
                }
                break;
            }
        }

        return $repo;
    }

    /**
     * Build one analysis's evidence-area entry: its provenance, status and
     * observed coverage plus the declared scoring role and metric ownership.
     * Native measured output (metric values, findings, clone groups) lives in
     * the report's own areas — the native entry carries only its ownership
     * ids, never a diverging copy. External evidence is namespaced and lives
     * inside its entry (§16.5, §6.6).
     *
     * @param MeasuredAnalysisEvidence $analysis
     * @return array<string, mixed>
     */
    private static function evidenceEntry(array $analysis): array
    {
        $result = $analysis['result'];
        $provenance = $result;
        unset($provenance['metrics'], $provenance['findings'], $provenance['cloneEvidence']);
        $entry = ['scoring' => $analysis['scoring'], 'metricIds' => array_values($analysis['metricIds']), ...$provenance];
        if ($result['provider']['kind'] === 'native') {
            return $entry;
        }
        foreach (['metrics', 'findings', 'cloneEvidence'] as $field) {
            if (array_key_exists($field, $result)) {
                $entry[$field] = $result[$field];
            }
        }

        return $entry;
    }

    /**
     * One external provider analysis's evidence entry (§6.6): the contract
     * result as-is — advisory (never a scored input, §16.5), owning no native
     * metric ids, with its namespaced metrics, findings and clone evidence
     * carried inside the entry, never in the report's own areas.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function providerEvidenceEntry(array $result): array
    {
        return ['scoring' => 'advisory', 'metricIds' => [], ...$result];
    }

    /**
     * Assemble the evidence area (§6.6): the measured analyses' entries plus
     * the external provider entries — unique, in provider-id order — plus the
     * overall evidence completeness rolled up from the analysis states and the
     * native metric states. Independent from score completeness by
     * construction (§16.2): the rollup never reads the score. Provider states
     * degrade the overall evidence completeness without ever flipping a
     * complete native score partial (the report contract cross-checks that
     * split).
     *
     * @param list<MeasuredAnalysisEvidence> $analyses
     * @param list<array<string, mixed>> $providers
     * @param list<array<string, mixed>> $metrics
     * @return array{completeness: string, analyses: list<array<string, mixed>>}
     */
    private static function assembleEvidence(array $analyses, array $providers, array $metrics): array
    {
        $entries = [
            ...array_map(self::evidenceEntry(...), $analyses),
            ...array_map(self::providerEvidenceEntry(...), $providers),
        ];
        usort(
            $entries,
            static fn(array $a, array $b): int => strcmp($a['provider']['id'], $b['provider']['id']) <=> 0,
        );

        return [
            'completeness' => Evidence::rollUpEvidenceCompleteness($entries, $metrics),
            'analyses' => $entries,
        ];
    }
}
