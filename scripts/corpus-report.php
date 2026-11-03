<?php

declare(strict_types=1);

namespace Trellis\Scripts;

use Trellis\Support\Json;

require_once __DIR__ . '/lib/ScriptSupport.php';

/**
 * Port of scripts/corpus-report.ts — the corpus record model for the
 * fixed-corpus validation harness (SPEC §14 stage 10, trellis-e924): report
 * summarization, single-entry review checks, paired-refactor assessment, and
 * the markdown record rendering. Pure functions over §6.4 report summaries —
 * see `scripts/validate-corpus.php` for measurement and the CLI.
 *
 * The manifest shapes the model reads (`MetricCheck`, `CorpusPair`) are
 * declared here rather than next to the manifest schema in
 * validate-corpus.php (upstream's home for them): the model is the leaf,
 * validate-corpus.php requires this file and imports the shapes, so the two
 * files have no circular dependency.
 *
 * JS value semantics the record keeps: one number type (an int metric value
 * equals the same float value), `String(x)` / `JSON.stringify(x)` number
 * rendering (`1`, not `1.0`) in check details and pair failures, and
 * `toFixed()` for the markdown table cells.
 *
 * @phpstan-type MetricSnapshot array{state: string, value: int|float|null}
 * @phpstan-type EntrySummary array{id: string, index: int, partial: bool, completeness: string, productionFiles: int, productionSloc: int, testFiles: int, testSloc: int, metrics: array<string, MetricSnapshot>}
 * @phpstan-type MetricCheck array{eq?: int|float|string|bool, gt?: int|float, ge?: int|float, lt?: int|float, le?: int|float, state?: string}
 * @phpstan-type CorpusPair array{id: string, before: string, after: string, expectDecrease: list<string>, expectIncrease: list<string>, expectUnchanged: list<string>, indexDelta?: array{min?: int|float, max?: int|float}}
 * @phpstan-type CheckResult array{target: string, ok: bool, detail: string}
 * @phpstan-type MetricDelta array{before: int|float|null, after: int|float|null, delta: int|float|null}
 * @phpstan-type PairAssessment array{id: string, indexBefore: int, indexAfter: int, indexDelta: int, deltas: array<string, MetricDelta>, failures: list<string>}
 * @phpstan-type EntryRow array{id: string, summary: EntrySummary, medianMs: float, peakRssMb: float, budgetBreaches: list<string>, ...}
 * @phpstan-type RecordEnvironment array{revision: string, analyzerVersion: string, scoringVersion: string, schemaVersion: string, php: string, phpParser: string, platform: string, arch: string, cpu: string, memoryMb: int, ...}
 * @phpstan-type CorpusRecordView array{environment: RecordEnvironment, entries: list<EntryRow>, checkResults: array<string, list<CheckResult>>, pairs: list<PairAssessment>, ok: bool, ...}
 */
final class CorpusReport
{
    /** Metric ids captured per entry: the six formula terms plus review support. */
    public const SUMMARY_METRIC_IDS = [
        'complexity.cc.max.production',
        'complexity.functions.production',
        'duplication.density.production',
        'duplication.density.test',
        'duplication.duplicated-lines.production',
        'duplication.groups.production',
        'duplication.groups.test',
        'erosion.eroded-count.production',
        'erosion.eroded-count.test',
        'erosion.eroded-share.production',
        'erosion.mass.production',
        'import-cycle.density',
        'import-cycle.groups',
        'import-cycle.modules',
    ];

    /** The ordering check operators, in upstream's evaluation order. */
    private const ORDER_OPERATORS = ['gt' => '>', 'ge' => '>=', 'lt' => '<', 'le' => '<='];

    /** Pair expectation lists and their failure verbs, in upstream's order. */
    private const EXPECTATION_VERBS = ['expectDecrease' => 'decrease', 'expectIncrease' => 'increase', 'expectUnchanged' => 'be unchanged'];

    /**
     * Project a §6.4 report to its corpus summary.
     *
     * @param array<mixed> $report
     * @return EntrySummary
     */
    public static function summarizeReport(string $id, array $report): array
    {
        $metrics = [];
        foreach (self::SUMMARY_METRIC_IDS as $metricId) {
            $value = self::at($report, 'metrics', $metricId, 'value');
            $metrics[$metricId] = [
                'state' => self::string(self::at($report, 'metrics', $metricId, 'state')),
                'value' => is_int($value) || is_float($value) ? $value : null,
            ];
        }

        return [
            'id' => $id,
            'index' => self::int(self::at($report, 'score', 'index')),
            'partial' => self::at($report, 'score', 'partial') === true,
            'completeness' => self::string(self::at($report, 'completeness')),
            'productionFiles' => self::int(self::at($report, 'sourceCoverage', 'production', 'files')),
            'productionSloc' => self::int(self::at($report, 'sourceCoverage', 'production', 'sloc')),
            'testFiles' => self::int(self::at($report, 'sourceCoverage', 'test', 'files')),
            'testSloc' => self::int(self::at($report, 'sourceCoverage', 'test', 'sloc')),
            'metrics' => $metrics,
        ];
    }

    /**
     * Evaluate the manifest `checks` of one single-role entry.
     *
     * @param EntrySummary $summary
     * @param array<string, MetricCheck> $checks
     * @return list<CheckResult>
     */
    public static function evaluateChecks(array $summary, array $checks): array
    {
        $results = [];
        foreach ($checks as $target => $check) {
            $target = (string) $target;
            if (isset($check['state'])) {
                $state = $target === 'completeness'
                    ? $summary['completeness']
                    : ($summary['metrics'][$target]['state'] ?? null);
                $results[] = [
                    'target' => $target,
                    'ok' => $state === $check['state'],
                    'detail' => "{$target} state " . ($state ?? 'absent') . " (want {$check['state']})",
                ];
                continue;
            }
            $actual = self::checkActual($summary, $target);
            ['ok' => $ok, 'want' => $want] = self::evaluateOne($actual, $check);
            $results[] = ['target' => $target, 'ok' => $ok, 'detail' => "{$target} " . self::jsonValue($actual) . " (want {$want})"];
        }

        return $results;
    }

    /**
     * @param EntrySummary $summary
     */
    private static function checkActual(array $summary, string $target): int|float|string|bool|null
    {
        return match ($target) {
            'index' => $summary['index'],
            'partial' => $summary['partial'],
            'completeness' => $summary['completeness'],
            default => $summary['metrics'][$target]['value'] ?? null,
        };
    }

    /**
     * @param MetricCheck $check
     * @return array{ok: bool, want: string}
     */
    private static function evaluateOne(int|float|string|bool|null $actual, array $check): array
    {
        if (isset($check['eq'])) {
            return ['ok' => self::sameValue($actual, $check['eq']), 'want' => '== ' . self::jsString($check['eq'])];
        }
        $number = is_int($actual) || is_float($actual) ? $actual : null;
        foreach (self::ORDER_OPERATORS as $key => $symbol) {
            $bound = $check[$key] ?? null;
            if ($bound !== null) {
                return ['ok' => $number !== null && self::compare($number, $symbol, $bound), 'want' => "{$symbol} " . self::jsString($bound)];
            }
        }

        return ['ok' => false, 'want' => 'a check operator'];
    }

    /** @param '>'|'>='|'<'|'<=' $symbol */
    private static function compare(int|float $actual, string $symbol, int|float $bound): bool
    {
        return match ($symbol) {
            '>' => $actual > $bound,
            '>=' => $actual >= $bound,
            '<' => $actual < $bound,
            '<=' => $actual <= $bound,
        };
    }

    /**
     * Assess one controlled pair against its manifest expectations.
     *
     * @param CorpusPair $pair
     * @param EntrySummary $before
     * @param EntrySummary $after
     * @return PairAssessment
     */
    public static function assessPair(array $pair, array $before, array $after): array
    {
        $deltas = [];
        $failures = [];
        foreach ([...$pair['expectDecrease'], ...$pair['expectIncrease'], ...$pair['expectUnchanged']] as $id) {
            $b = $before['metrics'][$id]['value'] ?? null;
            $a = $after['metrics'][$id]['value'] ?? null;
            $deltas[$id] = ['before' => $b, 'after' => $a, 'delta' => $b !== null && $a !== null ? $a - $b : null];
            $failure = self::metricExpectationFailure($pair, $id, $b, $a);
            if ($failure !== null) {
                $failures[] = $failure;
            }
        }
        $indexDelta = $after['index'] - $before['index'];
        $indexFailure = self::indexExpectationFailure($pair, $indexDelta);
        if ($indexFailure !== null) {
            $failures[] = $indexFailure;
        }

        return [
            'id' => $pair['id'],
            'indexBefore' => $before['index'],
            'indexAfter' => $after['index'],
            'indexDelta' => $indexDelta,
            'deltas' => $deltas,
            'failures' => $failures,
        ];
    }

    /**
     * The failure message when metric `$id` breaks its pair expectation, else null.
     *
     * @param CorpusPair $pair
     */
    private static function metricExpectationFailure(array $pair, string $id, int|float|null $b, int|float|null $a): ?string
    {
        // Checked in upstream's order: decrease, increase, unchanged.
        $broken = [
            'expectDecrease' => $a === null || $b === null || $a >= $b,
            'expectIncrease' => $a === null || $b === null || $a <= $b,
            'expectUnchanged' => !self::sameValue($a, $b),
        ];
        foreach (self::EXPECTATION_VERBS as $list => $verb) {
            if ($broken[$list] && in_array($id, $pair[$list], true)) {
                return "{$id} should {$verb} (" . self::jsString($b) . ' → ' . self::jsString($a) . ')';
            }
        }

        return null;
    }

    /**
     * The failure message when the index delta breaks its pair bounds, else null.
     *
     * @param CorpusPair $pair
     */
    private static function indexExpectationFailure(array $pair, int $indexDelta): ?string
    {
        $min = $pair['indexDelta']['min'] ?? null;
        $max = $pair['indexDelta']['max'] ?? null;
        if ($min !== null && $indexDelta < $min) {
            return "index delta {$indexDelta} below minimum " . self::jsString($min);
        }
        if ($max !== null && $indexDelta > $max) {
            return "index delta {$indexDelta} above maximum " . self::jsString($max);
        }

        return null;
    }

    private static function fmtMetric(int|float|null $value): string
    {
        return $value === null ? 'n/a' : self::jsString((float) ScriptSupport::fixed((float) $value, 4));
    }

    /**
     * Render the record as the markdown skeleton for `docs/corpus-validation.md`.
     *
     * @param CorpusRecordView $record
     */
    public static function formatMarkdown(array $record): string
    {
        $env = $record['environment'];
        $lines = [
            '# Corpus validation record',
            '',
            '## Environment',
            '',
            "| revision | {$env['revision']} |",
            "| analyzer / scoring / schema | {$env['analyzerVersion']} / {$env['scoringVersion']} / {$env['schemaVersion']} |",
            "| runtime | PHP {$env['php']}, nikic/php-parser {$env['phpParser']}, {$env['platform']} {$env['arch']} |",
            "| machine | {$env['cpu']}, {$env['memoryMb']} MiB |",
            '',
            '## Entries',
            '',
            '| entry | prod files | prod sloc | index | partial | median ms | peak MiB | budget |',
            '|---|---|---|---|---|---|---|---|',
        ];
        foreach ($record['entries'] as $observation) {
            $summary = $observation['summary'];
            $verdict = $observation['budgetBreaches'] === [] ? 'ok' : implode('; ', $observation['budgetBreaches']);
            $lines[] = sprintf(
                '| %s | %d | %d | %d | %s | %s | %s | %s |',
                $observation['id'],
                $summary['productionFiles'],
                $summary['productionSloc'],
                $summary['index'],
                self::jsString($summary['partial']),
                ScriptSupport::fixed($observation['medianMs'], 0),
                ScriptSupport::fixed($observation['peakRssMb'], 0),
                $verdict,
            );
        }
        array_push($lines, '', '## Pairs', '');
        foreach ($record['pairs'] as $pair) {
            array_push($lines, "### {$pair['id']} (index {$pair['indexBefore']} → {$pair['indexAfter']})", '');
            array_push($lines, '| metric | before | after | delta |', '|---|---|---|---|');
            foreach ($pair['deltas'] as $id => $delta) {
                $lines[] = "| {$id} | " . self::fmtMetric($delta['before']) . ' | ' . self::fmtMetric($delta['after'])
                    . ' | ' . self::fmtMetric($delta['delta']) . ' |';
            }
            array_push(
                $lines,
                '',
                $pair['failures'] === [] ? 'expectations: all held' : 'FAILURES: ' . implode('; ', $pair['failures']),
                '',
            );
        }
        array_push($lines, '## Checks', '');
        foreach ($record['checkResults'] as $id => $results) {
            foreach ($results as $result) {
                $lines[] = '- ' . ($result['ok'] ? 'ok' : 'FAIL') . " {$id}: {$result['detail']}";
            }
        }
        array_push($lines, '', 'overall: ' . ($record['ok'] ? 'ok' : 'FAIL'), '');

        return implode("\n", $lines);
    }

    /**
     * JS `String(value)` (template-literal interpolation) for the scalars the
     * record prints: `1` for an integral float, `true`/`false`, `null`.
     * Shared with validate-corpus.php's budget messages.
     */
    public static function jsString(int|float|string|bool|null $value): string
    {
        return match (true) {
            is_string($value) => $value,
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => 'null',
            is_int($value) => (string) $value,
            default => self::jsNumber($value),
        };
    }

    /** JS `String(number)` for a float. */
    private static function jsNumber(float $value): string
    {
        if (is_nan($value)) {
            return 'NaN';
        }
        if (is_infinite($value)) {
            return $value > 0 ? 'Infinity' : '-Infinity';
        }
        if ($value == 0) {
            return '0';
        }
        if (floor($value) === $value && abs($value) < 1e21) {
            return sprintf('%.0f', $value);
        }

        // Shortest round-trip digits (serialize_precision -1), JS exponent form.
        return str_replace('.0e', 'e', Json::encode($value));
    }

    /** JS `JSON.stringify(value)` for a scalar check actual. */
    private static function jsonValue(int|float|string|bool|null $value): string
    {
        return is_string($value) ? Json::encode($value) : self::jsString($value);
    }

    /** JS `===` with one number type: an int equals the same float value. */
    private static function sameValue(int|float|string|bool|null $a, int|float|string|bool|null $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return (float) $a === (float) $b;
        }

        return $a === $b;
    }

    /** The value at `$keys` below `$value` (optional chaining), or null. */
    private static function at(mixed $value, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            $value = is_array($value) ? $value[$key] ?? null : null;
        }

        return $value;
    }

    /** A state field (`?? "absent"` for an absent one). */
    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : 'absent';
    }

    /** A count/index field (`?? 0` for an absent one). */
    private static function int(mixed $value): int
    {
        return is_int($value) ? $value : (is_float($value) ? (int) $value : 0);
    }
}
