<?php

declare(strict_types=1);

use Trellis\Scripts\ReportQualityMetrics;
use Trellis\Tests\Scripts\Support\ScriptRunner;
use Trellis\Tests\Support\TempDir;

require_once __DIR__ . '/../../scripts/report-quality-metrics.php';

/** A minimal Clover document whose project metrics carry the given counters. */
function qualityClover(int $methods, int $coveredMethods, int $statements, int $coveredStatements): string
{
    return '<?xml version="1.0"?><coverage><project timestamp="1">'
        . '<file name="/r/src/A.php"><metrics methods="1" coveredmethods="0" statements="1" coveredstatements="0"/></file>'
        . sprintf('<metrics files="1" methods="%d" coveredmethods="%d" statements="%d" coveredstatements="%d"/>', $methods, $coveredMethods, $statements, $coveredStatements)
        . '</project></coverage>';
}

/** @param array<string, string|null> $overrides */
function qualityInputs(array $overrides = []): array
{
    return array_merge(['summaryJson' => null, 'clover' => null, 'coverageBudgets' => null, 'fileSizeBudgets' => null, 'debtBudget' => null], $overrides);
}

describe('parseClover', function () {
    test('reads the project totals, not the per-file metrics', function () {
        $totals = ReportQualityMetrics::parseClover(qualityClover(10, 6, 40, 30));
        expect($totals)->toBe([
            'functions' => ['hit' => 6, 'found' => 10, 'pct' => 60.0],
            'lines' => ['hit' => 30, 'found' => 40, 'pct' => 75.0],
        ]);
    });

    test('returns null for empty input', function () {
        expect(ReportQualityMetrics::parseClover(''))->toBeNull()
            ->and(ReportQualityMetrics::parseClover("# nothing useful here\n"))->toBeNull();
    });

    test('treats zero-found counters as 100% to avoid NaN', function () {
        $totals = ReportQualityMetrics::parseClover(qualityClover(0, 0, 0, 0));
        expect($totals['functions']['pct'] ?? null)->toBe(100.0)
            ->and($totals['lines']['pct'] ?? null)->toBe(100.0);
    });
});

describe('summariseFileSizes', function () {
    test('reports grandfather count and largest entry', function () {
        $json = json_encode(['threshold' => 500, 'budgets' => ['a.php' => 600, 'b.php' => 1200, 'c.php' => 750]]);
        expect(ReportQualityMetrics::summariseFileSizes((string) $json))->toBe(['threshold' => 500, 'grandfathered' => 3, 'largest' => 1200]);
    });

    test('handles empty budgets', function () {
        expect(ReportQualityMetrics::summariseFileSizes('{"threshold": 500, "budgets": {}}'))->toBe(['threshold' => 500, 'grandfathered' => 0, 'largest' => 0]);
    });
});

describe('summariseDebt', function () {
    test('counts allowlist entries', function () {
        expect(ReportQualityMetrics::summariseDebt('{"allowlist": ["a:1", "b:2"]}'))->toBe(['grandfathered' => 2])
            ->and(ReportQualityMetrics::summariseDebt('{"allowlist": []}'))->toBe(['grandfathered' => 0]);
    });
});

describe('formatReport', function () {
    test('emits coverage delta vs floor and ratchet counts', function () {
        $report = ReportQualityMetrics::formatReport(qualityInputs([
            'clover' => qualityClover(10, 9, 100, 95),
            'coverageBudgets' => '{"functions": 85, "lines": 90}',
            'fileSizeBudgets' => '{"threshold": 500, "budgets": {"x.php": 700}}',
            'debtBudget' => '{"allowlist": []}',
        ]));
        expect($report)->toContain('## Code-quality metrics')
            ->toContain('Coverage — functions | 90.00% (floor 85.00%, +5.00pt)')
            ->toContain('Coverage — lines | 95.00% (floor 90.00%, +5.00pt)')
            ->toContain('grandfathered files | 1 (largest 700 lines vs 500 threshold)')
            ->toContain('Untracked debt markers — grandfathered | 0');
    });

    test('renders a negative delta without a plus sign', function () {
        $report = ReportQualityMetrics::formatReport(qualityInputs([
            'summaryJson' => '{"functions": 80, "lines": 89.5}',
            'coverageBudgets' => '{"functions": 85, "lines": 90}',
        ]));
        expect($report)->toContain('Coverage — functions | 80.00% (floor 85.00%, -5.00pt)')
            ->toContain('Coverage — lines | 89.50% (floor 90.00%, -0.50pt)');
    });

    test('renders a placeholder row when coverage inputs are missing', function () {
        expect(ReportQualityMetrics::formatReport(qualityInputs()))->toContain('| Coverage | — (summary.json/clover.xml or budgets missing) |');
    });

    test('prefers summary.json over clover for coverage numbers', function () {
        $report = ReportQualityMetrics::formatReport(qualityInputs([
            'summaryJson' => '{"functions": 87.5, "lines": 92.34}',
            'clover' => qualityClover(10, 1, 100, 1),
            'coverageBudgets' => '{"functions": 85, "lines": 90}',
        ]));
        expect($report)->toContain('Coverage — functions | 87.50% (floor 85.00%, +2.50pt)')
            ->toContain('Coverage — lines | 92.34% (floor 90.00%, +2.34pt)');
    });
});

describe('CLI integration', function () {
    test('CLI exits 0 and prints the panel against a synthetic repo', function () {
        $root = TempDir::create('report-quality-metrics-');
        try {
            TempDir::write($root, [
                'scripts/coverage-budgets.json' => '{"functions": 80, "lines": 85}',
                'scripts/file-size-budgets.json' => '{"threshold": 500, "budgets": {}}',
                'scripts/debt-markers-budget.json' => '{"trackerPatterns": [], "allowlist": []}',
                'coverage/clover.xml' => qualityClover(10, 9, 100, 95),
            ]);
            $run = ScriptRunner::run('report-quality-metrics.php', ['--repo-root', $root], ['GITHUB_STEP_SUMMARY' => '']);
            expect($run['exitCode'])->toBe(0)
                ->and($run['stdout'])->toContain('Code-quality metrics')
                ->and($run['stdout'])->toContain('Coverage — functions | 90.00%');
        } finally {
            TempDir::remove($root);
        }
    });
});
