<?php

declare(strict_types=1);

namespace Trellis\Scripts;

require_once __DIR__ . '/lib/ScriptSupport.php';

/**
 * Port of scripts/report-quality-metrics.ts — the code-quality metrics
 * reporter (L5 toolkit).
 *
 * Emits a consolidated "code-quality metrics" panel to stdout and (when the
 * env var is set) to `$GITHUB_STEP_SUMMARY`. Aggregates the outputs of the
 * toolkit's ratchets — coverage, file-size and debt-marker — into a single
 * markdown table. Enforces nothing on its own: every underlying ratchet
 * already fails the build when breached. This panel just surfaces the current
 * state in one place.
 *
 * All inputs are optional. Missing artifacts render a "—" placeholder row
 * rather than failing, so the reporter is safe to run before any coverage
 * step has executed.
 *
 * Inputs (resolved relative to --repo-root, default: parent of this script
 * directory):
 *
 *   coverage/summary.json             — preferred coverage source
 *   coverage/clover.xml               — fallback coverage source (peer of lcov.info)
 *   scripts/coverage-budgets.json     — coverage floors
 *   scripts/file-size-budgets.json    — file-size budget JSON
 *   scripts/debt-markers-budget.json  — debt-marker budget JSON
 *
 * Upstream's Biome complexity-override rows have no peer (PHP-CS-Fixer has no
 * complexity rules; trellis-php's own audit measures complexity).
 *
 * CLI:
 *   php scripts/report-quality-metrics.php
 *   php scripts/report-quality-metrics.php --repo-root /path/to/repo
 *   php scripts/report-quality-metrics.php --clover coverage/clover.xml
 *
 * @phpstan-type Counter array{hit: int, found: int, pct: float}
 * @phpstan-type CoverageTotals array{functions: Counter, lines: Counter}
 * @phpstan-type ReportInputs array{summaryJson: ?string, clover: ?string, coverageBudgets: ?string, fileSizeBudgets: ?string, debtBudget: ?string}
 */
final class ReportQualityMetrics
{
    public const DEFAULT_REPO_ROOT = __DIR__ . '/..';

    /**
     * Coverage counters from a Clover report's project `<metrics>` element
     * (functions = methods, lines = statements). Null when absent.
     *
     * @return CoverageTotals|null
     */
    public static function parseClover(string $xml): ?array
    {
        $project = strpos($xml, '<project');
        if ($project === false || preg_match_all('/<metrics\b[^>]*>/', substr($xml, $project), $all) === 0) {
            return null;
        }
        $tag = $all[0][count($all[0]) - 1];
        $counter = static function (string $covered, string $found) use ($tag): array {
            $hit = preg_match('/\b' . $covered . '="(\d+)"/', $tag, $h) === 1 ? (int) $h[1] : 0;
            $total = preg_match('/\b' . $found . '="(\d+)"/', $tag, $f) === 1 ? (int) $f[1] : 0;

            return ['hit' => $hit, 'found' => $total, 'pct' => $total === 0 ? 100.0 : $hit / $total * 100];
        };

        return ['functions' => $counter('coveredmethods', 'methods'), 'lines' => $counter('coveredstatements', 'statements')];
    }

    /** @return array{threshold: int, grandfathered: int, largest: int} */
    public static function summariseFileSizes(string $budgetsJson): array
    {
        $parsed = ScriptSupport::decodeObject($budgetsJson, 'file-size budgets');
        $budgets = is_array($parsed['budgets'] ?? null) ? array_values($parsed['budgets']) : [];
        $values = array_values(array_filter($budgets, is_int(...)));

        return [
            'threshold' => is_int($parsed['threshold'] ?? null) ? $parsed['threshold'] : 0,
            'grandfathered' => count($values),
            'largest' => $values === [] ? 0 : max($values),
        ];
    }

    /** @return array{grandfathered: int} */
    public static function summariseDebt(string $budgetJson): array
    {
        $parsed = ScriptSupport::decodeObject($budgetJson, 'debt-marker budget');

        return ['grandfathered' => is_array($parsed['allowlist'] ?? null) ? count($parsed['allowlist']) : 0];
    }

    private static function fmtPct(float $actual, float $floor): string
    {
        $delta = $actual - $floor;

        return sprintf(
            '%s%% (floor %s%%, %s%spt)',
            ScriptSupport::fixed($actual, 2),
            ScriptSupport::fixed($floor, 2),
            $delta >= 0 ? '+' : '',
            ScriptSupport::fixed($delta, 2),
        );
    }

    /** @return array{functions: float, lines: float}|null */
    private static function resolveCoverage(?string $summaryJson, ?string $clover): ?array
    {
        $summary = $summaryJson === null ? null : json_decode($summaryJson, true);
        $fromClover = $clover === null ? null : self::parseClover($clover);
        $pick = static function (string $key) use ($summary, $fromClover): ?float {
            $value = is_array($summary) ? ($summary[$key] ?? null) : null;
            if (is_int($value) || is_float($value)) {
                return (float) $value;
            }

            return $fromClover[$key]['pct'] ?? null;
        };
        $functions = $pick('functions');
        $lines = $pick('lines');

        return $functions === null || $lines === null ? null : ['functions' => $functions, 'lines' => $lines];
    }

    /**
     * @param ReportInputs $inputs
     * @return list<string>
     */
    private static function renderCoverageRows(array $inputs): array
    {
        $totals = self::resolveCoverage($inputs['summaryJson'], $inputs['clover']);
        $floors = $inputs['coverageBudgets'] === null ? null : json_decode($inputs['coverageBudgets'], true);
        if ($totals === null || !is_array($floors)) {
            return ['| Coverage | — (summary.json/clover.xml or budgets missing) |'];
        }
        $floor = static fn(string $key): float => is_numeric($floors[$key] ?? null) ? (float) $floors[$key] : 0.0;

        return [
            '| Coverage — functions | ' . self::fmtPct($totals['functions'], $floor('functions')) . ' |',
            '| Coverage — lines | ' . self::fmtPct($totals['lines'], $floor('lines')) . ' |',
        ];
    }

    /**
     * @param ReportInputs $inputs
     * @return list<string>
     */
    private static function renderRatchetRows(array $inputs): array
    {
        $rows = [];
        if ($inputs['fileSizeBudgets'] !== null) {
            $fs = self::summariseFileSizes($inputs['fileSizeBudgets']);
            $rows[] = "| File-size budget — grandfathered files | {$fs['grandfathered']} (largest {$fs['largest']} lines vs {$fs['threshold']} threshold) |";
        }
        if ($inputs['debtBudget'] !== null) {
            $rows[] = '| Untracked debt markers — grandfathered | ' . self::summariseDebt($inputs['debtBudget'])['grandfathered'] . ' |';
        }

        return $rows;
    }

    /** @param ReportInputs $inputs */
    public static function formatReport(array $inputs): string
    {
        return implode("\n", [
            '## Code-quality metrics',
            '',
            '| Metric | Value |',
            '| --- | --- |',
            ...self::renderCoverageRows($inputs),
            ...self::renderRatchetRows($inputs),
            '',
            '<sub>All numbers above are enforced by individual ratchet scripts; this panel is a passive summary.</sub>',
            '',
        ]);
    }

    /** @param list<string> $argv */
    public static function main(array $argv): int
    {
        $args = ScriptSupport::parseArgs($argv, ['--repo-root' => 'value', '--clover' => 'value']);
        $repoRoot = ScriptSupport::value($args, '--repo-root') ?? self::DEFAULT_REPO_ROOT;
        $cloverPath = ScriptSupport::value($args, '--clover') ?? ScriptSupport::resolve($repoRoot, 'coverage/clover.xml');

        $formatted = self::formatReport([
            'summaryJson' => ScriptSupport::readIfExists(ScriptSupport::resolve($repoRoot, 'coverage/summary.json')),
            'clover' => ScriptSupport::readIfExists($cloverPath),
            'coverageBudgets' => ScriptSupport::readIfExists(ScriptSupport::resolve($repoRoot, 'scripts/coverage-budgets.json')),
            'fileSizeBudgets' => ScriptSupport::readIfExists(ScriptSupport::resolve($repoRoot, 'scripts/file-size-budgets.json')),
            'debtBudget' => ScriptSupport::readIfExists(ScriptSupport::resolve($repoRoot, 'scripts/debt-markers-budget.json')),
        ]);
        echo $formatted, "\n";
        ScriptSupport::appendStepSummary($formatted);

        return 0;
    }
}

if (ScriptSupport::isMain(__FILE__)) {
    exit(ReportQualityMetrics::main(ScriptSupport::argv()));
}
