<?php

declare(strict_types=1);

use Trellis\Scripts\CheckCoverage;
use Trellis\Tests\Scripts\Support\ScriptRunner;
use Trellis\Tests\Support\TempDir;

require_once __DIR__ . '/../../scripts/check-coverage.php';

/** A PHPUnit-shaped Clover report rooted at `$root` with one row per file. */
function cloverReport(string $root, array $files, array $project): string
{
    $rows = '';
    foreach ($files as $name => [$methods, $coveredMethods, $statements, $coveredStatements]) {
        $rows .= sprintf(
            '<file name="%s/%s"><class name="X"><metrics methods="%d" coveredmethods="%d"/></class>'
            . '<line num="1" type="stmt" count="1"/><metrics loc="10" ncloc="8" classes="1" methods="%d" coveredmethods="%d" '
            . 'conditionals="0" coveredconditionals="0" statements="%d" coveredstatements="%d" elements="0" coveredelements="0"/></file>',
            $root,
            $name,
            $methods,
            $coveredMethods,
            $methods,
            $coveredMethods,
            $statements,
            $coveredStatements,
        );
    }
    [$methods, $coveredMethods, $statements, $coveredStatements] = $project;

    return '<?xml version="1.0" encoding="UTF-8"?><coverage generated="1"><project timestamp="1">' . $rows
        . sprintf('<metrics files="%d" methods="%d" coveredmethods="%d" statements="%d" coveredstatements="%d"/>', count($files), $methods, $coveredMethods, $statements, $coveredStatements)
        . '</project></coverage>';
}

/** Clover twin of upstream's COVERAGE_TABLE_PASS: a 90/95 and a 100/100 file, 95/97.5 overall. */
function cloverPass(string $root): string
{
    return cloverReport($root, ['src/a.php' => [10, 9, 20, 19], 'src/b.php' => [10, 10, 20, 20]], [20, 19, 40, 39]);
}

/** Clover twin of upstream's COVERAGE_TABLE_FAIL: 40/50 everywhere. */
function cloverFail(string $root): string
{
    return cloverReport($root, ['src/a.php' => [10, 4, 20, 10]], [10, 4, 20, 10]);
}

describe('loadBudgets', function () {
    test('parses valid percentages with no packages map', function () {
        $b = CheckCoverage::loadBudgets(json_encode(['functions' => 85.5, 'lines' => 90.25]));
        expect($b)->toBe(['functions' => 85.5, 'lines' => 90.25, 'packages' => []]);
    });

    test('parses per-package floors', function () {
        $b = CheckCoverage::loadBudgets(json_encode(['functions' => 80, 'lines' => 85, 'packages' => ['src/Core/' => ['functions' => 95, 'lines' => 98]]]));
        expect($b['packages']['src/Core/'])->toBe(['functions' => 95.0, 'lines' => 98.0]);
    });

    test('rejects out-of-range functions floor', function () {
        expect(fn() => CheckCoverage::loadBudgets(json_encode(['functions' => 120, 'lines' => 90])))->toThrow(RuntimeException::class, 'functions');
    });

    test('rejects non-numeric lines floor', function () {
        expect(fn() => CheckCoverage::loadBudgets(json_encode(['functions' => 85, 'lines' => '90'])))->toThrow(RuntimeException::class, 'lines');
    });

    test('rejects malformed packages map', function () {
        expect(fn() => CheckCoverage::loadBudgets(json_encode(['functions' => 80, 'lines' => 85, 'packages' => ['src/x/' => ['functions' => 'nope']]])))
            ->toThrow(RuntimeException::class, 'packages');
    });
});

describe('parseCloverTotals', function () {
    test('extracts functions and lines from the project metrics', function () {
        expect(CheckCoverage::parseCloverTotals(cloverPass('/repo')))->toBe(['functions' => 95.0, 'lines' => 97.5]);
    });

    test('treats an empty denominator as fully covered', function () {
        expect(CheckCoverage::parseCloverTotals(cloverReport('/repo', [], [0, 0, 0, 0])))->toBe(['functions' => 100.0, 'lines' => 100.0]);
    });

    test('returns null when the project metrics are missing', function () {
        expect(CheckCoverage::parseCloverTotals("no coverage report here\n"))->toBeNull()
            ->and(CheckCoverage::parseCloverTotals('<coverage><project/></coverage>'))->toBeNull();
    });
});

describe('parseCloverFiles', function () {
    test('extracts per-file rows relative to the repo root, skipping class metrics', function () {
        $root = TempDir::create('check-coverage-');
        try {
            $rows = CheckCoverage::parseCloverFiles(cloverPass($root), $root);
            expect(array_column($rows, 'file'))->toBe(['src/a.php', 'src/b.php'])
                ->and($rows[0])->toBe(['file' => 'src/a.php', 'functions' => 90.0, 'lines' => 95.0]);
        } finally {
            TempDir::remove($root);
        }
    });
});

describe('checkBudgets — synthetic pass', function () {
    test('no failures when totals clear floors', function () {
        $budgets = ['functions' => 85.0, 'lines' => 90.0, 'packages' => []];
        expect(CheckCoverage::checkBudgets(['functions' => 95.0, 'lines' => 97.5], [], $budgets))->toBe([]);
    });

    test('per-package floors pass when aggregates clear them', function () {
        $root = TempDir::create('check-coverage-');
        try {
            $budgets = ['functions' => 80.0, 'lines' => 85.0, 'packages' => ['src/' => ['functions' => 90.0, 'lines' => 95.0]]];
            $xml = cloverPass($root);
            $totals = CheckCoverage::parseCloverTotals($xml);
            expect($totals)->not->toBeNull()
                ->and(CheckCoverage::checkBudgets($totals ?? [], CheckCoverage::parseCloverFiles($xml, $root), $budgets))->toBe([]);
        } finally {
            TempDir::remove($root);
        }
    });
});

describe('checkBudgets — synthetic violation', function () {
    test('flags both aggregate metrics when below floor', function () {
        $failures = CheckCoverage::checkBudgets(['functions' => 40.0, 'lines' => 50.0], [], ['functions' => 85.0, 'lines' => 90.0, 'packages' => []]);
        $metrics = array_column($failures, 'metric');
        sort($metrics);
        expect($metrics)->toBe(['functions', 'lines'])
            ->and(array_unique(array_column($failures, 'scope')))->toBe(['All files']);
    });

    test('flags a missing per-package prefix', function () {
        $budgets = ['functions' => 0.0, 'lines' => 0.0, 'packages' => ['src/Missing/' => ['functions' => 90.0, 'lines' => 95.0]]];
        $failures = CheckCoverage::checkBudgets(['functions' => 100.0, 'lines' => 100.0], [], $budgets);
        expect($failures)->toHaveCount(1)
            ->and($failures[0]['scope'])->toBe('src/Missing/');
    });

    test('flags a per-package floor violation', function () {
        $budgets = ['functions' => 0.0, 'lines' => 0.0, 'packages' => ['src/' => ['functions' => 95.0, 'lines' => 98.0]]];
        $rows = [['file' => 'src/a.php', 'functions' => 40.0, 'lines' => 50.0]];
        expect(array_column(CheckCoverage::checkBudgets(['functions' => 100.0, 'lines' => 100.0], $rows, $budgets), 'scope'))->toBe(['src/', 'src/']);
    });
});

describe('CLI integration', function () {
    test('CLI exits 0 with --parse when totals clear the floors', function () {
        $root = TempDir::create('check-coverage-');
        try {
            TempDir::write($root, ['clover.xml' => cloverPass($root), 'budget.json' => json_encode(['functions' => 80, 'lines' => 85, 'packages' => []])]);
            $run = ScriptRunner::run('check-coverage.php', ['--budget', "{$root}/budget.json", '--parse', "{$root}/clover.xml", '--repo-root', $root]);
            expect($run['exitCode'])->toBe(0)
                ->and($run['stderr'])->toContain('Coverage — functions 95.00% (floor 80.00%), lines 97.50% (floor 85.00%)');
        } finally {
            TempDir::remove($root);
        }
    });

    test('CLI exits 1 with --parse when totals drop below floors', function () {
        $root = TempDir::create('check-coverage-');
        try {
            TempDir::write($root, ['clover.xml' => cloverFail($root), 'budget.json' => json_encode(['functions' => 80, 'lines' => 85, 'packages' => []])]);
            $run = ScriptRunner::run('check-coverage.php', ['--budget', "{$root}/budget.json", '--parse', "{$root}/clover.xml"]);
            expect($run['exitCode'])->toBe(1)
                ->and($run['stderr'])->toContain('is below floor');
        } finally {
            TempDir::remove($root);
        }
    });

    test('CLI exits 2 when --parse names a missing file', function () {
        $run = ScriptRunner::run('check-coverage.php', ['--parse', '/nonexistent/clover.xml']);
        expect($run['exitCode'])->toBe(2);
    });
});

describe('writeSummary', function () {
    test('persists the totals as coverage/summary.json', function () {
        $root = TempDir::create('check-coverage-');
        try {
            CheckCoverage::writeSummary("{$root}/coverage", ['functions' => 87.5, 'lines' => 92.25]);
            expect(json_decode((string) file_get_contents("{$root}/coverage/summary.json"), true))->toBe(['functions' => 87.5, 'lines' => 92.25]);
        } finally {
            TempDir::remove($root);
        }
    });
});

describe('co-located budget JSON', function () {
    test('scripts/coverage-budgets.json is well-formed', function () {
        $budgets = CheckCoverage::loadBudgets((string) file_get_contents(CheckCoverage::DEFAULT_BUDGETS_PATH), 'scripts/coverage-budgets.json');
        expect($budgets['functions'])->toBeGreaterThanOrEqual(0)
            ->and($budgets['lines'])->toBeGreaterThanOrEqual(0)
            ->and($budgets['packages'])->toBeArray();
    });
});
