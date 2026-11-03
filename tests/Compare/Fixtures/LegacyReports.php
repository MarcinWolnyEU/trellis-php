<?php

declare(strict_types=1);

namespace Trellis\Tests\Compare\Fixtures;

use Trellis\Contract\Config;

/**
 * The local helpers upstream's compare.test.ts and policy.test.ts each
 * declare (`metric`, `finding`, `baseReport`, `config`, `policy`), shared
 * once: minimal but fully valid pre-provider (schema 1.0.0) reports the
 * tests mutate, with PHP paths.
 */
final class LegacyReports
{
    /**
     * A complete ratio metric.
     *
     * @return array<string, mixed>
     */
    public static function metric(string $id, int|float $value): array
    {
        return ['id' => $id, 'state' => 'complete', 'value' => $value, 'unit' => 'ratio'];
    }

    /**
     * A finding spanning ten lines from `$line`.
     *
     * @return array<string, mixed>
     */
    public static function finding(string $kind, string $path, int $line): array
    {
        return [
            'kind' => $kind,
            'path' => $path,
            'range' => ['start' => ['line' => $line], 'end' => ['line' => $line + 9]],
            'summary' => "{$kind} at {$path}:{$line}",
        ];
    }

    /**
     * compare.test.ts `baseReport()`: two metrics, index 20, one hotspot.
     *
     * @return array<string, mixed>
     */
    public static function compareBaseReport(): array
    {
        return [
            'schemaVersion' => '1.0.0',
            'analyzerVersion' => '0.2.0',
            'scoringVersion' => '0.1.0-provisional',
            'repo' => ['root' => '/abs/path'],
            'sourceCoverage' => [
                'production' => ['files' => 10, 'sloc' => 500],
                'test' => ['files' => 4, 'sloc' => 120],
            ],
            'completeness' => 'complete',
            'metrics' => [
                'duplication.density' => self::metric('duplication.density', 0.03),
                'import-cycle.groups' => [
                    'id' => 'import-cycle.groups',
                    'state' => 'complete',
                    'value' => 1,
                    'unit' => 'count',
                ],
            ],
            'score' => [
                'index' => 20,
                'direction' => 'lower-is-better',
                'partial' => false,
                'contributions' => [
                    ['dimension' => 'duplication', 'points' => 12, 'metricIds' => ['duplication.density']],
                    ['dimension' => 'import-cycle', 'points' => 8, 'metricIds' => ['import-cycle.groups']],
                ],
            ],
            'findings' => [self::finding('complexity.hotspot', 'src/A.php', 10)],
            'safeguards' => [],
        ];
    }

    /**
     * policy.test.ts `baseReport(index)`: one density metric at `$index` points.
     *
     * @return array<string, mixed>
     */
    public static function policyBaseReport(int|float $index = 20): array
    {
        return [
            'schemaVersion' => '1.0.0',
            'analyzerVersion' => '0.2.0',
            'scoringVersion' => '0.1.0-provisional',
            'repo' => ['root' => '/abs/path'],
            'sourceCoverage' => ['production' => ['files' => 10, 'sloc' => 500], 'test' => ['files' => 4, 'sloc' => 120]],
            'completeness' => 'complete',
            'metrics' => [
                'duplication.density' => [
                    'id' => 'duplication.density',
                    'state' => 'complete',
                    'value' => 0.03,
                    'unit' => 'ratio',
                ],
            ],
            'score' => [
                'index' => $index,
                'direction' => 'lower-is-better',
                'partial' => false,
                'contributions' => [
                    ['dimension' => 'duplication', 'points' => $index, 'metricIds' => ['duplication.density']],
                ],
            ],
            'findings' => [],
            'safeguards' => [],
        ];
    }

    /**
     * A parsed audit configuration with the given `source` block.
     *
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    public static function config(array $source = []): array
    {
        /** @var array<string, mixed> */
        return Config::auditConfig()->parse(['source' => $source === [] ? new \stdClass() : $source]);
    }

    /**
     * A policy block: the empty defaults overridden by `$overrides`.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function policy(array $overrides = []): array
    {
        return ['budgets' => [], 'failOnNew' => [], 'requireEvidence' => [], ...$overrides];
    }
}
