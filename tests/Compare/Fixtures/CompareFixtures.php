<?php

declare(strict_types=1);

namespace Trellis\Tests\Compare\Fixtures;

use Trellis\Contract\Evidence as ContractEvidence;
use Trellis\Contract\Report;
use Trellis\Contract\States;
use Trellis\Contract\Version;
use Trellis\Tests\Contract\Fixtures\ReportFixtures;

/**
 * Port of src/compare/fixtures.ts — shared builders for the compare, store
 * and history tests (trellis-bd0c): minimal but **valid** reports — every
 * builder output is parsed through the §6.4 `Report::auditReport()` schema,
 * so a fixture can never drift from the contract's honesty invariants
 * (metric ownership, score/evidence completeness, the §16.2 state matrix).
 * Two report families cover the versioned artifact pairs: evidence-carrying
 * (schema 1.2.0 by default, or 1.1.0) reports with native and external
 * analysis entries, and pre-provider (schema 1.0.0) reports that predate
 * the evidence area and keep their original interpretation.
 *
 * PHP fixture content: selected paths are `src/A.php`, the native parser is
 * trellis-php's pinned nikic/php-parser identity.
 *
 * `AnalysisOverrides` keys (all optional): `state`, `scoring`, `id`,
 * `metricIds`, `toolVersion`, `providerOptions`, `parser`,
 * `analysisOptions`, `paths`, `fingerprintSeed`, `sourceSets`, `metrics`,
 * `findings`, `reason`. `ReportSpec` keys: `schemaVersion`, `metrics`,
 * `index`, `findings`, `analyzerVersion`, `scoringVersion`.
 */
final class CompareFixtures
{
    /** The default selected file of every builder. */
    public const DEFAULT_PATH = 'src/A.php';

    private static function fingerprint(string $seed): string
    {
        return str_repeat($seed, 64);
    }

    /**
     * A complete count metric.
     *
     * @return array<string, mixed>
     */
    public static function completeMetric(string $id, int|float $value = 1): array
    {
        return ['id' => $id, 'state' => 'complete', 'value' => $value, 'unit' => 'count'];
    }

    /**
     * @param list<string> $paths
     * @param list<string> $sourceSets
     * @return array<string, mixed>
     */
    private static function selection(array $paths, string $seed, array $sourceSets): array
    {
        return [
            'sourceSets' => $sourceSets,
            'files' => array_map(static fn (string $path): array => [
                'path' => $path,
                'fingerprint' => self::fingerprint($seed),
            ], $paths),
        ];
    }

    /**
     * The observed coverage a complete analysis asserts: exactly its
     * selection, no diagnostics (§16.2).
     *
     * @param list<string> $paths
     * @param list<string> $sourceSets
     * @return array<string, mixed>
     */
    private static function completeCoverage(array $paths, array $sourceSets): array
    {
        return [
            'analyzedFiles' => $paths,
            'analyzedLines' => count($paths) * 100,
            'bySourceSet' => [($sourceSets[0] ?? 'production') => count($paths)],
            'diagnostics' => [],
            'unsupported' => [],
        ];
    }

    /**
     * The partial coverage an incomplete analysis asserts: the last file
     * unanalyzed, with a diagnostic.
     *
     * @param list<string> $paths
     * @param list<string> $sourceSets
     * @return array<string, mixed>
     */
    private static function partialCoverage(array $paths, array $sourceSets): array
    {
        $cut = max(count($paths) - 1, 0);
        $analyzed = array_slice($paths, 0, $cut);
        $rest = array_slice($paths, $cut);

        return [
            'analyzedFiles' => $analyzed,
            'analyzedLines' => count($analyzed) * 100,
            'bySourceSet' => [($sourceSets[0] ?? 'production') => count($analyzed)],
            'diagnostics' => array_map(
                static fn (string $path): array => ['path' => $path, 'message' => 'php parser unavailable'],
                $rest,
            ),
            'unsupported' => [],
        ];
    }

    /**
     * The analysis identity shared by the entry builders (selection from the
     * overrides, parser per builder).
     *
     * @param array{engine: string, version: string} $parser
     * @param array<string, mixed> $options
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function analysisIdentity(array $parser, array $options, array $overrides): array
    {
        return [
            'selection' => self::selection(
                $overrides['paths'] ?? [self::DEFAULT_PATH],
                $overrides['fingerprintSeed'] ?? 'a',
                $overrides['sourceSets'] ?? ['production'],
            ),
            'parser' => $overrides['parser'] ?? $parser,
            'options' => $overrides['analysisOptions'] ?? $options,
        ];
    }

    /**
     * Shape one entry against the §16.2 state matrix (the schema re-checks
     * every rule).
     *
     * @param array<string, mixed> $provider
     * @param array{engine: string, version: string} $defaultParser
     * @param array<string, mixed> $defaultOptions
     * @param list<string> $metricIds
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function entry(
        array $provider,
        array $defaultParser,
        array $defaultOptions,
        array $metricIds,
        string $defaultScoring,
        array $overrides,
    ): array {
        $state = $overrides['state'] ?? 'complete';
        $base = [
            'provider' => $provider,
            'state' => $state,
            'scoring' => $overrides['scoring'] ?? $defaultScoring,
            'metricIds' => array_values($overrides['metricIds'] ?? $metricIds),
        ];
        if ($state === 'unrequested') {
            return $base;
        }
        if ($state === 'unavailable' || $state === 'unsupported') {
            return [...$base, 'reason' => $overrides['reason'] ?? 'the pinned tool is not installed'];
        }
        $paths = $overrides['paths'] ?? [self::DEFAULT_PATH];
        $sourceSets = $overrides['sourceSets'] ?? ['production'];
        $entry = [
            ...$base,
            'analysis' => self::analysisIdentity($defaultParser, $defaultOptions, $overrides),
            'observedCoverage' => $state === 'complete'
                ? self::completeCoverage($paths, $sourceSets)
                : self::partialCoverage($paths, $sourceSets),
        ];
        if ($state === 'incomplete') {
            $entry['reason'] = $overrides['reason'] ?? 'one file could not be parsed';
        }
        // `overrides.metrics ? …` — an empty list is truthy in JavaScript.
        if (array_key_exists('metrics', $overrides)) {
            $entry['metrics'] = $overrides['metrics'];
        }
        if (array_key_exists('findings', $overrides)) {
            $entry['findings'] = $overrides['findings'];
        }

        return $entry;
    }

    /**
     * The default scored native entry: `trellis.complexity` owning
     * `complexity.average-cc` over one file.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function nativeComplexityAnalysis(array $overrides = []): array
    {
        return self::entry(
            [
                'kind' => 'native',
                'id' => $overrides['id'] ?? 'trellis.complexity',
                'toolVersion' => $overrides['toolVersion'] ?? Version::ANALYZER_VERSION,
                'adapterVersion' => Version::ANALYZER_VERSION,
                'mode' => 'shared-parse',
                'options' => $overrides['providerOptions'] ?? [],
            ],
            ReportFixtures::NATIVE_PARSER,
            [],
            ['complexity.average-cc'],
            'scored',
            $overrides,
        );
    }

    /**
     * The default advisory external entry: pinned jscpd 5.2.1 in token mode
     * over one file.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function jscpdAnalysis(array $overrides = []): array
    {
        $toolVersion = $overrides['toolVersion'] ?? '5.2.1';

        return self::entry(
            [
                'kind' => 'external',
                'id' => 'jscpd',
                'toolVersion' => $toolVersion,
                'adapterVersion' => '0.2.1',
                'mode' => 'token',
                'options' => $overrides['providerOptions'] ?? ['ignore-identifiers' => true],
            ],
            ['engine' => 'jscpd.tokenizer', 'version' => $toolVersion],
            ['min-tokens' => 50],
            [],
            'advisory',
            [
                'metrics' => [self::completeMetric('provider.jscpd.pairs')],
                'findings' => [[
                    'kind' => 'provider.jscpd.clone-pair',
                    'path' => self::DEFAULT_PATH,
                    'range' => ['start' => ['line' => 3], 'end' => ['line' => 17]],
                    'summary' => 'normalized clone pair with src/B.php:5',
                ]],
                ...$overrides,
            ],
        );
    }

    /**
     * A minimal valid evidence-carrying report (schema 1.2.0 unless
     * `schemaVersion` says 1.1.0) carrying `$analyses` (sorted into
     * evidence-area order).
     *
     * @param list<array<string, mixed>> $analyses
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    public static function evidenceReport(array $analyses, array $spec = []): array
    {
        $metrics = [];
        foreach ($analyses as $analysis) {
            if ($analysis['provider']['kind'] !== 'native') {
                continue;
            }
            foreach ($analysis['metricIds'] as $id) {
                $metrics[$id] = self::completeMetric($id);
            }
        }
        foreach ($spec['metrics'] ?? [] as $id => $metric) {
            $metrics[$id] = $metric;
        }
        $scoredIds = [];
        foreach ($analyses as $analysis) {
            if ($analysis['scoring'] === 'scored' && $analysis['provider']['kind'] === 'native') {
                array_push($scoredIds, ...$analysis['metricIds']);
            }
        }
        $scoredIds = array_values(array_unique($scoredIds));
        usort($scoredIds, strcmp(...));
        $index = $spec['index'] ?? 10;
        $sorted = $analyses;
        usort($sorted, static fn (array $a, array $b): int => strcmp($a['provider']['id'], $b['provider']['id']));

        /** @var array<string, mixed> */
        return Report::auditReport()->parse([
            'schemaVersion' => $spec['schemaVersion'] ?? Version::SCHEMA_VERSION,
            'analyzerVersion' => $spec['analyzerVersion'] ?? Version::ANALYZER_VERSION,
            'scoringVersion' => $spec['scoringVersion'] ?? Version::SCORING_VERSION,
            'repo' => ['root' => '/abs/path'],
            'sourceCoverage' => ['production' => ['files' => 2, 'sloc' => 200], 'test' => ['files' => 1, 'sloc' => 50]],
            'completeness' => States::rollUpCompleteness(array_map(
                static fn (array $metric): string => $metric['state'],
                array_values($metrics),
            )),
            'metrics' => $metrics,
            'score' => [
                'index' => $index,
                'direction' => 'lower-is-better',
                'partial' => ContractEvidence::rollUpScoreCompleteness($analyses, $metrics) === 'incomplete',
                'contributions' => $scoredIds !== []
                    ? [['dimension' => 'test.dimension', 'points' => $index, 'metricIds' => $scoredIds]]
                    : [],
            ],
            'findings' => $spec['findings'] ?? [],
            'safeguards' => [],
            'evidence' => [
                'completeness' => ContractEvidence::rollUpEvidenceCompleteness($analyses, array_values($metrics)),
                'analyses' => $sorted,
            ],
        ]);
    }

    /**
     * A minimal valid pre-provider (1.0.0) report over `$metrics` — every
     * metric a score input, no evidence area.
     *
     * @param array<string, array<string, mixed>>|null $metrics
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    public static function preProviderReport(?array $metrics = null, array $spec = []): array
    {
        $metrics ??= ['complexity.average-cc' => self::completeMetric('complexity.average-cc')];
        $index = $spec['index'] ?? 10;
        $completeness = States::rollUpCompleteness(array_map(
            static fn (array $metric): string => $metric['state'],
            array_values($metrics),
        ));
        $ids = array_map('strval', array_keys($metrics));
        usort($ids, strcmp(...));

        /** @var array<string, mixed> */
        return Report::auditReport()->parse([
            'schemaVersion' => Version::PRE_PROVIDER_SCHEMA_VERSION,
            'analyzerVersion' => $spec['analyzerVersion'] ?? Version::ANALYZER_VERSION,
            'scoringVersion' => $spec['scoringVersion'] ?? Version::SCORING_VERSION,
            'repo' => ['root' => '/abs/path'],
            'sourceCoverage' => ['production' => ['files' => 2, 'sloc' => 200], 'test' => ['files' => 1, 'sloc' => 50]],
            'completeness' => $completeness,
            'metrics' => $metrics,
            'score' => [
                'index' => $index,
                'direction' => 'lower-is-better',
                'partial' => $completeness === 'incomplete',
                'contributions' => [['dimension' => 'test.dimension', 'points' => $index, 'metricIds' => $ids]],
            ],
            'findings' => $spec['findings'] ?? [],
            'safeguards' => [],
        ]);
    }

    /**
     * `{ ...report, repo: { root, identity }, run: { auditedAt } }`, re-parsed:
     * root a fixture report at a directory with a pinned identity and audit
     * time (the store/history tests' `rooted`).
     *
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    public static function rooted(array $report, string $root, string $auditedAt, string $identity = 'history-fixture'): array
    {
        /** @var array<string, mixed> */
        return Report::auditReport()->parse([
            ...$report,
            'repo' => ['root' => $root, 'identity' => $identity],
            'run' => ['auditedAt' => $auditedAt],
        ]);
    }

    /**
     * The metric delta for `$id` in a delta list (`deltas.find((d) => d.id === id)`), or `null`.
     *
     * @param list<array<string, mixed>> $deltas
     * @return array<string, mixed>|null
     */
    public static function delta(array $deltas, string $id): ?array
    {
        foreach ($deltas as $delta) {
            if ($delta['id'] === $id) {
                return $delta;
            }
        }

        return null;
    }

    /**
     * The per-provider entry for `$id` in an evidence comparison, or `null`.
     *
     * @param array{providers: list<array<string, mixed>>} $evidence
     * @return array<string, mixed>|null
     */
    public static function provider(array $evidence, string $id): ?array
    {
        foreach ($evidence['providers'] as $provider) {
            if ($provider['providerId'] === $id) {
                return $provider;
            }
        }

        return null;
    }
}
