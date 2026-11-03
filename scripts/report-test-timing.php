<?php

declare(strict_types=1);

namespace Trellis\Scripts;

require_once __DIR__ . '/lib/ScriptSupport.php';

/**
 * Port of scripts/report-test-timing.ts — the test-timing reporter (L5
 * toolkit).
 *
 * Parses the JUnit XML emitted by `pest --log-junit` and prints a
 * human-readable timing summary: total duration, slowest test files, and the
 * top-N slowest individual test cases. When `GITHUB_STEP_SUMMARY` is set the
 * markdown is also appended there so it surfaces on the GitHub Actions run
 * page.
 *
 * Lightweight (no XML parser) and CI-friendly: exits 0 even when failures are
 * present — failure reporting is the test runner's job. When the JUnit
 * artifact is missing the script also exits 0 with a notice on stderr; the
 * test job itself will have failed first.
 *
 * PHPUnit/Pest specifics: the root `<testsuites>` element carries no totals
 * (the fallback sums apply), and Pest's per-case `file` attribute is
 * `path::test name` — the `::…` suffix is dropped and separators normalized
 * to `/` so cases group by file.
 *
 * CLI:
 *   php scripts/report-test-timing.php [path/to/junit.xml] [--top N]
 *
 * Defaults: path = test-results/junit.xml, N = 20.
 *
 * @phpstan-type TestCase array{name: string, classname: string, file: string, timeSeconds: float}
 * @phpstan-type SuiteTotal array{file: string, timeSeconds: float, tests: int}
 * @phpstan-type TimingReport array{totalSeconds: float, totalTests: int, suites: list<SuiteTotal>, cases: list<TestCase>}
 */
final class ReportTestTiming
{
    private static function attr(string $tag, string $name): ?string
    {
        if (preg_match('/\b' . preg_quote($name, '/') . '="([^"]*)"/', $tag, $m) !== 1) {
            return null;
        }

        return html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private static function caseFile(string $file): string
    {
        $path = explode('::', $file, 2)[0];

        return str_replace('\\', '/', $path);
    }

    /** @return TimingReport */
    public static function parseJUnit(string $xml): array
    {
        $cases = self::parseCases($xml);
        $suites = self::suitesByFile($cases);
        [$totalSeconds, $totalTests] = self::rootTotals($xml);
        if ($totalSeconds === 0.0) {
            $totalSeconds = array_sum(array_column($suites, 'timeSeconds'));
        }
        if ($totalTests === 0) {
            $totalTests = count($cases);
        }

        return ['totalSeconds' => $totalSeconds, 'totalTests' => $totalTests, 'suites' => $suites, 'cases' => $cases];
    }

    /**
     * Every `<testcase>` with a numeric (or absent) `time`, in document order.
     *
     * @return list<TestCase>
     */
    private static function parseCases(string $xml): array
    {
        $cases = [];
        preg_match_all('/<testcase\b[^>]*\/?>/', $xml, $matches);
        foreach ($matches[0] as $tag) {
            $time = self::attr($tag, 'time') ?? '0';
            if (!is_numeric($time)) {
                continue;
            }
            $cases[] = [
                'name' => self::attr($tag, 'name') ?? '',
                'classname' => self::attr($tag, 'classname') ?? '',
                'file' => self::caseFile(self::attr($tag, 'file') ?? ''),
                'timeSeconds' => (float) $time,
            ];
        }

        return $cases;
    }

    /**
     * Per-file totals of the cases, in first-seen file order.
     *
     * @param list<TestCase> $cases
     * @return list<SuiteTotal>
     */
    private static function suitesByFile(array $cases): array
    {
        $byFile = [];
        foreach ($cases as $case) {
            $entry = $byFile[$case['file']] ?? ['file' => $case['file'], 'timeSeconds' => 0.0, 'tests' => 0];
            $entry['tests'] += 1;
            $entry['timeSeconds'] += $case['timeSeconds'];
            $byFile[$case['file']] = $entry;
        }

        return array_values($byFile);
    }

    /**
     * The root `<testsuites>` totals (seconds, tests); zero when the root
     * element or its attribute is absent.
     *
     * @return array{float, int}
     */
    private static function rootTotals(string $xml): array
    {
        if (preg_match('/<testsuites\b[^>]*>/', $xml, $root) !== 1) {
            return [0.0, 0];
        }

        return [(float) (self::attr($root[0], 'time') ?? '0'), (int) (self::attr($root[0], 'tests') ?? '0')];
    }

    private static function fmtSeconds(float $seconds): string
    {
        return $seconds >= 1
            ? ScriptSupport::fixed($seconds, 2) . 's'
            : ScriptSupport::fixed($seconds * 1000, 1) . 'ms';
    }

    /**
     * The `$topN` slowest entries, slowest first (stable for ties).
     *
     * @template T of array{timeSeconds: float}
     * @param list<T> $rows
     * @return list<T>
     */
    private static function slowest(array $rows, int $topN): array
    {
        usort($rows, static fn(array $a, array $b): int => $b['timeSeconds'] <=> $a['timeSeconds']);

        return array_slice($rows, 0, $topN);
    }

    /** @param TimingReport $report */
    public static function formatReport(array $report, int $topN): string
    {
        $slowestCases = self::slowest($report['cases'], $topN);
        $slowestSuites = self::slowest($report['suites'], $topN);

        $lines = ['## Test timing', ''];
        $lines[] = sprintf(
            '**Total:** %s across %d tests in %d files.',
            self::fmtSeconds($report['totalSeconds']),
            $report['totalTests'],
            count($report['suites']),
        );
        array_push($lines, '', sprintf('### Slowest %d test files', count($slowestSuites)), '', '| Time | Tests | File |', '| ---: | ---: | --- |');
        foreach ($slowestSuites as $suite) {
            $lines[] = sprintf('| %s | %d | `%s` |', self::fmtSeconds($suite['timeSeconds']), $suite['tests'], $suite['file']);
        }
        array_push($lines, '', sprintf('### Slowest %d individual tests', count($slowestCases)), '', '| Time | Test | File |', '| ---: | --- | --- |');
        foreach ($slowestCases as $case) {
            $name = str_replace('|', '\\|', "{$case['classname']} › {$case['name']}");
            $lines[] = sprintf('| %s | %s | `%s` |', self::fmtSeconds($case['timeSeconds']), $name, $case['file']);
        }
        $lines[] = '';

        return implode("\n", $lines);
    }

    /** @param list<string> $argv */
    public static function main(array $argv): int
    {
        $args = ScriptSupport::parseArgs($argv, ['--top' => 'value']);
        $path = ScriptSupport::values($args, '')[0] ?? 'test-results/junit.xml';
        $top = (int) (ScriptSupport::value($args, '--top') ?? '20');
        $topN = $top > 0 ? $top : 20;

        $xml = ScriptSupport::readIfExists($path);
        if ($xml === null) {
            fwrite(STDERR, "report-test-timing: {$path} not found — did 'pest --log-junit {$path}' run?\n");

            return 0;
        }
        $formatted = self::formatReport(self::parseJUnit($xml), $topN);
        echo $formatted, "\n";
        ScriptSupport::appendStepSummary($formatted);

        return 0;
    }
}

if (ScriptSupport::isMain(__FILE__)) {
    exit(ReportTestTiming::main(ScriptSupport::argv()));
}
