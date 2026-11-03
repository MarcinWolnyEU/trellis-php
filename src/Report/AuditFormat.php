<?php

declare(strict_types=1);

namespace Trellis\Report;

use Trellis\Contract\Coverage;
use Trellis\Support\Num;
use UnexpectedValueException;

/**
 * Port of src/report/audit-format.ts — shared presentation helpers for the
 * §6.4 metric-report renderers (SPEC §12, trellis-a059). Everything here is
 * pure text shaping over the contract audit report — no I/O, no clock, no
 * re-measurement — so the terminal, JSON, and Markdown views can never
 * disagree about a number, a location, or a ranking.
 *
 * Presentation rules pinned here (SPEC §3.4, §12):
 *
 * - The sloppiness index is always rendered with its direction
 *   (`lower is better`) and the scoring version, as `N/100` — never as a
 *   percentage, so output can never read as "percent of bad code".
 * - Findings render as usable relative locations: `path:line` or
 *   `path:start-end` (1-based lines; the end is omitted when it equals the
 *   start).
 * - Hotspots are the ranked measurement findings (complexity hotspots,
 *   clone groups, import cycles); producers rank within their kind and the
 *   report's deterministic order is preserved — renderers only bound the
 *   list, they never re-rank it.
 *
 * Reports, findings and metrics are the contract's plain arrays
 * (`Trellis\Contract\Report::auditReport()` shapes).
 */
final class AuditFormat
{
    /** Finding kinds that are ranked measurement hotspots (SPEC §5). */
    public const HOTSPOT_KINDS = [
        'complexity.hotspot',
        'duplication.clone-group',
        'import-cycle',
    ];

    /** Default bound for hotspot/finding lists in the bounded summaries (SPEC §12). */
    public const DEFAULT_HOTSPOT_LIMIT = 10;

    /** Human-readable score directions, keyed by the contract literal (§3.4). */
    private const DIRECTION_LABELS = [
        'lower-is-better' => 'lower is better',
    ];

    /**
     * Deterministic number formatting: integers stay integers, decimals trim
     * to ≤4 places (`String(Number(value.toFixed(4)))`).
     */
    public static function formatNumber(int|float $value): string
    {
        return Num::jsString((float) Num::toFixed($value, 4));
    }

    /**
     * `path:start` or `path:start-end` (1-based lines; end omitted when it
     * equals the start); control characters in the path are shown escaped
     * ({@see Text::visible()}).
     *
     * @param array{start: array{line: int}, end: array{line: int}}|null $range
     */
    public static function formatLocation(string $path, ?array $range = null): string
    {
        $path = Text::visible($path); // a path may hold a newline or a terminal escape: show it, never act on it
        if ($range === null) {
            return $path;
        }

        return $range['end']['line'] === $range['start']['line']
            ? "{$path}:{$range['start']['line']}"
            : "{$path}:{$range['start']['line']}-{$range['end']['line']}";
    }

    /**
     * A finding's usable relative location (`path:line[-line]`, SPEC §6.2).
     *
     * @param array<string, mixed> $finding
     */
    public static function findingLocation(array $finding): string
    {
        return self::formatLocation($finding['path'], $finding['range'] ?? null);
    }

    /**
     * Human unit suffix; bare `count` metrics read better without one.
     *
     * @param array<string, mixed> $metric
     */
    private static function unitSuffix(array $metric): string
    {
        return $metric['unit'] === 'count' ? '' : " {$metric['unit']}";
    }

    /**
     * State-aware metric rendering (SPEC §3.3, §6.1). A complete metric shows
     * `value unit` plus its raw numerator/denominator pair when carried; an
     * incomplete metric always says what could not be analyzed (with its
     * partial value when one exists); `not-applicable`/`unsupported` never
     * invent a value.
     *
     * @param array<string, mixed> $metric
     */
    public static function formatMetric(array $metric): string
    {
        switch ($metric['state']) {
            case 'complete':
                $pair = isset($metric['numerator'], $metric['denominator'])
                    ? ' (' . self::formatNumber($metric['numerator']) . '/' . self::formatNumber($metric['denominator']) . ')'
                    : '';

                return self::formatNumber($metric['value'] ?? 0) . self::unitSuffix($metric) . $pair;
            case 'incomplete':
                $partial = isset($metric['value'])
                    ? self::formatNumber($metric['value']) . self::unitSuffix($metric) . ' · '
                    : '';

                return $partial . 'incomplete — ' . ($metric['reason'] ?? 'analysis did not finish');
            case 'not-applicable':
                return 'n/a';
            case 'unsupported':
                return 'unsupported';
        }

        throw new UnexpectedValueException("unknown metric state \"{$metric['state']}\"");
    }

    /**
     * The report's metrics sorted by id (defensive — the core builds the map sorted).
     *
     * @param array<string, mixed> $report
     * @return list<array<string, mixed>>
     */
    public static function sortedMetrics(array $report): array
    {
        $metrics = array_values($report['metrics']);
        usort($metrics, static fn(array $a, array $b): int => strcmp($a['id'], $b['id']));

        return $metrics;
    }

    /**
     * The ranked measurement findings (hotspots), in the report's deterministic order (§3.2).
     *
     * @param array<string, mixed> $report
     * @return list<array<string, mixed>>
     */
    public static function hotspotFindings(array $report): array
    {
        return array_values(array_filter(
            $report['findings'],
            static fn(array $finding): bool => in_array($finding['kind'], self::HOTSPOT_KINDS, true),
        ));
    }

    /**
     * Located evidence that is not a ranked hotspot (unresolved imports, broken safeguard references).
     *
     * @param array<string, mixed> $report
     * @return list<array<string, mixed>>
     */
    public static function otherFindings(array $report): array
    {
        return array_values(array_filter(
            $report['findings'],
            static fn(array $finding): bool => !in_array($finding['kind'], self::HOTSPOT_KINDS, true),
        ));
    }

    /**
     * Bound a finding list without re-ranking it (bounded summaries, SPEC
     * §12); the total is always reported beside the shown slice.
     *
     * @param list<array<string, mixed>> $findings
     * @return array{shown: list<array<string, mixed>>, total: int}
     */
    public static function boundFindings(array $findings, int $limit): array
    {
        return ['shown' => self::slice($findings, $limit), 'total' => count($findings)];
    }

    /**
     * The one headline line (SPEC §3.4, §12): the index with its direction and
     * the scoring version, as `N/100` — never a percentage. A partial headline
     * (missing analysis) is flagged on the same line, so an incomplete report
     * can never look like a clean bill.
     *
     * @param array<string, mixed> $report
     */
    public static function scoreHeadline(array $report): string
    {
        $partial = $report['score']['partial'] ? ' · PARTIAL (missing analysis is never zero debt)' : '';
        $direction = self::DIRECTION_LABELS[$report['score']['direction']] ?? $report['score']['direction'];

        return 'sloppiness index ' . self::formatNumber($report['score']['index']) . '/100 · '
            . "{$direction} · scoring {$report['scoringVersion']}{$partial}";
    }

    /**
     * Flatten source coverage into ordered rows, one per non-empty scope in
     * the contract's scope order (§3.1); absent scopes are omitted.
     *
     * @param array<string, array{files: int, sloc?: int, note?: string}> $coverage
     * @return list<array{scope: string, files: int, sloc?: int, note?: string}>
     */
    public static function coverageRows(array $coverage): array
    {
        $rows = [];
        foreach (Coverage::COVERAGE_SCOPES as $scope) {
            if (!isset($coverage[$scope])) {
                continue;
            }
            $entry = $coverage[$scope];
            $row = ['scope' => $scope, 'files' => $entry['files']];
            if (isset($entry['sloc'])) {
                $row['sloc'] = $entry['sloc'];
            }
            if (isset($entry['note'])) {
                $row['note'] = $entry['note'];
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Display label for the audited repo: the manifest identity when
     * declared, else the root path (§8).
     *
     * @param array<string, mixed> $report
     */
    public static function repoLabel(array $report): string
    {
        return Text::visible($report['repo']['identity'] ?? $report['repo']['root']);
    }

    /**
     * `list.slice(0, limit)`: `array_slice` with a length has the same
     * semantics, including a negative limit (stop that many from the end).
     *
     * @template T
     * @param list<T> $list
     * @return list<T>
     *
     * @internal shared by the Report renderers only
     */
    public static function slice(array $list, int $limit): array
    {
        return array_slice(array_values($list), 0, $limit);
    }
}
