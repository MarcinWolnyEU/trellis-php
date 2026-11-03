<?php

declare(strict_types=1);

namespace Trellis\Report;

use Trellis\Support\Num;
use Trellis\Support\Untrusted;

/**
 * Port of src/report/audit-terminal.ts — render the native audit report as
 * the default human-readable terminal summary, with bounded findings and
 * traceable score contributions (SPEC §12, trellis-a059).
 *
 * Plain text only: no ANSI escapes and no TTY detection — pipes and CI logs
 * stay clean, exactly as upstream (progress output on a TTY is the CLI's
 * concern, never the renderer's).
 *
 * Options (all optional, upstream `AuditTerminalOptions`):
 * `hotspotLimit` (maximum ranked hotspots shown), `findingLimit` (maximum
 * non-hotspot findings shown), `providerFindingLimit` (maximum provider
 * findings shown per optional analysis); totals are always printed.
 *
 * @phpstan-type AuditTerminalOptions array{hotspotLimit?: int, findingLimit?: int, providerFindingLimit?: int, phpSecurity?: list<string>}
 */
final class AuditTerminal
{
    /**
     * The headline block: title, score (direction + version), completeness, run metadata.
     *
     * @param array<string, mixed> $report
     * @return list<string>
     */
    private static function headerLines(array $report): array
    {
        $lines = [
            'trellis audit · ' . AuditFormat::repoLabel($report),
            AuditFormat::scoreHeadline($report),
            "completeness: {$report['completeness']}",
        ];
        if (isset($report['run']['auditedAt'])) {
            $duration = isset($report['run']['durationMs'])
                ? ' · ' . AuditFormat::formatNumber($report['run']['durationMs']) . 'ms'
                : '';
            $lines[] = "audited {$report['run']['auditedAt']}{$duration}";
        }

        return $lines;
    }

    /**
     * The source-coverage block: one line per non-empty scope (§3.1).
     *
     * @param array<string, mixed> $report
     * @return list<string>
     */
    private static function coverageLines(array $report): array
    {
        $rows = AuditFormat::coverageRows($report['sourceCoverage']);
        $scopeWidth = Text::columnWidth(5, array_column($rows, 'scope'));
        $lines = ['source coverage'];
        foreach ($rows as $row) {
            $parts = [Num::jsString($row['files']) . ' file' . ((float) $row['files'] === 1.0 ? '' : 's')];
            if (isset($row['sloc'])) {
                $parts[] = Num::jsString($row['sloc']) . ' sloc';
            }
            if (isset($row['note'])) {
                $parts[] = $row['note'];
            }
            $lines[] = '  ' . Text::pad($row['scope'], $scopeWidth) . '  ' . implode(' · ', $parts);
        }

        return $lines;
    }

    /**
     * The score-contribution block: per-dimension points with their traceable raw metrics (§7).
     *
     * @param array<string, mixed> $report
     * @return list<string>
     */
    private static function contributionLines(array $report): array
    {
        $contributions = $report['score']['contributions'];
        $dimensionWidth = Text::columnWidth(9, array_column($contributions, 'dimension'));
        $lines = ['score contributions (traceable to raw metrics)'];
        foreach ($contributions as $contribution) {
            $lines[] = '  ' . Text::pad($contribution['dimension'], $dimensionWidth) . '  '
                . Text::padStart(AuditFormat::formatNumber($contribution['points']), 3)
                . ' pts · ' . implode(', ', $contribution['metricIds']);
        }

        return $lines;
    }

    /**
     * The raw-metric block: every metric, state-aware (§3.3, §6.1).
     *
     * @param array<string, mixed> $report
     * @return list<string>
     */
    private static function metricLines(array $report): array
    {
        $metrics = AuditFormat::sortedMetrics($report);
        $idWidth = Text::columnWidth(6, array_column($metrics, 'id'));
        $lines = ['metrics'];
        foreach ($metrics as $metric) {
            $lines[] = '  ' . Text::pad($metric['id'], $idWidth) . '  ' . AuditFormat::formatMetric($metric);
        }

        return $lines;
    }

    /**
     * One bounded finding block (header + located rows); empty when there are none.
     *
     * @param array{shown: list<array<string, mixed>>, total: int} $findings
     * @return list<string>
     */
    private static function boundedFindingLines(
        string $title,
        array $findings,
        bool $ranked = false,
        ?string $noneLabel = null,
    ): array {
        if ($findings['total'] === 0) {
            return $noneLabel === null ? [] : [$noneLabel];
        }
        $shown = count($findings['shown']);
        $header = $ranked
            ? "{$title} (top {$shown} of {$findings['total']})"
            : "{$title} ({$shown} of {$findings['total']})";
        $kindWidth = Text::columnWidth(4, array_column($findings['shown'], 'kind'));
        $lines = [$header];
        foreach ($findings['shown'] as $finding) {
            $lines[] = '  ' . Text::pad($finding['kind'], $kindWidth) . '  ' . AuditFormat::findingLocation($finding)
                . " · {$finding['summary']}" . CloneContext::cloneReviewContext($finding);
        }

        return $lines;
    }

    /**
     * The safeguard block: configuration evidence, explicitly outside the score (§5.5).
     *
     * @param array<string, mixed> $report
     * @return list<string>
     */
    private static function safeguardLines(array $report): array
    {
        $idWidth = Text::columnWidth(9, array_column($report['safeguards'], 'id'));
        $lines = ['safeguards (configuration evidence — never folded into the score)'];
        foreach ($report['safeguards'] as $result) {
            $locations = implode(', ', array_map(
                static fn(array $location): string => AuditFormat::formatLocation($location['path'], $location['range'] ?? null),
                $result['locations'],
            ));
            $where = $locations === '' ? '' : " · {$locations}";
            $notes = isset($result['notes']) ? " · {$result['notes']}" : '';
            $lines[] = '  ' . Text::pad($result['id'], $idWidth) . "  {$result['evidence']}{$where}{$notes}";
        }

        return $lines;
    }

    /**
     * Render a §6.4 audit report as the default human-readable terminal summary.
     *
     * @param array<string, mixed> $report a contract audit report
     * @param AuditTerminalOptions $options
     */
    public static function renderAuditTerminal(array $report, array $options = []): string
    {
        // Every string of the report can come from the audited workspace (file names, specifiers, notes): shown, never
        // acted on by the terminal or the CI log (trellis-php hardening, docs/parity/report.md).
        $report = Untrusted::visibleDeep($report);
        $options['phpSecurity'] = array_map(Untrusted::visible(...), $options['phpSecurity'] ?? []);
        $sections = [
            self::headerLines($report),
            self::coverageLines($report),
            self::contributionLines($report),
            self::metricLines($report),
            self::boundedFindingLines(
                'hotspots',
                AuditFormat::boundFindings(
                    AuditFormat::hotspotFindings($report),
                    $options['hotspotLimit'] ?? AuditFormat::DEFAULT_HOTSPOT_LIMIT,
                ),
                ranked: true,
                noneLabel: 'hotspots: none',
            ),
            self::boundedFindingLines(
                'findings',
                AuditFormat::boundFindings(
                    AuditFormat::otherFindings($report),
                    $options['findingLimit'] ?? AuditFormat::DEFAULT_HOTSPOT_LIMIT,
                ),
            ),
            self::safeguardLines($report),
            $options['phpSecurity'],
            AuditTerminalProviders::providerAnalysisLines(
                $report,
                $options['providerFindingLimit'] ?? AuditFormat::DEFAULT_HOTSPOT_LIMIT,
            ),
        ];
        $sections = array_filter($sections, static fn(array $section): bool => $section !== []);

        return implode("\n\n", array_map(static fn(array $section): string => implode("\n", $section), $sections));
    }
}
