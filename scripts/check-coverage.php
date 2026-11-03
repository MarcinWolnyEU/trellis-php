<?php

declare(strict_types=1);

namespace Trellis\Scripts;

use DOMDocument;
use DOMElement;
use RuntimeException;

require_once __DIR__ . '/lib/ScriptSupport.php';

/**
 * Port of scripts/check-coverage.ts — the coverage guard (L5 toolkit ratchet).
 *
 * Wraps `pest --coverage-clover` so CI gets:
 *   1. A normal test run (failures still fail the step).
 *   2. A one-line coverage summary in the log.
 *   3. A `coverage/clover.xml` artifact for downstream tooling (the peer of
 *      Bun's `coverage/lcov.info`), plus `coverage/summary.json` totals for
 *      `report-quality-metrics.php`.
 *   4. A JUnit XML report (when `--junit` is passed).
 *   5. Ratchet enforcement of the floors in `scripts/coverage-budgets.json`.
 *
 * The aggregate floors (`functions`, `lines`) are checked against the Clover
 * project totals (the peer of Bun's `All files` row): functions = covered
 * methods / methods, lines = covered statements / statements. Optionally, a
 * `packages` map declares per-package floors keyed by repo-relative path
 * prefix; file rows whose path starts with a prefix are aggregated (mean of
 * the per-file percentages, as upstream) and compared against its floors.
 *
 * The ratchet only goes UP. To raise a floor: add tests, observe the new
 * aggregate, then bump the budget JSON. Lowering a floor implies deleting
 * tests — that should be a conscious decision with a tracker reference. This
 * script never auto-edits its own budget; loosening requires an explicit
 * commit by a human.
 *
 * Coverage needs a driver: pcov (preferred) or Xdebug (`XDEBUG_MODE=coverage`
 * is set for the child run when unset).
 *
 * CLI:
 *   php scripts/check-coverage.php                     # run tests + enforce
 *   php scripts/check-coverage.php --junit             # also emit junit.xml
 *   php scripts/check-coverage.php --parse FILE        # offline: parse a Clover XML file
 *   php scripts/check-coverage.php --budget P.json     # override budget path
 *
 * @phpstan-type PackageBudget array{functions: float, lines: float}
 * @phpstan-type CoverageBudgets array{functions: float, lines: float, packages: array<string, PackageBudget>}
 * @phpstan-type CoverageTotals array{functions: float, lines: float}
 * @phpstan-type PackageRow array{file: string, functions: float, lines: float}
 * @phpstan-type CoverageFailure array{scope: string, metric: 'functions'|'lines', actual: float, floor: float}
 */
final class CheckCoverage
{
    public const REPO_ROOT = __DIR__ . '/..';
    public const DEFAULT_BUDGETS_PATH = __DIR__ . '/coverage-budgets.json';
    public const CLOVER_PATH = 'coverage/clover.xml';
    public const JUNIT_PATH = 'test-results/junit.xml';

    private static function parsePercentage(mixed $value, string $field, string $source): float
    {
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || $value < 0 || $value > 100) {
            throw new RuntimeException("{$source}: '{$field}' must be a percentage in [0, 100]");
        }

        return (float) $value;
    }

    /** @return CoverageBudgets */
    public static function loadBudgets(string $raw, string $source = '<budget>'): array
    {
        $parsed = ScriptSupport::decodeObject($raw, $source);
        $functions = self::parsePercentage($parsed['functions'] ?? null, 'functions', $source);
        $lines = self::parsePercentage($parsed['lines'] ?? null, 'lines', $source);
        $packages = array_key_exists('packages', $parsed) ? self::parsePackageBudgets($parsed['packages'], $source) : [];

        return ['functions' => $functions, 'lines' => $lines, 'packages' => $packages];
    }

    /**
     * The optional `packages` map: per-prefix `functions` / `lines` floors.
     *
     * @return array<string, PackageBudget>
     */
    private static function parsePackageBudgets(mixed $packagesRaw, string $source): array
    {
        if (!ScriptSupport::isJsonObject($packagesRaw)) {
            throw new RuntimeException("{$source}: 'packages' must be an object");
        }
        $packages = [];
        foreach ($packagesRaw as $prefix => $value) {
            if (!ScriptSupport::isJsonObject($value)) {
                throw new RuntimeException("{$source}: packages['{$prefix}'] must be an object");
            }
            $packages[(string) $prefix] = [
                'functions' => self::parsePercentage($value['functions'] ?? null, "packages['{$prefix}'].functions", $source),
                'lines' => self::parsePercentage($value['lines'] ?? null, "packages['{$prefix}'].lines", $source),
            ];
        }

        return $packages;
    }

    private static function load(string $xml): ?DOMDocument
    {
        if (trim($xml) === '') {
            return null;
        }
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $ok ? $doc : null;
    }

    /** The direct `<metrics>` child of a Clover element, if any. */
    private static function metricsOf(DOMElement $element): ?DOMElement
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && $child->tagName === 'metrics') {
                return $child;
            }
        }

        return null;
    }

    private static function pct(DOMElement $metrics, string $covered, string $total): float
    {
        $found = (int) $metrics->getAttribute($total);

        return $found === 0 ? 100.0 : (int) $metrics->getAttribute($covered) / $found * 100;
    }

    /** @return CoverageTotals */
    private static function totalsOf(DOMElement $metrics): array
    {
        return [
            'functions' => self::pct($metrics, 'coveredmethods', 'methods'),
            'lines' => self::pct($metrics, 'coveredstatements', 'statements'),
        ];
    }

    /**
     * Parse the Clover project totals (the peer of Bun's `All files` row).
     * Returns null when the document has no project metrics.
     *
     * @return CoverageTotals|null
     */
    public static function parseCloverTotals(string $xml): ?array
    {
        $project = self::load($xml)?->getElementsByTagName('project')->item(0);
        $metrics = $project instanceof DOMElement ? self::metricsOf($project) : null;

        return $metrics === null ? null : self::totalsOf($metrics);
    }

    /**
     * Parse the per-file rows of a Clover report, with paths made relative to
     * `$repoRoot` (forward slashes).
     *
     * @return list<PackageRow>
     */
    public static function parseCloverFiles(string $xml, string $repoRoot = self::REPO_ROOT): array
    {
        $doc = self::load($xml);
        if ($doc === null) {
            return [];
        }
        $root = realpath($repoRoot) ?: $repoRoot;
        $rows = [];
        foreach ($doc->getElementsByTagName('file') as $file) {
            $metrics = self::metricsOf($file);
            $name = $file->getAttribute('name');
            if ($metrics === null || $name === '') {
                continue;
            }
            $rows[] = ['file' => ScriptSupport::relative($root, $name)] + self::totalsOf($metrics);
        }

        return $rows;
    }

    /**
     * @param list<PackageRow> $rows
     * @return CoverageTotals|null
     */
    private static function aggregateByPrefix(array $rows, string $prefix): ?array
    {
        $matching = array_values(array_filter($rows, static fn(array $r): bool => str_starts_with($r['file'], $prefix)));
        if ($matching === []) {
            return null;
        }

        return [
            'functions' => array_sum(array_column($matching, 'functions')) / count($matching),
            'lines' => array_sum(array_column($matching, 'lines')) / count($matching),
        ];
    }

    /**
     * @param CoverageTotals $totals
     * @param list<PackageRow> $rows
     * @param CoverageBudgets $budgets
     * @return list<CoverageFailure>
     */
    public static function checkBudgets(array $totals, array $rows, array $budgets): array
    {
        $failures = [];
        foreach (['functions', 'lines'] as $metric) {
            if ($totals[$metric] < $budgets[$metric]) {
                $failures[] = ['scope' => 'All files', 'metric' => $metric, 'actual' => $totals[$metric], 'floor' => $budgets[$metric]];
            }
        }
        foreach ($budgets['packages'] as $prefix => $floors) {
            $agg = self::aggregateByPrefix($rows, $prefix);
            if ($agg === null) {
                $failures[] = ['scope' => $prefix, 'metric' => 'functions', 'actual' => 0.0, 'floor' => $floors['functions']];
                continue;
            }
            foreach (['functions', 'lines'] as $metric) {
                if ($agg[$metric] < $floors[$metric]) {
                    $failures[] = ['scope' => $prefix, 'metric' => $metric, 'actual' => $agg[$metric], 'floor' => $floors[$metric]];
                }
            }
        }

        return $failures;
    }

    /**
     * @param CoverageTotals $totals
     * @param CoverageBudgets $budgets
     */
    private static function formatLine(array $totals, array $budgets): string
    {
        return sprintf(
            'Coverage — functions %s%% (floor %s%%), lines %s%% (floor %s%%)',
            ScriptSupport::fixed($totals['functions'], 2),
            ScriptSupport::fixed($budgets['functions'], 2),
            ScriptSupport::fixed($totals['lines'], 2),
            ScriptSupport::fixed($budgets['lines'], 2),
        );
    }

    /**
     * @param CoverageTotals|null $totals
     * @param list<PackageRow> $rows
     * @param CoverageBudgets $budgets
     */
    public static function reportResult(?array $totals, array $rows, array $budgets, int $testExitCode): int
    {
        if ($totals === null) {
            fwrite(STDERR, "check-coverage: could not find the Clover project totals — did the test run finish with a coverage driver (pcov/Xdebug)?\n");

            return $testExitCode === 0 ? 1 : $testExitCode;
        }
        $failures = self::checkBudgets($totals, $rows, $budgets);
        fwrite(STDERR, self::formatLine($totals, $budgets) . "\n");
        foreach ($failures as $f) {
            fwrite(STDERR, sprintf(
                "check-coverage: [%s] %s coverage %s%% is below floor %s%%. Add tests to lift it, or — if you're intentionally removing coverage — document the drop and lower the floor in the budget JSON (explicit human commit required).\n",
                $f['scope'],
                $f['metric'],
                ScriptSupport::fixed($f['actual'], 2),
                ScriptSupport::fixed($f['floor'], 2),
            ));
        }
        if ($failures !== []) {
            return $testExitCode === 0 ? 1 : $testExitCode;
        }

        return $testExitCode;
    }

    /** Run the Pest suite with the Clover (and optionally JUnit) reporter; returns its exit code. */
    private static function runPest(string $repoRoot, bool $emitJUnit): int
    {
        $clover = $repoRoot . '/' . self::CLOVER_PATH;
        @mkdir(dirname($clover), 0777, true);
        @unlink($clover);
        $args = [PHP_BINARY, $repoRoot . '/vendor/bin/pest', '--coverage-clover', $clover];
        if ($emitJUnit) {
            $junit = $repoRoot . '/' . self::JUNIT_PATH;
            @mkdir(dirname($junit), 0777, true);
            array_push($args, '--log-junit', $junit);
        }
        $env = getenv();
        $env['XDEBUG_MODE'] ??= 'coverage';
        $process = proc_open($args, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, $repoRoot, $env);

        return is_resource($process) ? proc_close($process) : 1;
    }

    /**
     * Persist totals for report-quality-metrics.php (upstream defined this as
     * an opt-in; trellis-php opts in).
     *
     * @param CoverageTotals $totals
     */
    public static function writeSummary(string $coverageDir, array $totals): void
    {
        if (!is_dir($coverageDir) && !@mkdir($coverageDir, 0777, true)) {
            fwrite(STDERR, "check-coverage: failed to write coverage/summary.json\n");

            return;
        }
        $json = json_encode(['functions' => $totals['functions'], 'lines' => $totals['lines']], JSON_PRETTY_PRINT);
        file_put_contents($coverageDir . '/summary.json', $json . "\n");
    }

    /** @param list<string> $argv */
    public static function main(array $argv): int
    {
        $args = ScriptSupport::parseArgs($argv, ['--budget' => 'value', '--repo-root' => 'value', '--parse' => 'value', '--junit' => 'bool']);
        $budgetsPath = ScriptSupport::value($args, '--budget') ?? self::DEFAULT_BUDGETS_PATH;
        $repoRoot = realpath(ScriptSupport::value($args, '--repo-root') ?? self::REPO_ROOT) ?: self::REPO_ROOT;
        $budgets = self::loadBudgets(ScriptSupport::readIfExists($budgetsPath) ?? '', $budgetsPath);

        $parseFile = ScriptSupport::value($args, '--parse');
        if ($parseFile !== null) {
            $captured = ScriptSupport::readIfExists($parseFile);
            if ($captured === null) {
                fwrite(STDERR, "check-coverage: --parse expected an existing file, got {$parseFile}\n");

                return 2;
            }

            return self::reportResult(self::parseCloverTotals($captured), self::parseCloverFiles($captured, $repoRoot), $budgets, 0);
        }

        $exitCode = self::runPest($repoRoot, ($args['--junit'] ?? false) === true);
        $clover = ScriptSupport::readIfExists($repoRoot . '/' . self::CLOVER_PATH) ?? '';
        $totals = self::parseCloverTotals($clover);
        if ($totals !== null) {
            self::writeSummary($repoRoot . '/coverage', $totals);
        }

        return self::reportResult($totals, self::parseCloverFiles($clover, $repoRoot), $budgets, $exitCode);
    }
}

if (ScriptSupport::isMain(__FILE__)) {
    exit(CheckCoverage::main(ScriptSupport::argv()));
}
