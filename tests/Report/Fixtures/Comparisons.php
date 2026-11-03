<?php

declare(strict_types=1);

namespace Trellis\Tests\Report\Fixtures;

/**
 * Comparison inputs for the comparison renderers, in upstream's
 * `ReportComparison` array shape (src/compare/compare.ts, diff.ts,
 * compatibility.ts): `compatibility`, optional `score`/`metrics`/`findings`
 * (absent keys when the scored basis is not comparable), and `evidence`.
 *
 * Upstream's renderer tests compare real core-produced artifacts through the
 * real comparator; `src/Compare` is being ported concurrently, so these are
 * the comparisons it produces for the {@see RenderReports} fixtures, written
 * out literally. Metric deltas follow upstream's `compareMetricRecords`
 * (union of ids, sorted; a `null` side when absent; `delta` only when both
 * sides carry a value), and the compatibility messages are upstream's.
 */
final class Comparisons
{
    /** Upstream's `configuration-unverifiable` caveat (no configs supplied). */
    public const CONFIGURATION_UNVERIFIABLE = [
        'code' => 'configuration-unverifiable',
        'message' => 'audit configurations were not supplied: configuration compatibility could not be verified',
    ];

    /** Upstream's `source-scope-changed` caveat. */
    public const SOURCE_SCOPE_CHANGED = [
        'code' => 'source-scope-changed',
        'message' => 'source coverage differs between the two reports: the compared populations are not identical',
    ];

    /**
     * Per-metric deltas over the union of metric ids (upstream `compareMetricRecords`).
     *
     * @param array<string, array<string, mixed>> $baseline
     * @param array<string, array<string, mixed>> $current
     * @return list<array<string, mixed>>
     */
    public static function metricDeltas(array $baseline, array $current): array
    {
        $ids = array_values(array_unique([...array_map('strval', array_keys($baseline)), ...array_map('strval', array_keys($current))]));
        sort($ids, SORT_STRING);
        $side = static function (?array $metric): ?array {
            if ($metric === null) {
                return null;
            }
            $result = ['state' => $metric['state']];
            if (array_key_exists('value', $metric)) {
                $result['value'] = $metric['value'];
            }

            return $result;
        };

        return array_map(static function (string $id) use ($baseline, $current, $side): array {
            $before = $baseline[$id] ?? null;
            $after = $current[$id] ?? null;
            $delta = ['id' => $id, 'baseline' => $side($before), 'current' => $side($after)];
            if (isset($before['value'], $after['value'])) {
                $delta['delta'] = $after['value'] - $before['value'];
            }

            return $delta;
        }, $ids);
    }

    /**
     * A proceeded comparison between two reports with the given finding classification.
     *
     * @param array<string, mixed> $baseline
     * @param array<string, mixed> $current
     * @param array{new: list<array<string, mixed>>, resolved: list<array<string, mixed>>, persistent: list<array<string, mixed>>} $findings
     * @param list<array{code: string, message: string}> $caveats
     * @return array<string, mixed>
     */
    public static function proceeded(array $baseline, array $current, array $findings, array $caveats): array
    {
        return [
            'compatibility' => ['comparable' => true, 'issues' => [], 'caveats' => $caveats],
            'evidence' => ['providers' => []],
            'score' => [
                'baseline' => $baseline['score']['index'],
                'current' => $current['score']['index'],
                'delta' => $current['score']['index'] - $baseline['score']['index'],
            ],
            'metrics' => self::metricDeltas($baseline['metrics'], $current['metrics']),
            'findings' => $findings,
        ];
    }

    /**
     * clean → sloppy: comparable with caveats, every sloppy finding new.
     *
     * @return array{comparison: array<string, mixed>, baseline: array<string, mixed>, current: array<string, mixed>}
     */
    public static function cleanToSloppy(): array
    {
        $baseline = RenderReports::clean();
        $current = RenderReports::sloppy();

        return [
            'comparison' => self::proceeded(
                $baseline,
                $current,
                ['new' => $current['findings'], 'resolved' => [], 'persistent' => []],
                [self::CONFIGURATION_UNVERIFIABLE, self::SOURCE_SCOPE_CHANGED],
            ),
            'baseline' => $baseline,
            'current' => $current,
        ];
    }

    /**
     * sloppy → sloppy: nothing moved; every finding persistent.
     *
     * @return array{comparison: array<string, mixed>, baseline: array<string, mixed>, current: array<string, mixed>}
     */
    public static function sloppyToSloppy(): array
    {
        $report = RenderReports::sloppy();
        $persistent = array_map(
            static fn (array $finding): array => ['baseline' => $finding, 'current' => $finding, 'lineShift' => 0],
            $report['findings'],
        );

        return [
            'comparison' => self::proceeded(
                $report,
                $report,
                ['new' => [], 'resolved' => [], 'persistent' => $persistent],
                [self::CONFIGURATION_UNVERIFIABLE],
            ),
            'baseline' => $report,
            'current' => $report,
        ];
    }

    /**
     * clean → sloppy with a tampered scoring version: refused at the version
     * facts (no caveats are collected past a version refusal), no deltas.
     *
     * @return array{comparison: array<string, mixed>, baseline: array<string, mixed>, current: array<string, mixed>}
     */
    public static function tampered(): array
    {
        $baseline = RenderReports::clean();
        $current = [...RenderReports::sloppy(), 'scoringVersion' => '0.0.0-tampered'];

        return [
            'comparison' => [
                'compatibility' => [
                    'comparable' => false,
                    'issues' => [[
                        'code' => 'scoring-version',
                        'message' => "scoring versions differ ({$baseline['scoringVersion']} vs 0.0.0-tampered): measurement semantics are not compatible",
                    ]],
                    'caveats' => [],
                ],
                'evidence' => ['providers' => []],
            ],
            'baseline' => $baseline,
            'current' => $current,
        ];
    }

    /**
     * A refused pair that still carries caveats (a scored-basis issue found
     * after the version facts), plus several issues.
     *
     * @return array{comparison: array<string, mixed>, baseline: array<string, mixed>, current: array<string, mixed>}
     */
    public static function refusedWithCaveats(): array
    {
        $baseline = RenderReports::clean();
        $current = RenderReports::functionFree();

        return [
            'comparison' => [
                'compatibility' => [
                    'comparable' => false,
                    'issues' => [
                        [
                            'code' => 'configuration',
                            'message' => 'source configurations differ (exclude/classify): the audits measured different source semantics',
                        ],
                        [
                            'code' => 'scored-measurement',
                            'message' => 'scored analysis "trellis.duplication" records different measurement semantics: options',
                        ],
                    ],
                    'caveats' => [self::SOURCE_SCOPE_CHANGED],
                ],
                'evidence' => ['providers' => []],
            ],
            'baseline' => $baseline,
            'current' => $current,
        ];
    }

    /**
     * sloppy → clean (an improvement) exercising every delta shape: negative
     * and fractional deltas, sides that appear/disappear (an advisory
     * analysis added), gained/lost values, state transitions, and resolved
     * findings whose summaries carry Markdown-hostile text.
     *
     * @return array{comparison: array<string, mixed>, baseline: array<string, mixed>, current: array<string, mixed>}
     */
    public static function improvement(): array
    {
        $baseline = RenderReports::sloppy();
        $current = RenderReports::clean();
        $comparison = self::proceeded(
            $baseline,
            $current,
            [
                'new' => [[
                    'kind' => 'graph.unresolved-import',
                    'path' => 'src/Beta.php',
                    'range' => ['start' => ['line' => 4], 'end' => ['line' => 4]],
                    'summary' => "unresolved runtime 'App\\Missing': no declaring file | not in scope\nsee facts",
                ]],
                'resolved' => $baseline['findings'],
                'persistent' => [],
            ],
            [self::CONFIGURATION_UNVERIFIABLE, self::SOURCE_SCOPE_CHANGED],
        );
        $comparison['score'] = ['baseline' => 54, 'current' => 41.25, 'delta' => -12.75];
        $comparison['metrics'] = [
            ...$comparison['metrics'],
            ['id' => 'provider.jscpd.duplication.clone-pairs', 'baseline' => null, 'current' => ['state' => 'complete', 'value' => 2]],
            ['id' => 'zz.gained-value', 'baseline' => ['state' => 'not-applicable'], 'current' => ['state' => 'complete', 'value' => 0.123456]],
            ['id' => 'zz.lost-metric', 'baseline' => ['state' => 'unsupported'], 'current' => null],
            ['id' => 'zz.same-state', 'baseline' => ['state' => 'not-applicable'], 'current' => ['state' => 'not-applicable']],
            ['id' => 'zz.state-change', 'baseline' => ['state' => 'unsupported'], 'current' => ['state' => 'not-applicable']],
            [
                'id' => 'zz.tiny|delta',
                'baseline' => ['state' => 'complete', 'value' => 0.1],
                'current' => ['state' => 'complete', 'value' => 0.30000000000000004],
                'delta' => 0.20000000000000004,
            ],
        ];

        return ['comparison' => $comparison, 'baseline' => $baseline, 'current' => $current];
    }
}
