<?php

declare(strict_types=1);

namespace Trellis\Report;

use Trellis\Support\Untrusted;

/**
 * Port of src/report/compare-render.ts — comparison renderers (SPEC §9, §12,
 * trellis-9a88): the terminal and Markdown views of a report comparison
 * between two saved §6.4 report artifacts (the JSON view is the structured
 * comparison itself). Both views lead with comparability: an incompatible
 * pair is reported explicitly with its reasons (never silently compared, so
 * no deltas exist to show), and caveats (`configuration-unverifiable`,
 * `source-scope-changed`) are always printed beside a proceeded comparison.
 * Deltas are bounded summaries with totals printed; the index delta always
 * carries its direction (`lower is better`) and the scoring version (§3.4).
 *
 * Pure text shaping over already-compared artifacts — no I/O, no clock.
 *
 * The comparison is upstream's `ReportComparison` (compare/compare.ts,
 * compare/diff.ts, compare/compatibility.ts) as a plain array:
 *
 * - `compatibility`: `{comparable: bool, issues: list<{code, message}>, caveats: list<{code, message}>}`;
 * - `score?`: `{baseline: number, current: number, delta: number}`;
 * - `metrics?`: `list<{id, baseline: {state, value?}|null, current: {state, value?}|null, delta?: number}>`;
 * - `findings?`: `{new: list<finding>, resolved: list<finding>, persistent: list<{baseline, current, lineShift}>}`;
 * - `evidence`: the per-provider evidence comparison (not rendered here).
 *
 * Optional members are absent keys (never `null`); a metric side is `null`
 * when the metric is absent from that report.
 *
 * Options (all optional, upstream `ComparisonRenderOptions`): `metricLimit`
 * (maximum metric-delta rows shown), `findingLimit` (maximum new/resolved
 * findings listed each); totals are always printed.
 *
 * @phpstan-type ComparisonRenderOptions array{metricLimit?: int, findingLimit?: int}
 */
final class CompareRender
{
    private const DEFAULT_METRIC_LIMIT = 10;

    private const DEFAULT_FINDING_LIMIT = 10;

    /** `+6` / `-2` / `0` — a signed delta with deterministic formatting. */
    private static function formatDelta(int|float $delta): string
    {
        return $delta > 0 ? '+' . AuditFormat::formatNumber($delta) : AuditFormat::formatNumber($delta);
    }

    /**
     * One side of a metric delta: the value, the state label, or `—` when absent.
     *
     * @param array{state: string, value?: int|float}|null $side
     */
    private static function formatSide(?array $side): string
    {
        if ($side === null) {
            return '—';
        }

        return isset($side['value']) ? AuditFormat::formatNumber($side['value']) : $side['state'];
    }

    /**
     * The metric deltas that actually moved: a non-zero value delta, an
     * appeared/disappeared side, a gained/lost value, or a state transition.
     * Two valueless sides in the same state (e.g. `not-applicable` on both)
     * are unchanged.
     *
     * @param list<array<string, mixed>> $deltas
     * @return list<array<string, mixed>>
     */
    private static function changedMetrics(array $deltas): array
    {
        return array_values(array_filter($deltas, static function (array $delta): bool {
            if (isset($delta['delta'])) {
                return (float) $delta['delta'] !== 0.0;
            }
            $baseline = $delta['baseline'];
            $current = $delta['current'];
            if ($baseline === null || $current === null) {
                return true;
            }
            if (isset($baseline['value']) !== isset($current['value'])) {
                return true;
            }

            return $baseline['state'] !== $current['state'];
        }));
    }

    /**
     * Compatibility block shared by both renderers: the verdict, issues, and caveats.
     *
     * @param array<string, mixed> $comparison
     * @return list<string>
     */
    private static function compatibilityLines(array $comparison): array
    {
        $compatibility = $comparison['compatibility'];
        $lines = [];
        if ($compatibility['comparable']) {
            $lines[] = 'comparable: yes — measurement semantics match (SPEC §3.5)';
        } else {
            $lines[] = 'comparable: NO — the reports were not compared:';
            foreach ($compatibility['issues'] as $issue) {
                $lines[] = "  {$issue['code']}: {$issue['message']}";
            }
        }
        foreach ($compatibility['caveats'] as $caveat) {
            $lines[] = "  caveat ({$caveat['code']}): {$caveat['message']}";
        }

        return $lines;
    }

    /** `… (+N more)` rows: how many entries the bound left out. */
    private static function rest(int $total, int $limit): int
    {
        return $total - min($total, $limit);
    }

    /**
     * Bounded finding-list lines for one classification (`new` / `resolved`).
     *
     * @param list<array<string, mixed>> $findings
     * @return list<string>
     */
    private static function findingLines(string $title, array $findings, int $limit): array
    {
        if ($findings === []) {
            return [];
        }
        $lines = ["  {$title}:"];
        foreach (AuditFormat::slice($findings, $limit) as $finding) {
            $lines[] = "    {$finding['kind']} " . AuditFormat::findingLocation($finding) . " — {$finding['summary']}";
        }
        $rest = self::rest(count($findings), $limit);
        if ($rest > 0) {
            $lines[] = "    … (+{$rest} more)";
        }

        return $lines;
    }

    /**
     * Bounded markdown finding table for one classification (`new` / `resolved`).
     *
     * @param list<array<string, mixed>> $findings
     * @return list<string>
     */
    private static function findingTable(string $title, array $findings, int $limit): array
    {
        if ($findings === []) {
            return [];
        }
        $rows = [
            "### {$title} (" . count($findings) . ')',
            '',
            '| kind | location | summary |',
            '| --- | --- | --- |',
        ];
        foreach (AuditFormat::slice($findings, $limit) as $finding) {
            $rows[] = '| ' . Text::cell($finding['kind']) . ' | ' . Text::cell(AuditFormat::findingLocation($finding))
                . ' | ' . Text::cell($finding['summary']) . ' |';
        }
        $rest = self::rest(count($findings), $limit);
        if ($rest > 0) {
            $rows[] = "| … | | +{$rest} more |";
        }

        return $rows;
    }

    /**
     * The terminal score-delta line: both indices, the signed delta, direction, and scoring version.
     *
     * @param array<string, mixed> $comparison
     * @param array<string, mixed> $current
     * @return list<string>
     */
    private static function terminalScoreLine(array $comparison, array $current): array
    {
        if (!isset($comparison['score'])) {
            return [];
        }
        $score = $comparison['score'];

        return [
            '',
            'index: ' . AuditFormat::formatNumber($score['baseline']) . '/100 → '
                . AuditFormat::formatNumber($score['current']) . '/100 '
                . '(' . self::formatDelta($score['delta']) . ") · lower is better · scoring {$current['scoringVersion']}",
        ];
    }

    /**
     * The bounded terminal metric-delta list; the changed/total counts are always printed.
     *
     * @param array<string, mixed> $comparison
     * @return list<string>
     */
    private static function terminalMetricLines(array $comparison, int $limit): array
    {
        if (!isset($comparison['metrics'])) {
            return [];
        }
        $changed = self::changedMetrics($comparison['metrics']);
        $lines = ['', 'metric deltas: ' . count($changed) . ' changed of ' . count($comparison['metrics'])];
        foreach (AuditFormat::slice($changed, $limit) as $delta) {
            $movement = isset($delta['delta']) ? ' (' . self::formatDelta($delta['delta']) . ')' : '';
            $lines[] = "  {$delta['id']}: " . self::formatSide($delta['baseline']) . ' → '
                . self::formatSide($delta['current']) . $movement;
        }
        $rest = self::rest(count($changed), $limit);
        if ($rest > 0) {
            $lines[] = "  … (+{$rest} more)";
        }

        return $lines;
    }

    /**
     * The terminal finding-classification block: counts plus bounded new/resolved lists.
     *
     * @param array<string, mixed> $comparison
     * @return list<string>
     */
    private static function terminalFindingLines(array $comparison, int $limit): array
    {
        if (!isset($comparison['findings'])) {
            return [];
        }
        $findings = $comparison['findings'];

        return [
            '',
            'findings: ' . count($findings['new']) . ' new · ' . count($findings['resolved']) . ' resolved · '
                . count($findings['persistent']) . ' persistent',
            ...self::findingLines('new', $findings['new'], $limit),
            ...self::findingLines('resolved', $findings['resolved'], $limit),
        ];
    }

    /**
     * Render a report comparison as plain terminal text (no ANSI — pipes and
     * CI logs stay clean). Pure: every number comes from the comparison.
     *
     * @param array<string, mixed> $comparison upstream `ReportComparison`
     * @param array<string, mixed> $baseline the baseline audit report
     * @param array<string, mixed> $current the current audit report
     * @param ComparisonRenderOptions $options
     */
    public static function renderComparisonTerminal(
        array $comparison,
        array $baseline,
        array $current,
        array $options = [],
    ): string {
        // Artifacts are data: every string is shown, never acted on (trellis-php hardening, docs/parity/report.md).
        [$comparison, $baseline, $current] = Untrusted::visibleDeep([$comparison, $baseline, $current]);
        $lines = [
            'trellis compare · ' . AuditFormat::repoLabel($baseline) . ' → ' . AuditFormat::repoLabel($current),
            ...self::compatibilityLines($comparison),
            ...self::terminalScoreLine($comparison, $current),
            ...self::terminalMetricLines($comparison, $options['metricLimit'] ?? self::DEFAULT_METRIC_LIMIT),
            ...self::terminalFindingLines($comparison, $options['findingLimit'] ?? self::DEFAULT_FINDING_LIMIT),
        ];

        return implode("\n", $lines);
    }

    /**
     * The markdown index-delta section (a one-row table plus the direction/version note).
     *
     * @param array<string, mixed> $comparison
     * @param array<string, mixed> $current
     * @return list<string>
     */
    private static function markdownScoreSection(array $comparison, array $current): array
    {
        if (!isset($comparison['score'])) {
            return [];
        }
        $score = $comparison['score'];

        return [
            '',
            '## Index',
            '',
            '| baseline | current | delta |',
            '| --- | --- | --- |',
            '| ' . AuditFormat::formatNumber($score['baseline']) . '/100 | ' . AuditFormat::formatNumber($score['current'])
                . '/100 | ' . self::formatDelta($score['delta']) . ' |',
            '',
            'Lower is better · scoring ' . Text::cell($current['scoringVersion']) . '.',
        ];
    }

    /**
     * The bounded markdown metric-delta table; the changed/total counts are always printed.
     *
     * @param array<string, mixed> $comparison
     * @return list<string>
     */
    private static function markdownMetricSection(array $comparison, int $limit): array
    {
        if (!isset($comparison['metrics'])) {
            return [];
        }
        $changed = self::changedMetrics($comparison['metrics']);
        $lines = [
            '',
            '## Metric deltas (' . count($changed) . ' changed of ' . count($comparison['metrics']) . ')',
            '',
        ];
        if ($changed === []) {
            return $lines;
        }
        array_push($lines, '| metric | baseline | current | delta |', '| --- | --- | --- | --- |');
        foreach (AuditFormat::slice($changed, $limit) as $delta) {
            $lines[] = '| ' . Text::cell($delta['id']) . ' | ' . self::formatSide($delta['baseline']) . ' | '
                . self::formatSide($delta['current']) . ' | '
                . (isset($delta['delta']) ? self::formatDelta($delta['delta']) : '—') . ' |';
        }
        $rest = self::rest(count($changed), $limit);
        if ($rest > 0) {
            $lines[] = "| … | | | +{$rest} more |";
        }

        return $lines;
    }

    /**
     * The markdown finding-classification section: counts plus bounded new/resolved tables.
     *
     * @param array<string, mixed> $comparison
     * @return list<string>
     */
    private static function markdownFindingSection(array $comparison, int $limit): array
    {
        if (!isset($comparison['findings'])) {
            return [];
        }
        $findings = $comparison['findings'];

        return [
            '',
            '## Findings',
            '',
            count($findings['new']) . ' new · ' . count($findings['resolved']) . ' resolved · '
                . count($findings['persistent']) . ' persistent',
            '',
            ...self::findingTable('New', $findings['new'], $limit),
            ...self::findingTable('Resolved', $findings['resolved'], $limit),
        ];
    }

    /**
     * Render a report comparison as a bounded Markdown summary for pull
     * requests and docs. Same numbers as the terminal view — the JSON
     * comparison remains the full structured document.
     *
     * @param array<string, mixed> $comparison upstream `ReportComparison`
     * @param array<string, mixed> $baseline the baseline audit report
     * @param array<string, mixed> $current the current audit report
     * @param ComparisonRenderOptions $options
     */
    public static function renderComparisonMarkdown(
        array $comparison,
        array $baseline,
        array $current,
        array $options = [],
    ): string {
        [$comparison, $baseline, $current] = Untrusted::visibleDeep([$comparison, $baseline, $current]);
        $lines = [
            '# trellis compare — ' . Text::cell(AuditFormat::repoLabel($baseline)) . ' → ' . Text::cell(AuditFormat::repoLabel($current)),
            '',
            ...array_map(static fn(string $line): string => Text::cell(Text::trimStart($line)), self::compatibilityLines($comparison)),
            ...self::markdownScoreSection($comparison, $current),
            ...self::markdownMetricSection($comparison, $options['metricLimit'] ?? self::DEFAULT_METRIC_LIMIT),
            ...self::markdownFindingSection($comparison, $options['findingLimit'] ?? self::DEFAULT_FINDING_LIMIT),
        ];

        return implode("\n", $lines);
    }
}
