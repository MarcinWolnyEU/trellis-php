<?php

declare(strict_types=1);

namespace Trellis\Fleet;

use Trellis\Contract\Report as ReportContract;
use Trellis\Support\Json;
use Trellis\Support\Num;
use Trellis\Support\Untrusted;

/**
 * Port of src/fleet/report.ts — fleet report renderers (SPEC §11,
 * trellis-8366): the terminal and markdown projections of a `FleetReport`.
 * Pure functions over the report: a fixed-width table for the terminal and a
 * PR/issue-ready markdown table.
 *
 * Both views compute nothing — every index, state, finding count, policy
 * outcome, drift count, and delta comes straight off the report. The index
 * always renders with its direction (`lower is better`, §3.4), and the Δ
 * column is the index move against the target's previous compatible stored
 * run (positive = worse). No ANSI, so they compose with pipes and CI logs.
 *
 * **Provider evidence stays per target and unscored (§16, trellis-f3e5).**
 * The evidence column projects each target's carried external analyses as
 * `id:state` pairs, straight off the entry's own report and in the report's
 * deterministic order — never re-ranked, summed or aggregated. A target that
 * requested no provider shows `—` (an explicit absence, never a zero and
 * never "complete").
 *
 * PHP addition: {@see self::renderFleetJson()}. Upstream's JSON projection is
 * `JSON.stringify(report)`; PHP cannot tell an empty map from an empty list,
 * so each entry's §6.4 report is encoded through the report contract's
 * `dump()` (empty maps print `{}`), keeping the fleet JSON byte-compatible
 * with the single-audit artifact. Column widths count UTF-16 code units like
 * JS `String.prototype.length` (the `Δ`, `·` and `—` glyphs are one unit).
 *
 * @phpstan-type FleetEntry array<string, mixed>
 * @phpstan-type FleetReport array{auditedAt: string, entries: list<FleetEntry>, summary: array{ok: int, error: int, policyFailed: int}}
 */
final class Report
{
    /**
     * Render a fleet report as the default human-readable terminal table.
     *
     * @param FleetReport $report
     */
    public static function renderFleetTerminal(array $report): string
    {
        $report = Untrusted::visibleDeep($report); // notes quote error messages and policy reasons from the targets
        $entries = $report['entries'];
        $idWidth = self::width(6, array_map(static fn(array $e): string => $e['id'], $entries));
        $driftWidth = self::width(5, array_map(self::driftCell(...), $entries));
        $evidenceWidth = self::width(8, array_map(self::evidenceCell(...), $entries));
        $lines = [
            'trellis fleet · ' . self::headline($report),
            "audited {$report['auditedAt']} · index 0–100, lower is better",
            '',
            '  ' . self::pad('target', $idWidth) . '  ' . self::padStart('index', 6) . '  ' . self::pad('state', 8)
                . '  ' . self::pad('evidence', $evidenceWidth) . '  ' . self::padStart('findings', 8)
                . '  ' . self::pad('policy', 6) . '  ' . self::pad('drift', $driftWidth) . '  '
                . self::pad('Δ', 4) . '  note',
        ];
        foreach ($entries as $e) {
            $lines[] = rtrim(
                '  ' . self::pad($e['id'], $idWidth) . '  ' . self::padStart(self::indexCell($e), 6) . '  '
                    . self::pad(self::stateCell($e), 8) . '  ' . self::pad(self::evidenceCell($e), $evidenceWidth)
                    . '  ' . self::padStart(self::findingsCell($e), 8) . '  ' . self::pad(self::policyCell($e), 6)
                    . '  ' . self::pad(self::driftCell($e), $driftWidth) . '  ' . self::pad(self::deltaCell($e), 4)
                    . '  ' . self::noteCell($e),
                " \t",
            );
        }
        $lines[] = '';
        $lines[] = self::headline($report);

        return implode("\n", $lines);
    }

    /**
     * Render a fleet report as a PR/issue-ready markdown table.
     *
     * @param FleetReport $report
     */
    public static function renderFleetMarkdown(array $report): string
    {
        $report = Untrusted::visibleDeep($report);
        $lines = [
            '# Fleet audit',
            '',
            self::headline($report) . " · audited {$report['auditedAt']}",
            'Sloppiness index 0–100, **lower is better**; Δ is the index move vs the previous stored run (positive = worse). Provider evidence is per target, advisory and never scored.',
            '',
            '| Target | Index | State | Evidence | Findings | Policy | Drift | Δ | Note |',
            '| --- | --- | --- | --- | --- | --- | --- | --- | --- |',
        ];
        foreach ($report['entries'] as $e) {
            $note = Untrusted::markdown(self::noteCell($e));
            $lines[] = '| ' . Untrusted::codeSpan($e['id']) . ' | ' . self::indexCell($e) . ' | ' . self::stateCell($e) . ' | '
                . self::evidenceCell($e) . ' | ' . self::findingsCell($e) . ' | ' . self::policyCell($e) . ' | '
                . self::driftCell($e) . ' | ' . self::deltaCell($e) . " | {$note} |";
        }
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * The fleet report as 2-space-indented JSON (`JSON.stringify(report, null,
     * 2)`), each entry's report encoded through the §6.4 contract.
     *
     * @param FleetReport $report
     */
    public static function renderFleetJson(array $report): string
    {
        $schema = ReportContract::auditReport();
        $report['entries'] = array_map(static function (array $entry) use ($schema): array {
            if ($entry['ok']) {
                $entry['report'] = $schema->dump($entry['report']);
            }

            return $entry;
        }, $report['entries']);

        return Json::pretty($report);
    }

    /**
     * The sloppiness index `12/100`, or `—` for an errored target.
     *
     * @param FleetEntry $e
     */
    private static function indexCell(array $e): string
    {
        return $e['ok'] ? Num::jsString($e['report']['score']['index']) . '/100' : '—';
    }

    /**
     * The completeness state: `complete`, or `partial` for the flagged headline (§3.4).
     *
     * @param FleetEntry $e
     */
    private static function stateCell(array $e): string
    {
        if (!$e['ok']) {
            return '—';
        }

        return $e['report']['score']['partial'] ? 'partial' : 'complete';
    }

    /**
     * The target's total finding count, or `—` for an errored target.
     *
     * @param FleetEntry $e
     */
    private static function findingsCell(array $e): string
    {
        return $e['ok'] ? (string) count($e['report']['findings']) : '—';
    }

    /**
     * `ok` / `FAIL` for the target's declarative policy, `—` for an errored target.
     *
     * @param FleetEntry $e
     */
    private static function policyCell(array $e): string
    {
        if (!$e['ok']) {
            return '—';
        }

        return $e['policy']['failed'] ? 'FAIL' : 'ok';
    }

    /**
     * The target's carried external analyses as `id:state` pairs in report order; `—` when none.
     *
     * @param FleetEntry $e
     */
    private static function evidenceCell(array $e): string
    {
        if (!$e['ok']) {
            return '—';
        }
        $external = array_values(array_filter(
            ReportContract::carriedAnalyses($e['report']),
            static fn(array $a): bool => $a['provider']['kind'] === 'external',
        ));
        if ($external === []) {
            return '—';
        }

        return implode(' · ', array_map(static fn(array $a): string => "{$a['provider']['id']}:{$a['state']}", $external));
    }

    /**
     * Failing-state drift counts (`drift N · miss N`), `error` when drift itself failed, `—` on target error.
     *
     * @param FleetEntry $e
     */
    private static function driftCell(array $e): string
    {
        if (!$e['ok']) {
            return '—';
        }
        if ($e['drift'] === null) {
            return $e['driftError'] === null ? '—' : 'error';
        }

        return "drift {$e['drift']['drift']} · miss {$e['drift']['missing']}";
    }

    /**
     * Index move vs the previous run: `+2` (worse) / `0` / `-3` (better), `new` on a first run, `—` on error.
     *
     * @param FleetEntry $e
     */
    private static function deltaCell(array $e): string
    {
        if (!$e['ok']) {
            return '—';
        }
        if ($e['indexDelta'] === null) {
            return 'new';
        }

        return ($e['indexDelta'] > 0 ? '+' : '') . Num::jsString($e['indexDelta']);
    }

    /**
     * The error message for a failed target; the drift error as a note; empty otherwise.
     *
     * @param FleetEntry $e
     */
    private static function noteCell(array $e): string
    {
        if (!$e['ok']) {
            return "error: {$e['error']}";
        }

        return $e['driftError'] === null ? '' : "drift error: {$e['driftError']}";
    }

    /**
     * `3 targets · 2 ok · 1 error · 1 policy failed` — the headline counts.
     *
     * @param FleetReport $report
     */
    private static function headline(array $report): string
    {
        ['ok' => $ok, 'error' => $error, 'policyFailed' => $policyFailed] = $report['summary'];

        return count($report['entries']) . " targets · {$ok} ok · {$error} error · {$policyFailed} policy failed";
    }

    /** JS `String.prototype.length`: UTF-16 code units. */
    private static function length(string $s): int
    {
        return preg_match('/[\x80-\xff]/', $s) === 1
            ? intdiv(strlen(mb_convert_encoding($s, 'UTF-16LE', 'UTF-8')), 2)
            : strlen($s);
    }

    /** Right-pad `$s` to `$width` for fixed-width columns. */
    private static function pad(string $s, int $width): string
    {
        $length = self::length($s);

        return $length >= $width ? $s : $s . str_repeat(' ', $width - $length);
    }

    /** Left-pad `$s` to `$width` for right-aligned numeric columns. */
    private static function padStart(string $s, int $width): string
    {
        $length = self::length($s);

        return $length >= $width ? $s : str_repeat(' ', $width - $length) . $s;
    }

    /**
     * `Math.max(minimum, ...values.map((v) => v.length))`.
     *
     * @param list<string> $values
     */
    private static function width(int $minimum, array $values): int
    {
        return array_reduce($values, static fn(int $w, string $v): int => max($w, self::length($v)), $minimum);
    }
}
