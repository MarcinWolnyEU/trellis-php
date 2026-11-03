<?php

declare(strict_types=1);

namespace Trellis\History;

use Trellis\Support\Num;
use Trellis\Support\Untrusted;

/**
 * Port of src/history/render.ts — terminal and Markdown projections of the
 * audit history dashboard ({@see Dashboard::buildHistory()}).
 *
 * Column widths count UTF-16 code units like JavaScript's `String.length`
 * (the `Δ` header is one unit, two UTF-8 bytes), and numbers print as
 * JavaScript's `String(number)` ({@see Num::jsString()}), so both views are
 * byte-identical to upstream's for the same history.
 */
final class Render
{
    /** `String.prototype.length`: UTF-16 code units. */
    private static function jsLength(string $s): int
    {
        return intdiv(strlen(mb_convert_encoding($s, 'UTF-16LE', 'UTF-8')), 2);
    }

    /** Right-pad `$s` to `$width` for fixed-width columns. */
    private static function pad(string $s, int $width): string
    {
        $length = self::jsLength($s);

        return $length >= $width ? $s : $s . str_repeat(' ', $width - $length);
    }

    /** Left-pad `$s` to `$width` for right-aligned numeric columns. */
    private static function padStart(string $s, int $width): string
    {
        $length = self::jsLength($s);

        return $length >= $width ? $s : str_repeat(' ', $width - $length) . $s;
    }

    /** A signed index move: `new` for a first run, `+2` (worse) / `0` / `-3` (better) otherwise. */
    private static function deltaCell(int|float|null $indexDelta): string
    {
        if ($indexDelta === null) {
            return 'new';
        }

        return $indexDelta > 0 ? '+' . Num::jsString($indexDelta) : Num::jsString($indexDelta);
    }

    /**
     * `partial` for the flagged headline (§3.4), `complete` otherwise.
     *
     * @param array<string, mixed> $point
     */
    private static function stateCell(array $point): string
    {
        return $point['partial'] ? 'partial' : 'complete';
    }

    /**
     * The scope line echoing the `--repo` / `--since` filters.
     *
     * @param array<string, mixed> $report
     */
    private static function scopeLine(array $report): string
    {
        // JavaScript truthiness: only null and "" read as absent ("0" is a value).
        $repo = $report['scope']['repo'] ?? null;
        $since = $report['scope']['since'] ?? null;
        $repo = $repo !== null && $repo !== '' ? $repo : 'all repos';
        $since = $since !== null && $since !== '' ? "since {$since}" : 'all time';

        return "scope: {$repo} · {$since}";
    }

    /**
     * The index path of a repo's series with consecutive duplicates collapsed
     * (`4 → 7 → 7 → 3`).
     *
     * @param list<array<string, mixed>> $runs
     */
    private static function indexPath(array $runs): string
    {
        $cells = [];
        foreach ($runs as $run) {
            $cell = Num::jsString($run['index']) . ($run['partial'] ? ' (partial)' : '');
            if ($cells === [] || $cell !== $cells[count($cells) - 1]) {
                $cells[] = $cell;
            }
        }

        return implode(' → ', $cells);
    }

    /**
     * Render the fixed-width sloppiness snapshot table into `$lines`.
     *
     * @param list<string> $lines
     * @param list<array<string, mixed>> $snapshot
     */
    private static function pushSnapshot(array &$lines, array $snapshot): void
    {
        $lines[] = 'sloppiness snapshot (' . count($snapshot) . ') · index 0–100, lower is better';
        if ($snapshot === []) {
            $lines[] = '  (no audit runs recorded)';

            return;
        }
        $idWidth = max(4, ...array_map(static fn(array $e): int => self::jsLength($e['repo']), $snapshot));
        $lines[] = '  ' . self::pad('repo', $idWidth) . '  ' . self::padStart('index', 6) . '  ' . self::pad('state', 8)
            . '  ' . self::pad('Δ', 4) . '  ' . self::padStart('runs', 4) . '  ' . self::pad('scoring', 16) . '  audited';
        foreach ($snapshot as $e) {
            $lines[] = '  ' . self::pad($e['repo'], $idWidth)
                . '  ' . self::padStart(Num::jsString($e['index']) . '/100', 6)
                . '  ' . self::pad(self::stateCell($e), 8)
                . '  ' . self::pad(self::deltaCell($e['indexDelta']), 4)
                . '  ' . self::padStart((string) $e['runs'], 4)
                . '  ' . self::pad($e['scoringVersion'], 16)
                . '  ' . $e['auditedAt'];
        }
    }

    /**
     * Render one repo's sloppiness series into `$lines`.
     *
     * @param list<string> $lines
     * @param array<string, mixed> $repo
     */
    private static function pushRepo(array &$lines, array $repo): void
    {
        $count = count($repo['runs']);
        $lines[] = "{$repo['repo']} · {$count} run" . ($count === 1 ? '' : 's');
        $auditedWidth = max(7, ...array_map(static fn(array $r): int => self::jsLength($r['auditedAt']), $repo['runs']));
        $lines[] = '  ' . self::pad('audited', $auditedWidth) . '  ' . self::padStart('index', 6) . '  '
            . self::pad('state', 8) . '  scoring';
        foreach ($repo['runs'] as $r) {
            $lines[] = '  ' . self::pad($r['auditedAt'], $auditedWidth)
                . '  ' . self::padStart(Num::jsString($r['index']) . '/100', 6)
                . '  ' . self::pad(self::stateCell($r), 8)
                . '  ' . $r['scoringVersion'];
        }
        $lines[] = '  trend: ' . self::indexPath($repo['runs']);
    }

    /**
     * Render a history report as the default human-readable terminal dashboard.
     *
     * @param array<string, mixed> $report a `HistoryReport`
     */
    public static function renderHistoryTerminal(array $report): string
    {
        $report = Untrusted::visibleDeep($report); // stored names and labels are shown, never acted on
        $lines = ['trellis report · sloppiness history', self::scopeLine($report), ''];
        self::pushSnapshot($lines, $report['audits']['snapshot']);
        foreach ($report['audits']['repos'] as $repo) {
            $lines[] = '';
            self::pushRepo($lines, $repo);
        }
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * A value as one inline code span that holds in a table cell: visible text, `|` escaped, fenced longer than its
     * longest backtick run ({@see Untrusted::codeSpan()}; upstream escapes only `|`).
     */
    private static function code(string $s): string
    {
        return Untrusted::codeSpan($s);
    }

    /**
     * Render the markdown sloppiness snapshot table into `$lines`.
     *
     * @param list<string> $lines
     * @param list<array<string, mixed>> $snapshot
     */
    private static function pushMarkdownSnapshot(array &$lines, array $snapshot): void
    {
        array_push($lines, '## Sloppiness snapshot (' . count($snapshot) . ')', '');
        array_push(
            $lines,
            'Index 0–100, **lower is better**; Δ is the index move vs the previous compatible run (positive = worse).',
            '',
        );
        if ($snapshot === []) {
            array_push($lines, '_no audit runs recorded_', '');

            return;
        }
        array_push(
            $lines,
            '| Repo | Index | State | Δ | Runs | Scoring | Audited |',
            '| --- | --- | --- | --- | --- | --- | --- |',
        );
        foreach ($snapshot as $e) {
            $lines[] = '| ' . self::code($e['repo']) . ' | ' . Num::jsString($e['index']) . '/100 | ' . self::stateCell($e)
                . ' | ' . self::deltaCell($e['indexDelta']) . " | {$e['runs']} | {$e['scoringVersion']} | {$e['auditedAt']} |";
        }
        $lines[] = '';
    }

    /**
     * Render one repo's markdown sloppiness section: the compatible series plus
     * its trend.
     *
     * @param list<string> $lines
     * @param array<string, mixed> $repo
     */
    private static function pushMarkdownRepo(array &$lines, array $repo): void
    {
        $count = count($repo['runs']);
        array_push($lines, '## ' . self::code($repo['repo']) . " · {$count} run" . ($count === 1 ? '' : 's'), '');
        array_push($lines, '| Audited | Index | State | Scoring |', '| --- | --- | --- | --- |');
        foreach ($repo['runs'] as $r) {
            $lines[] = "| {$r['auditedAt']} | " . Num::jsString($r['index']) . '/100 | ' . self::stateCell($r)
                . " | {$r['scoringVersion']} |";
        }
        array_push($lines, '', 'Trend: ' . self::indexPath($repo['runs']), '');
    }

    /**
     * Render a history report as a PR/issue-ready markdown dashboard.
     *
     * @param array<string, mixed> $report a `HistoryReport`
     */
    public static function renderHistoryMarkdown(array $report): string
    {
        $report = Untrusted::visibleDeep($report);
        $lines = ['# Trellis history', '', self::scopeLine($report), ''];
        self::pushMarkdownSnapshot($lines, $report['audits']['snapshot']);
        foreach ($report['audits']['repos'] as $repo) {
            self::pushMarkdownRepo($lines, $repo);
        }

        return implode("\n", $lines);
    }
}
