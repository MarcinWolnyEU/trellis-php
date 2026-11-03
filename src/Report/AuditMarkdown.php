<?php

declare(strict_types=1);

namespace Trellis\Report;

use Trellis\Support\Num;
use Trellis\Support\Untrusted;

/**
 * Port of src/report/audit-markdown.ts — render the native audit report as a
 * bounded Markdown summary, with bounded findings and traceable score
 * contributions (SPEC §12, trellis-a059).
 *
 * Options (all optional, upstream `AuditMarkdownOptions`):
 * `hotspotLimit` (maximum ranked hotspots shown), `findingLimit` (maximum
 * non-hotspot findings shown), `providerFindingLimit` (maximum provider
 * findings shown per optional analysis); totals are always printed.
 *
 * @phpstan-type AuditMarkdownOptions array{hotspotLimit?: int, findingLimit?: int, providerFindingLimit?: int}
 */
final class AuditMarkdown
{
    /**
     * Render the bounded finding table rows shared by the hotspot and findings sections.
     *
     * @param list<array<string, mixed>> $findings
     * @return list<string>
     */
    private static function findingRows(array $findings): array
    {
        return array_map(
            static fn(array $finding): string => '| ' . Text::cell($finding['kind'])
                . ' | ' . Text::cell(AuditFormat::findingLocation($finding))
                . ' | ' . Text::cell($finding['summary'] . CloneContext::cloneReviewContext($finding)) . ' |',
            $findings,
        );
    }

    /**
     * Render a §6.4 audit report as a bounded Markdown summary.
     *
     * @param array<string, mixed> $report a contract audit report
     * @param AuditMarkdownOptions $options
     */
    public static function renderAuditMarkdown(array $report, array $options = []): string
    {
        $report = Untrusted::visibleDeep($report); // free text is escaped per cell below; no control reaches the page
        $sections = [
            [
                '# trellis audit — ' . Text::cell(AuditFormat::repoLabel($report)),
                '',
                '**' . AuditFormat::scoreHeadline($report) . "** · completeness: {$report['completeness']}",
            ],
            self::coverageSection($report),
            self::contributionsSection($report),
            self::metricsSection($report),
            self::hotspotsSection($report, $options['hotspotLimit'] ?? AuditFormat::DEFAULT_HOTSPOT_LIMIT),
            self::findingsSection($report, $options['findingLimit'] ?? AuditFormat::DEFAULT_HOTSPOT_LIMIT),
            self::safeguardsSection($report),
            AuditMarkdownProviders::providerAnalysesSection(
                $report,
                $options['providerFindingLimit'] ?? AuditFormat::DEFAULT_HOTSPOT_LIMIT,
            ),
        ];

        return implode("\n", self::joinSections($sections));
    }

    /**
     * The non-empty sections, one blank line between consecutive ones.
     *
     * @param list<list<string>> $sections
     * @return list<string>
     */
    private static function joinSections(array $sections): array
    {
        $lines = [];
        foreach ($sections as $section) {
            if ($section === []) {
                continue;
            }
            if ($lines !== []) {
                $lines[] = '';
            }
            array_push($lines, ...$section);
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $report
     * @return list<string>
     */
    private static function coverageSection(array $report): array
    {
        $lines = ['## Source coverage', '', '| scope | files | sloc | note |', '|---|---|---|---|'];
        foreach (AuditFormat::coverageRows($report['sourceCoverage']) as $row) {
            $sloc = isset($row['sloc']) ? Num::jsString($row['sloc']) : '';
            $lines[] = '| ' . Text::cell($row['scope']) . ' | ' . Num::jsString($row['files']) . " | {$sloc} | "
                . Text::cell($row['note'] ?? '') . ' |';
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $report
     * @return list<string>
     */
    private static function contributionsSection(array $report): array
    {
        $lines = [
            '## Score contributions',
            '',
            'Every point traces to raw metrics on this report (SPEC §7).',
            '',
            '| dimension | points | traceable metrics |',
            '|---|---|---|',
        ];
        foreach ($report['score']['contributions'] as $contribution) {
            $lines[] = '| ' . Text::cell($contribution['dimension']) . ' | ' . Num::jsString($contribution['points']) . ' | '
                . Text::cell(implode(', ', $contribution['metricIds'])) . ' |';
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $report
     * @return list<string>
     */
    private static function metricsSection(array $report): array
    {
        $lines = ['## Metrics', '', '| metric | value |', '|---|---|'];
        foreach (AuditFormat::sortedMetrics($report) as $metric) {
            $lines[] = '| ' . Text::cell($metric['id']) . ' | ' . Text::cell(AuditFormat::formatMetric($metric)) . ' |';
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $report
     * @return list<string>
     */
    private static function hotspotsSection(array $report, int $hotspotLimit): array
    {
        $hotspots = AuditFormat::boundFindings(AuditFormat::hotspotFindings($report), $hotspotLimit);
        $lines = ['## Hotspots (top ' . count($hotspots['shown']) . " of {$hotspots['total']})", ''];
        if ($hotspots['shown'] === []) {
            $lines[] = 'No ranked hotspots.';
        } else {
            array_push($lines, '| kind | location | summary |', '|---|---|---|', ...self::findingRows($hotspots['shown']));
        }

        return $lines;
    }

    /**
     * The non-hotspot findings; empty (no section) when there are none.
     *
     * @param array<string, mixed> $report
     * @return list<string>
     */
    private static function findingsSection(array $report, int $findingLimit): array
    {
        $others = AuditFormat::boundFindings(AuditFormat::otherFindings($report), $findingLimit);
        if ($others['total'] === 0) {
            return [];
        }

        return [
            '## Findings (' . count($others['shown']) . " of {$others['total']})",
            '',
            '| kind | location | summary |',
            '|---|---|---|',
            ...self::findingRows($others['shown']),
        ];
    }

    /**
     * @param array<string, mixed> $report
     * @return list<string>
     */
    private static function safeguardsSection(array $report): array
    {
        $lines = [
            '## Safeguards',
            '',
            'Configuration evidence only — safeguards never enter the sloppiness index (SPEC §5.5).',
            '',
            '| safeguard | evidence | locations | notes |',
            '|---|---|---|---|',
        ];
        foreach ($report['safeguards'] as $result) {
            $locations = implode(', ', array_map(
                static fn(array $location): string => AuditFormat::formatLocation($location['path'], $location['range'] ?? null),
                $result['locations'],
            ));
            $lines[] = '| ' . Text::cell($result['id']) . ' | ' . Text::cell($result['evidence']) . ' | ' . Text::cell($locations) . ' | '
                . Text::cell($result['notes'] ?? '') . ' |';
        }

        return $lines;
    }
}
