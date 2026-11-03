<?php

declare(strict_types=1);

namespace Trellis\Standards;

use Trellis\Support\Untrusted;

/**
 * Port of src/standards/drift-report.ts — the drift renderers (SPEC §11): the
 * projections of a drift report that `trellis drift` and the audit report's
 * drift section surface. Pure functions over the report: a per-file state
 * table for the terminal and a PR/issue-ready markdown table (the JSON
 * projection is the report array itself, `Json::pretty($report)`). They
 * compute nothing — every count comes from the report's `summary`.
 *
 * @phpstan-import-type DriftReportShape from Drift
 * @phpstan-import-type FileDrift from Drift
 */
final class DriftReport
{
    /** Glyph per state for the human table — pure ASCII so it composes with pipes/CI. */
    private const STATE_GLYPH = [
        'match' => 'ok',
        'allowed-delta' => 'allow',
        'drift' => 'DRIFT',
        'missing' => 'MISS',
        'extra' => 'extra',
    ];

    /**
     * Render a drift report as the default human-readable terminal table.
     *
     * @param DriftReportShape $report
     */
    public static function renderDriftTerminal(array $report): string
    {
        $report = Untrusted::visibleDeep($report); // divergence details quote the audited repository's files
        $pathWidth = 4;
        foreach ($report['files'] as $file) {
            $pathWidth = max($pathWidth, JsText::length($file['path']));
        }
        $lines = [
            sprintf('trellis drift · %s · canonical %s', $report['repo'], $report['canonicalVersion']),
            '',
            sprintf('  %s  %s  %s  note', JsText::pad('file', $pathWidth), JsText::pad('state', 6), JsText::pad('matcher', 11)),
        ];
        foreach ($report['files'] as $file) {
            $note = self::fileNote($file);
            $lines[] = JsText::trimEnd(sprintf(
                '  %s  %s  %s  %s',
                JsText::pad($file['path'], $pathWidth),
                JsText::pad(self::STATE_GLYPH[$file['state']] ?? $file['state'], 6),
                JsText::pad($file['matcher'], 11),
                $note,
            ));
        }
        $lines[] = '';
        $lines[] = self::summaryLine($report);

        return implode("\n", $lines);
    }

    /**
     * Render a drift report as a PR/issue-ready markdown table.
     *
     * @param DriftReportShape $report
     */
    public static function renderDriftMarkdown(array $report): string
    {
        $report = Untrusted::visibleDeep($report);
        $lines = [
            sprintf('# Canonical drift — %s', Untrusted::codeSpan($report['repo'])),
            '',
            sprintf('Canonical %s · %s', Untrusted::codeSpan($report['canonicalVersion']), self::summaryLine($report)),
            '',
            '| File | State | Matcher | Note |',
            '| --- | --- | --- | --- |',
        ];
        foreach ($report['files'] as $file) {
            $note = Untrusted::markdown(self::fileNote($file));
            $lines[] = sprintf(
                '| %s | %s | %s | %s |',
                Untrusted::codeSpan($file['path']),
                Untrusted::markdown($file['state']),
                Untrusted::markdown($file['matcher']),
                $note,
            );
        }
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * One-line note for a file's state: the divergences (drift/extra) or allow reasons.
     *
     * @param FileDrift $file
     */
    private static function fileNote(array $file): string
    {
        if ($file['state'] === 'drift' || $file['state'] === 'extra') {
            return implode('; ', array_map(
                static fn(array $d): string => $d['path'] === '' ? $d['detail'] : $d['path'] . ': ' . $d['detail'],
                $file['divergences'],
            ));
        }
        if ($file['state'] === 'allowed-delta') {
            return implode('; ', array_map(static fn(array $d): string => $d['reason'], $file['allowedBy']));
        }

        return '';
    }

    /**
     * `match 4 · extra 1 · drift 2 · missing 0 · allowed 1` — the headline counts.
     *
     * @param DriftReportShape $report
     */
    private static function summaryLine(array $report): string
    {
        $s = $report['summary'];

        return sprintf(
            'match %d · extra %d · drift %d · missing %d · allowed %d',
            $s['match'],
            $s['extra'],
            $s['drift'],
            $s['missing'],
            $s['allowed-delta'],
        );
    }
}
