<?php

declare(strict_types=1);

use Trellis\Audit\Audit;
use Trellis\Scripts\CorpusReport;
use Trellis\Tests\Support\TempDir;

require_once __DIR__ . '/../../scripts/corpus-report.php';

/**
 * A minimal summary with the given metric values; unlisted metrics are absent.
 *
 * @param array<string, int|float> $metrics
 * @return array<string, mixed>
 */
function corpusSummary(string $id, int $index, array $metrics): array
{
    $snapshots = [];
    foreach ($metrics as $metricId => $value) {
        $snapshots[$metricId] = ['state' => 'complete', 'value' => $value];
    }

    return [
        'id' => $id,
        'index' => $index,
        'partial' => false,
        'completeness' => 'complete',
        'productionFiles' => 1,
        'productionSloc' => 10,
        'testFiles' => 0,
        'testSloc' => 0,
        'metrics' => $snapshots,
    ];
}

/**
 * A pair definition with upstream's zod defaults applied.
 *
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function corpusPair(array $overrides): array
{
    return [
        'id' => 'p',
        'before' => 'a',
        'after' => 'b',
        'expectDecrease' => [],
        'expectIncrease' => [],
        'expectUnchanged' => [],
        ...$overrides,
    ];
}

describe('summarizeReport', function () {
    test('projects a real audit report to its corpus summary', function () {
        $repo = TempDir::create('trellis-corpus-summary-');
        try {
            TempDir::write($repo, [
                'composer.json' => json_encode(['name' => 'summary/fixture', 'autoload' => ['psr-4' => ['App\\' => 'src/']]]),
                'src/A.php' => "<?php\n\nnamespace App;\n\nfinal class A\n{\n    public const A = 1;\n}\n",
            ]);
            $report = Audit::auditWorkspace($repo);
            $projected = CorpusReport::summarizeReport('x', $report);
            expect($projected['id'])->toBe('x')
                ->and($projected['index'])->toBe($report['score']['index'])
                ->and($projected['completeness'])->toBe('complete')
                ->and($projected['productionFiles'])->toBe(1)
                ->and($projected['metrics']['import-cycle.groups'])->toBe(['state' => 'complete', 'value' => 0])
                ->and($projected['metrics']['duplication.density.test']['state'])->toBe('not-applicable')
                ->and($projected['metrics']['duplication.density.test']['value'])->toBeNull();
        } finally {
            TempDir::remove($repo);
        }
    });

    test('captures every summary metric id, marking unreported ones absent', function () {
        $projected = CorpusReport::summarizeReport('empty', ['metrics' => ['import-cycle.groups' => ['state' => 'complete', 'value' => 2]]]);
        expect(array_keys($projected['metrics']))->toBe(CorpusReport::SUMMARY_METRIC_IDS)
            ->and($projected['metrics']['import-cycle.groups'])->toBe(['state' => 'complete', 'value' => 2])
            ->and($projected['metrics']['erosion.mass.production'])->toBe(['state' => 'absent', 'value' => null])
            ->and($projected['productionSloc'])->toBe(0);
    });
});

describe('evaluateChecks', function () {
    $base = corpusSummary('s', 7, ['duplication.groups.production' => 3]);

    test('passes and fails scalar operators against the actual value', function () use ($base) {
        $results = CorpusReport::evaluateChecks($base, [
            'index' => ['eq' => 7],
            'duplication.groups.production' => ['gt' => 2],
            'partial' => ['eq' => false],
            'completeness' => ['eq' => 'complete'],
        ]);
        expect(array_column($results, 'ok'))->toBe([true, true, true, true]);
        $failing = CorpusReport::evaluateChecks($base, [
            'index' => ['ge' => 8],
            'duplication.groups.production' => ['lt' => 3],
        ]);
        expect(array_column($failing, 'ok'))->toBe([false, false])
            ->and($failing[0]['detail'])->toContain('want >= 8');
    });

    test('supports le and reports a null value for absent metrics', function () use ($base) {
        [$pass, $absent] = CorpusReport::evaluateChecks($base, [
            'duplication.groups.production' => ['le' => 3],
            'erosion.eroded-count.production' => ['eq' => 0],
        ]);
        expect($pass['ok'])->toBeTrue()
            ->and($absent['ok'])->toBeFalse()
            ->and($absent['detail'])->toContain('null');
    });

    test('compares metric and completeness states', function () {
        $withIncomplete = corpusSummary('s', 100, []);
        $withIncomplete['completeness'] = 'incomplete';
        $withIncomplete['metrics']['complexity.functions.production'] = ['state' => 'incomplete', 'value' => null];
        $results = CorpusReport::evaluateChecks($withIncomplete, [
            'completeness' => ['state' => 'incomplete'],
            'complexity.functions.production' => ['state' => 'incomplete'],
            'import-cycle.groups' => ['state' => 'incomplete'],
        ]);
        expect(array_column($results, 'ok'))->toBe([true, true, false])
            ->and($results[2]['detail'])->toContain('absent');
    });

    test('a check with no operator never passes', function () use ($base) {
        [$result] = CorpusReport::evaluateChecks($base, ['index' => []]);
        expect($result['ok'])->toBeFalse()
            ->and($result['detail'])->toContain('a check operator');
    });

    test('compares numbers by value and renders actuals as JSON', function () {
        $summary = corpusSummary('s', 0, ['duplication.density.test' => 1.0]);
        $results = CorpusReport::evaluateChecks($summary, [
            'duplication.density.test' => ['eq' => 1],
            'completeness' => ['eq' => 'complete'],
        ]);
        expect(array_column($results, 'ok'))->toBe([true, true])
            ->and($results[0]['detail'])->toBe('duplication.density.test 1 (want == 1)')
            ->and($results[1]['detail'])->toBe('completeness "complete" (want == complete)');
    });
});

describe('assessPair', function () {
    test('accepts intended moves and holds unrelated metrics to equality', function () {
        $before = corpusSummary('a', 10, ['duplication.groups.production' => 2, 'import-cycle.groups' => 0]);
        $after = corpusSummary('b', 4, ['duplication.groups.production' => 0, 'import-cycle.groups' => 0]);
        $assessment = CorpusReport::assessPair(corpusPair([
            'expectDecrease' => ['duplication.groups.production'],
            'expectUnchanged' => ['import-cycle.groups'],
            'indexDelta' => ['max' => 0],
        ]), $before, $after);
        expect($assessment['failures'])->toBe([])
            ->and($assessment['deltas']['duplication.groups.production'])->toBe(['before' => 2, 'after' => 0, 'delta' => -2])
            ->and($assessment['indexDelta'])->toBe(-6);
    });

    test('reports each broken expectation with its before/after values', function () {
        $before = corpusSummary('a', 10, ['duplication.groups.production' => 2, 'erosion.eroded-count.production' => 1]);
        $after = corpusSummary('b', 20, ['duplication.groups.production' => 2, 'erosion.eroded-count.production' => 2]);
        $assessment = CorpusReport::assessPair(corpusPair([
            'expectDecrease' => ['duplication.groups.production'],
            'expectIncrease' => ['import-cycle.groups'],
            'expectUnchanged' => ['erosion.eroded-count.production'],
            'indexDelta' => ['min' => -2, 'max' => 5],
        ]), $before, $after);
        expect($assessment['failures'])->toBe([
            'duplication.groups.production should decrease (2 → 2)',
            'import-cycle.groups should increase (null → null)',
            'erosion.eroded-count.production should be unchanged (1 → 2)',
            'index delta 10 above maximum 5',
        ]);
    });

    test('flags an index delta below the minimum bound', function () {
        $assessment = CorpusReport::assessPair(corpusPair(['indexDelta' => ['min' => -2]]), corpusSummary('a', 10, []), corpusSummary('b', 5, []));
        expect($assessment['failures'])->toBe(['index delta -5 below minimum -2']);
    });

    test('treats an integer and the same float value as unchanged', function () {
        $assessment = CorpusReport::assessPair(
            corpusPair(['expectUnchanged' => ['duplication.density.production']]),
            corpusSummary('a', 0, ['duplication.density.production' => 0]),
            corpusSummary('b', 0, ['duplication.density.production' => 0.0]),
        );
        expect($assessment['failures'])->toBe([]);
    });
});

describe('formatMarkdown', function () {
    test('renders environment, entries, pairs, checks, and the verdict', function () {
        $record = [
            'environment' => [
                'revision' => 'abc123',
                'analyzerVersion' => '0.2.0',
                'scoringVersion' => '0.1.0-provisional',
                'schemaVersion' => '1.0.0',
                'php' => '8.3.13',
                'phpParser' => 'v5.9.0',
                'platform' => 'linux',
                'arch' => 'x64',
                'cpu' => 'Test CPU',
                'memoryMb' => 1024,
            ],
            'entries' => [
                ['id' => 'clean-small', 'summary' => corpusSummary('clean-small', 0, []), 'medianMs' => 12.3, 'peakRssMb' => 200.0, 'budgetBreaches' => []],
                ['id' => 'slow', 'summary' => corpusSummary('slow', 1, []), 'medianMs' => 9999.0, 'peakRssMb' => 300.0, 'budgetBreaches' => ['median 9999ms exceeds budget 2000ms']],
            ],
            'checkResults' => [
                'clean-small' => [['target' => 'index', 'ok' => true, 'detail' => 'index 0 (want == 0)']],
            ],
            'pairs' => [
                [
                    'id' => 'clone-removal',
                    'indexBefore' => 16,
                    'indexAfter' => 0,
                    'indexDelta' => -16,
                    'deltas' => [
                        'duplication.groups.production' => ['before' => 1, 'after' => 0, 'delta' => -1],
                        'duplication.density.production' => ['before' => null, 'after' => null, 'delta' => null],
                        'erosion.eroded-share.production' => ['before' => 0.0, 'after' => 0.955136, 'delta' => 0.955136],
                    ],
                    'failures' => [],
                ],
                ['id' => 'broken-pair', 'indexBefore' => 0, 'indexAfter' => 1, 'indexDelta' => 1, 'deltas' => [], 'failures' => ['x should decrease (1 → 2)']],
            ],
            'ok' => false,
        ];
        $markdown = CorpusReport::formatMarkdown($record);
        expect($markdown)->toContain('| revision | abc123 |')
            ->toContain('0.2.0 / 0.1.0-provisional / 1.0.0')
            ->toContain('| runtime | PHP 8.3.13, nikic/php-parser v5.9.0, linux x64 |')
            ->toContain('| machine | Test CPU, 1024 MiB |')
            ->toContain('| clean-small | 1 | 10 | 0 | false | 12 | 200 | ok |')
            ->toContain('median 9999ms exceeds budget 2000ms')
            ->toContain('### clone-removal (index 16 → 0)')
            ->toContain('| duplication.density.production | n/a | n/a | n/a |')
            ->toContain('| erosion.eroded-share.production | 0 | 0.9551 | 0.9551 |')
            ->toContain('expectations: all held')
            ->toContain('FAILURES: x should decrease (1 → 2)')
            ->toContain('- ok clean-small: index 0 (want == 0)')
            ->toContain('overall: FAIL');
    });
});

describe('jsString', function () {
    test('renders scalars as JS template interpolation does', function () {
        expect(CorpusReport::jsString(1.0))->toBe('1')
            ->and(CorpusReport::jsString(-0.0))->toBe('0')
            ->and(CorpusReport::jsString(0.579439))->toBe('0.579439')
            ->and(CorpusReport::jsString(0.1 + 0.2))->toBe('0.30000000000000004')
            ->and(CorpusReport::jsString(2000))->toBe('2000')
            ->and(CorpusReport::jsString(true))->toBe('true')
            ->and(CorpusReport::jsString(null))->toBe('null')
            ->and(CorpusReport::jsString('complete'))->toBe('complete');
    });
});
