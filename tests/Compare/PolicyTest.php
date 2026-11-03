<?php

declare(strict_types=1);

/*
 * Port of src/compare/policy.test.ts — the §6.5/§9 failure policies over
 * minimal pre-provider reports: max index, metric budgets, score regression
 * and new findings, each evaluated independently with coded reasons.
 */

use Trellis\Compare\Policy;
use Trellis\Tests\Compare\Fixtures\LegacyReports as L;

/**
 * The results keyed by subject (else policy kind), as upstream's
 * `new Map(results.map((r) => [r.subject ?? r.policy, r]))`.
 *
 * @param list<array<string, mixed>> $results
 * @return array<string, array<string, mixed>>
 */
function policyTestBySubject(array $results): array
{
    $byKey = [];
    foreach ($results as $result) {
        $byKey[$result['subject'] ?? $result['policy']] = $result;
    }

    return $byKey;
}

describe('assessPolicy max-index', function () {
    test('passes at or below the configured maximum and fails above it', function () {
        $atLimit = Policy::assessPolicy(L::policyBaseReport(40), L::policy(['maxIndex' => 40]));
        expect($atLimit['failed'])->toBeFalse();
        expect($atLimit['results'][0])->toMatchArray(['policy' => 'max-index', 'status' => 'pass']);
        $over = Policy::assessPolicy(L::policyBaseReport(41), L::policy(['maxIndex' => 40]));
        expect($over['failed'])->toBeTrue();
        expect($over['results'][0]['status'])->toBe('fail');
        expect($over['results'][0]['reasons'][0])->toBe([
            'code' => 'index-exceeds-max',
            'message' => 'sloppiness index 41 exceeds the configured maximum 40 (lower is better)',
        ]);
    });

    test('evaluates nothing when no policy is configured', function () {
        $assessment = Policy::assessPolicy(L::policyBaseReport(99), L::policy());
        expect($assessment)->toBe(['failed' => false, 'results' => []]);
    });
});

describe('assessPolicy metric budgets', function () {
    test('fails a budget whose metric exceeds the max, passes one within it', function () {
        $assessment = Policy::assessPolicy(
            L::policyBaseReport(),
            L::policy(['budgets' => ['duplication.density' => ['max' => 0.05]]]),
        );
        expect($assessment['failed'])->toBeFalse();
        $failing = Policy::assessPolicy(
            L::policyBaseReport(),
            L::policy(['budgets' => ['duplication.density' => ['max' => 0.02]]]),
        );
        expect($failing['failed'])->toBeTrue();
        expect($failing['results'][0])->toMatchArray([
            'policy' => 'metric-budget',
            'subject' => 'duplication.density',
            'status' => 'fail',
        ]);
        expect($failing['results'][0]['reasons'][0])->toBe([
            'code' => 'budget-exceeded',
            'message' => 'metric "duplication.density" is 0.03 ratio, over the budgeted max 0.02',
        ]);
    });

    test('fails closed on a budget naming a metric absent from the report', function () {
        $assessment = Policy::assessPolicy(
            L::policyBaseReport(),
            L::policy(['budgets' => ['erosion.eroded-share.production' => ['max' => 0.1]]]),
        );
        expect($assessment['failed'])->toBeTrue();
        expect($assessment['results'][0]['reasons'][0]['code'])->toBe('budget-metric-unknown');
    });

    // trellis-php deviation (security): upstream skips this budget, so one file that exhausts the
    // duplication work cap made every duplication budget pass.
    test('fails closed on a budget over an incomplete metric without a value', function () {
        $report = L::policyBaseReport();
        $report['completeness'] = 'incomplete';
        $report['score']['partial'] = true;
        $report['metrics']['duplication.density'] = [
            'id' => 'duplication.density',
            'state' => 'incomplete',
            'unit' => 'ratio',
            'reason' => 'token budget exhausted',
        ];
        $assessment = Policy::assessPolicy($report, L::policy(['budgets' => ['duplication.density' => ['max' => 0.02]]]));
        expect($assessment['failed'])->toBeTrue();
        expect($assessment['results'][0]['status'])->toBe('fail');
        expect($assessment['results'][0]['reasons'][0]['code'])->toBe('budget-metric-unevaluable');
        expect($assessment['results'][0]['reasons'][0]['message'])->toContain('fails closed');
    });

    test('fails closed on a budget over an unsupported metric', function () {
        $report = L::policyBaseReport();
        $report['metrics']['duplication.density'] = ['id' => 'duplication.density', 'state' => 'unsupported', 'unit' => 'ratio'];
        $assessment = Policy::assessPolicy($report, L::policy(['budgets' => ['duplication.density' => ['max' => 0.02]]]));
        expect($assessment['failed'])->toBeTrue();
        expect($assessment['results'][0]['status'])->toBe('fail');
    });

    test('skips a budget over a not-applicable metric without failing', function () {
        $report = L::policyBaseReport();
        $report['metrics']['duplication.density'] = ['id' => 'duplication.density', 'state' => 'not-applicable', 'unit' => 'ratio'];
        $assessment = Policy::assessPolicy($report, L::policy(['budgets' => ['duplication.density' => ['max' => 0.02]]]));
        expect($assessment['failed'])->toBeFalse();
        expect($assessment['results'][0]['status'])->toBe('skipped');
        expect($assessment['results'][0]['reasons'][0]['code'])->toBe('budget-metric-unevaluable');
    });

    test('evaluates budgets in sorted metric-id order', function () {
        $assessment = Policy::assessPolicy(L::policyBaseReport(), L::policy(['budgets' => [
            'erosion.todo-count' => ['max' => 1],
            'duplication.density' => ['max' => 1],
        ]]));
        expect(array_column($assessment['results'], 'subject'))->toBe(['duplication.density', 'erosion.todo-count']);
    });
});

describe('assessPolicy score regression', function () {
    test('skips without a baseline and never fails a first run', function () {
        $assessment = Policy::assessPolicy(L::policyBaseReport(90), L::policy(['regression' => ['maxIncrease' => 0]]));
        expect($assessment['failed'])->toBeFalse();
        expect($assessment['results'][0]['status'])->toBe('skipped');
        expect($assessment['results'][0]['reasons'][0]['code'])->toBe('baseline-absent');
    });

    test('applies the absolute tolerance in index points, not zero', function () {
        $baseline = L::policyBaseReport(20);
        $within = Policy::assessPolicy(L::policyBaseReport(22), L::policy(['regression' => ['maxIncrease' => 2]]), ['baseline' => $baseline]);
        expect($within['failed'])->toBeFalse();
        $over = Policy::assessPolicy(L::policyBaseReport(23), L::policy(['regression' => ['maxIncrease' => 2]]), ['baseline' => $baseline]);
        expect($over['failed'])->toBeTrue();
        expect($over['results'][0]['reasons'][0])->toBe([
            'code' => 'regression-exceeds-absolute',
            'message' => 'index rose 3 points (20 → 23), over the absolute tolerance 2',
        ]);
    });

    test('applies the relative tolerance as a percentage of the baseline index', function () {
        $baseline = L::policyBaseReport(20);
        $within = Policy::assessPolicy(
            L::policyBaseReport(22),
            L::policy(['regression' => ['maxIncreasePercent' => 10]]),
            ['baseline' => $baseline],
        );
        expect($within['failed'])->toBeFalse();
        $over = Policy::assessPolicy(
            L::policyBaseReport(23),
            L::policy(['regression' => ['maxIncreasePercent' => 10]]),
            ['baseline' => $baseline],
        );
        expect($over['failed'])->toBeTrue();
        expect($over['results'][0]['reasons'][0])->toBe([
            'code' => 'regression-exceeds-relative',
            'message' => 'index rose 3 points (20 → 23), over the relative tolerance 10% of the baseline (2)',
        ]);
    });

    test('fails when either configured bound is exceeded', function () {
        // Absolute bound satisfied (1 ≤ 2) but relative bound tripped (1 > 20×4%).
        $assessment = Policy::assessPolicy(
            L::policyBaseReport(21),
            L::policy(['regression' => ['maxIncrease' => 2, 'maxIncreasePercent' => 4]]),
            ['baseline' => L::policyBaseReport(20)],
        );
        expect($assessment['failed'])->toBeTrue();
        expect(array_column($assessment['results'][0]['reasons'], 'code'))->toBe(['regression-exceeds-relative']);
        expect($assessment['results'][0]['reasons'][0]['message'])->toContain('of the baseline (0.8)');
    });

    test('tolerates zero increase when the regression block carries no knobs', function () {
        $assessment = Policy::assessPolicy(L::policyBaseReport(21), L::policy(['regression' => []]), [
            'baseline' => L::policyBaseReport(20),
        ]);
        expect($assessment['failed'])->toBeTrue();
        expect($assessment['results'][0]['reasons'][0])->toBe([
            'code' => 'regression-exceeds-absolute',
            'message' => 'index rose 1 points (20 → 21) with zero configured tolerance',
        ]);
    });

    test('never treats an equal or better index as a regression', function () {
        foreach ([20, 5] as $index) {
            $assessment = Policy::assessPolicy(L::policyBaseReport($index), L::policy(['regression' => []]), [
                'baseline' => L::policyBaseReport(20),
            ]);
            expect($assessment['failed'])->toBeFalse();
            expect($assessment['results'][0]['status'])->toBe('pass');
        }
    });

    test('fails closed on an incompatible baseline instead of silently passing', function () {
        $baseline = [...L::policyBaseReport(20), 'analyzerVersion' => '9.9.9'];
        $assessment = Policy::assessPolicy(L::policyBaseReport(20), L::policy(['regression' => ['maxIncrease' => 5]]), [
            'baseline' => $baseline,
        ]);
        expect($assessment['failed'])->toBeTrue();
        expect($assessment['results'][0]['status'])->toBe('fail');
        expect($assessment['results'][0]['reasons'][0]['code'])->toBe('baseline-incompatible');
        expect($assessment['results'][0]['reasons'][0]['message'])->toBe(
            'the baseline report is not comparable: analyzer versions differ (9.9.9 vs 0.2.0): measurement semantics are not compatible',
        );
    });
});

describe('assessPolicy new findings', function () {
    test('fails on a new finding of a listed kind and passes on persistent ones', function () {
        $baseline = L::policyBaseReport();
        $baseline['findings'] = [L::finding('complexity.hotspot', 'src/A.php', 10)];
        $current = L::policyBaseReport();
        $current['findings'] = [
            L::finding('complexity.hotspot', 'src/A.php', 14), // line shift: persistent
            L::finding('import-cycle', 'src/CycA.php', 1), // new
        ];
        $assessment = Policy::assessPolicy($current, L::policy(['failOnNew' => ['import-cycle']]), ['baseline' => $baseline]);
        expect($assessment['failed'])->toBeTrue();
        expect($assessment['results'][0])->toMatchArray([
            'policy' => 'new-findings',
            'subject' => 'import-cycle',
            'status' => 'fail',
        ]);
        expect($assessment['results'][0]['reasons'][0])->toBe([
            'code' => 'new-finding',
            'message' => '1 new "import-cycle" finding(s) vs the baseline: src/CycA.php:1',
        ]);
    });

    test('passes when new findings are not of a listed kind', function () {
        $current = L::policyBaseReport();
        $current['findings'] = [L::finding('duplication.clone-group', 'src/Dup.php', 1)];
        $assessment = Policy::assessPolicy($current, L::policy(['failOnNew' => ['import-cycle']]), [
            'baseline' => L::policyBaseReport(),
        ]);
        expect($assessment['failed'])->toBeFalse();
        expect($assessment['results'][0]['status'])->toBe('pass');
    });

    test('bounds the locations listed in one reason message', function () {
        $current = L::policyBaseReport();
        $current['findings'] = array_map(
            static fn(int $i): array => L::finding('import-cycle', "src/Cyc{$i}.php", 1),
            range(0, 7),
        );
        $assessment = Policy::assessPolicy($current, L::policy(['failOnNew' => ['import-cycle']]), [
            'baseline' => L::policyBaseReport(),
        ]);
        $message = $assessment['results'][0]['reasons'][0]['message'];
        expect($message)->toContain('8 new')
            ->and($message)->toContain('(+3 more)');
    });

    test('a better aggregate index cannot suppress a configured new-cycle failure', function () {
        $baseline = L::policyBaseReport(40);
        $current = L::policyBaseReport(10); // dramatically better, and under maxIndex
        $current['findings'] = [L::finding('import-cycle', 'src/CycA.php', 1)];
        $assessment = Policy::assessPolicy(
            $current,
            L::policy([
                'maxIndex' => 40,
                'regression' => ['maxIncrease' => 0],
                'failOnNew' => ['import-cycle', 'complexity.hotspot'],
            ]),
            ['baseline' => $baseline],
        );
        expect($assessment['failed'])->toBeTrue();
        $byPolicy = policyTestBySubject($assessment['results']);
        expect($byPolicy['max-index']['status'])->toBe('pass');
        expect($byPolicy['score-regression']['status'])->toBe('pass');
        expect($byPolicy['import-cycle']['status'])->toBe('fail');
        expect($byPolicy['complexity.hotspot']['status'])->toBe('pass');
    });

    test('reports baseline-absent and baseline-incompatible per failOnNew kind', function () {
        $absent = Policy::assessPolicy(L::policyBaseReport(), L::policy(['failOnNew' => ['import-cycle']]));
        expect($absent['failed'])->toBeFalse();
        expect($absent['results'][0])->toMatchArray([
            'policy' => 'new-findings',
            'subject' => 'import-cycle',
            'status' => 'skipped',
        ]);
        // Upstream's `{ ...blocker, policy, subject }` spread order.
        expect(array_keys($absent['results'][0]))->toBe(['policy', 'status', 'reasons', 'subject']);
        $incompatible = Policy::assessPolicy(L::policyBaseReport(), L::policy(['failOnNew' => ['import-cycle']]), [
            'baseline' => [...L::policyBaseReport(), 'scoringVersion' => '9.9.9'],
        ]);
        expect($incompatible['failed'])->toBeTrue();
        expect($incompatible['results'][0]['reasons'][0]['code'])->toBe('baseline-incompatible');
    });
});
