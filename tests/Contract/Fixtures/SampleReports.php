<?php

declare(strict_types=1);

namespace Trellis\Tests\Contract\Fixtures;

use Trellis\Contract\Version;

/**
 * The report bodies upstream's report.test.ts, report-versions.test.ts and
 * report-evidence.test.ts each declare locally (`baseReport`,
 * `withIncompleteMetric`, `scoredNative`, `evidenceReport`, …), shared once.
 */
final class SampleReports
{
    /**
     * The measurement body every version shares, as a pre-provider report.
     *
     * @return array<string, mixed>
     */
    public static function baseReport(): array
    {
        return [
            'schemaVersion' => Version::PRE_PROVIDER_SCHEMA_VERSION,
            'analyzerVersion' => '0.2.0',
            'scoringVersion' => '0.1.0-provisional',
            'repo' => ['root' => '/abs/path', 'identity' => 'github.com/MarcinWolnyEU/trellis-php'],
            'sourceCoverage' => [
                'production' => ['files' => 210, 'sloc' => 13280],
                'test' => ['files' => 96, 'sloc' => 5100],
                'generated' => ['files' => 4],
                'unsupported' => ['files' => 30, 'note' => 'non-PHP sources, not analyzed'],
            ],
            'completeness' => 'complete',
            'metrics' => [
                'duplication.density' => [
                    'id' => 'duplication.density',
                    'state' => 'complete',
                    'value' => 0.031,
                    'unit' => 'ratio',
                    'numerator' => 412,
                    'denominator' => 13280,
                ],
            ],
            'score' => [
                'index' => 27,
                'direction' => 'lower-is-better',
                'partial' => false,
                'contributions' => [['dimension' => 'duplication', 'points' => 12, 'metricIds' => ['duplication.density']]],
            ],
            'findings' => [[
                'kind' => 'complexity.hotspot',
                'path' => 'src/Audit/Audit.php',
                'range' => ['start' => ['line' => 41], 'end' => ['line' => 128]],
                'summary' => 'CC 23, mass 214',
            ]],
            'safeguards' => [[
                'id' => 'pre-commit-hook',
                'evidence' => 'structurally-wired',
                'locations' => [['path' => 'scripts/hooks/pre-commit']],
            ]],
        ];
    }

    /**
     * `$report` with one incomplete metric (the §3.3 native degradation).
     *
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    public static function withIncompleteMetric(array $report): array
    {
        $report['metrics']['import-cycle.density'] = [
            'id' => 'import-cycle.density',
            'state' => 'incomplete',
            'unit' => 'ratio',
            'reason' => '12 references unresolved without vendor/',
        ];

        return $report;
    }

    /**
     * A scored native analysis entry owning `$metricIds` (the duplication analyzer's identity).
     *
     * @param list<string> $metricIds
     * @return array<string, mixed>
     */
    public static function scoredNative(array $metricIds): array
    {
        $entry = ReportFixtures::fixtureNativeAnalysis($metricIds);
        $entry['provider']['id'] = 'trellis.duplication';

        return $entry;
    }

    /**
     * An incomplete native analysis entry: a parse-diagnostic coverage gap
     * (a scored prerequisite failure).
     *
     * @param list<string> $metricIds
     * @return array<string, mixed>
     */
    public static function incompleteScoredNative(array $metricIds): array
    {
        return [
            ...self::scoredNative($metricIds),
            'state' => 'incomplete',
            'reason' => '1 selected file produced parse diagnostics',
            'analysis' => [
                'selection' => [
                    'sourceSets' => ['production'],
                    'files' => [
                        ['path' => 'src/A.php', 'fingerprint' => str_repeat('a', 64)],
                        ['path' => 'src/B.php', 'fingerprint' => str_repeat('b', 64)],
                    ],
                ],
                'parser' => ReportFixtures::NATIVE_PARSER,
                'options' => [],
            ],
            'observedCoverage' => AnalysisResultFixtures::partialCoverage(),
        ];
    }

    /**
     * An advisory external analysis entry in the given state (never a scored input).
     *
     * @return array<string, mixed>
     */
    public static function advisoryExternal(string $state): array
    {
        $base = [
            'scoring' => 'advisory',
            'metricIds' => [],
            'provider' => AnalysisResultFixtures::externalProvider(),
            'state' => $state,
        ];

        return match ($state) {
            'unrequested' => $base,
            'unavailable' => [...$base, 'reason' => 'pinned tool not installed'],
            'incomplete' => [
                ...$base,
                'analysis' => AnalysisResultFixtures::fullAnalysis(),
                'reason' => '2 of 3 selected files analyzed',
                'observedCoverage' => AnalysisResultFixtures::partialCoverage(),
            ],
            'complete' => [
                ...$base,
                'analysis' => AnalysisResultFixtures::fullAnalysis(),
                'observedCoverage' => AnalysisResultFixtures::fullCoverage(),
            ],
        };
    }

    /**
     * A minimal valid current-schema report: one scored native analysis owning
     * the measured metric, hotspots carrying (ambiguous) identity.
     *
     * @return array<string, mixed>
     */
    public static function evidenceReport(): array
    {
        $report = self::baseReport();
        $report['schemaVersion'] = Version::SCHEMA_VERSION;
        $report['findings'] = array_map(
            static fn (array $finding): array => [
                ...$finding,
                'identity' => ['version' => '1.0.0', 'state' => 'ambiguous', 'reason' => 'anonymous'],
            ],
            $report['findings'],
        );
        $report['evidence'] = [
            'completeness' => 'complete',
            'analyses' => [self::scoredNative(['duplication.density'])],
        ];

        return $report;
    }
}
