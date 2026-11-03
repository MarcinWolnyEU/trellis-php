<?php

declare(strict_types=1);

namespace Trellis\Tests\Report\Fixtures;

use Trellis\Tests\Contract\Fixtures\Arr;

/**
 * The byte-parity catalogue: every input whose terminal, Markdown and JSON
 * renderings are pinned in `tests/Report/__golden__/`.
 *
 * The golden files are produced by upstream's own renderers
 * (src/report/*.ts @ 5dc9442, run under bun with zod 4.4.3) over exactly
 * these inputs serialized to JSON — see docs/parity/report.md §4 for the
 * regeneration recipe — so a passing golden test means trellis-php renders
 * byte-identically to upstream for equivalent input.
 */
final class GoldenCases
{
    /**
     * Audit-report cases: name → report (+ renderer options).
     *
     * @return array<string, array{report: array<string, mixed>, options: array<string, int>}>
     */
    public static function audits(): array
    {
        $cases = [];
        foreach (RenderReports::FIXTURE_KINDS as $kind) {
            $cases[$kind] = ['report' => RenderReports::fixture($kind), 'options' => []];
        }
        $cases['sloppy-bounded'] = ['report' => RenderReports::sloppy(), 'options' => ['hotspotLimit' => 2]];
        $cases['no-run'] = ['report' => Arr::omit(RenderReports::clean(), 'run'), 'options' => []];
        $cases['other-findings'] = ['report' => self::withOtherFindings(), 'options' => []];
        $cases['other-findings-bounded'] = [
            'report' => self::withOtherFindings(),
            'options' => ['hotspotLimit' => 0, 'findingLimit' => 2],
        ];

        $pair = RenderReports::clonePair();
        $cases['clone-pair'] = ['report' => $pair, 'options' => []];
        $cases['legacy'] = ['report' => RenderReports::legacy($pair), 'options' => []];
        $providers = [
            'providers-complete' => [RenderReports::jscpdComplete()],
            'providers-zero' => [RenderReports::jscpdZero()],
            'providers-mixed' => [RenderReports::jscpdIncomplete(), RenderReports::sonarphpUnsupported()],
            'providers-gated' => [RenderReports::sonarphpUnsupported()],
            'providers-unrequested' => [RenderReports::sonarphpUnsupported(), RenderReports::unrequested()],
            'providers-dead-code' => [RenderReports::deadCodeComplete()],
            'providers-unavailable' => [
                RenderReports::deptracUnavailable(),
                RenderReports::unsupported('jscpd', 'adapter not delivered in trellis-php phase 1', 'near'),
            ],
            'providers-many' => [RenderReports::jscpdMany()],
        ];
        foreach ($providers as $name => $analyses) {
            $cases[$name] = ['report' => RenderReports::withAnalyses($pair, $analyses), 'options' => []];
        }
        $cases['providers-many-bounded'] = [
            'report' => $cases['providers-many']['report'],
            'options' => ['providerFindingLimit' => 3],
        ];
        $cases['sloppy-negative-limits'] = ['report' => RenderReports::sloppy(), 'options' => ['hotspotLimit' => -1]];

        return $cases;
    }

    /**
     * Comparison cases: name → comparison, both reports (+ renderer options).
     *
     * @return array<string, array{comparison: array<string, mixed>, baseline: array<string, mixed>, current: array<string, mixed>, options: array<string, int>}>
     */
    public static function comparisons(): array
    {
        $cases = [
            'clean-to-sloppy' => [...Comparisons::cleanToSloppy(), 'options' => []],
            'clean-to-sloppy-bounded' => [...Comparisons::cleanToSloppy(), 'options' => ['metricLimit' => 1, 'findingLimit' => 1]],
            'tampered' => [...Comparisons::tampered(), 'options' => []],
            'refused-with-caveats' => [...Comparisons::refusedWithCaveats(), 'options' => []],
            'sloppy-to-sloppy' => [...Comparisons::sloppyToSloppy(), 'options' => []],
            'improvement' => [...Comparisons::improvement(), 'options' => []],
            'improvement-bounded' => [...Comparisons::improvement(), 'options' => ['metricLimit' => 3, 'findingLimit' => 2]],
            'improvement-unbounded' => [...Comparisons::improvement(), 'options' => ['metricLimit' => 100, 'findingLimit' => 100]],
            // `slice(0, negative)` drops from the end in both languages.
            'improvement-negative-limits' => [...Comparisons::improvement(), 'options' => ['metricLimit' => -30, 'findingLimit' => -1]],
        ];

        return $cases;
    }

    /**
     * The clean report plus located non-hotspot evidence (unresolved
     * references, a broken safeguard reference with a pipe in its summary).
     *
     * @return array<string, mixed>
     */
    public static function withOtherFindings(): array
    {
        $report = RenderReports::clean();
        $report['findings'] = [
            [
                'kind' => 'graph.unresolved-import',
                'path' => 'src/Beta.php',
                'range' => ['start' => ['line' => 4], 'end' => ['line' => 4]],
                'summary' => "unresolved runtime 'App\\Missing': no declaring file in the analyzed scope",
            ],
            [
                'kind' => 'graph.unresolved-import',
                'path' => 'src/Beta.php',
                'range' => ['start' => ['line' => 9, 'column' => 3], 'end' => ['line' => 11, 'column' => 1]],
                'summary' => "unresolved include '(non-literal)': dynamic include path",
            ],
            [
                'kind' => 'safeguard.broken-reference',
                'path' => 'composer.json',
                'range' => ['start' => ['line' => 12], 'end' => ['line' => 12]],
                'summary' => "scripts.lint references 'tools/lint.sh', which does not exist | check\nthe path",
            ],
        ];

        return $report;
    }
}
