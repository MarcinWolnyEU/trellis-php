<?php

declare(strict_types=1);

use Trellis\Scripts\CheckFileSizes;
use Trellis\Tests\Scripts\Support\ScriptRunner;
use Trellis\Tests\Support\TempDir;

require_once __DIR__ . '/../../scripts/check-file-sizes.php';

/** @param array<string, int> $budgets */
function writeSizeBudget(string $path, int $threshold, array $budgets = []): void
{
    file_put_contents($path, json_encode(['threshold' => $threshold, 'budgets' => (object) $budgets]));
}

/** @param list<string> $roots */
function scanSizeFixture(string $root, int $threshold, array $budgets = [], array $roots = ['src']): array
{
    writeSizeBudget("{$root}/budget.json", $threshold, $budgets);

    return CheckFileSizes::scan(['repoRoot' => $root, 'budgetsPath' => "{$root}/budget.json", 'scanRoots' => $roots, 'excludePathPrefixes' => []]);
}

describe('loadBudgets', function () {
    test('parses a valid budget JSON', function () {
        $root = TempDir::create('check-file-sizes-');
        try {
            writeSizeBudget("{$root}/b.json", 500, ['src/Foo.php' => 700]);
            expect(CheckFileSizes::loadBudgets("{$root}/b.json"))->toBe(['threshold' => 500, 'budgets' => ['src/Foo.php' => 700]]);
        } finally {
            TempDir::remove($root);
        }
    });

    test('rejects non-positive threshold', function () {
        $root = TempDir::create('check-file-sizes-');
        try {
            file_put_contents("{$root}/b.json", json_encode(['threshold' => 0, 'budgets' => new stdClass()]));
            expect(fn() => CheckFileSizes::loadBudgets("{$root}/b.json"))->toThrow(RuntimeException::class, 'threshold');
        } finally {
            TempDir::remove($root);
        }
    });

    test('rejects non-numeric entry', function () {
        $root = TempDir::create('check-file-sizes-');
        try {
            file_put_contents("{$root}/b.json", json_encode(['threshold' => 500, 'budgets' => ['src/A.php' => '200']]));
            expect(fn() => CheckFileSizes::loadBudgets("{$root}/b.json"))->toThrow(RuntimeException::class, 'positive number');
        } finally {
            TempDir::remove($root);
        }
    });
});

describe('scan — synthetic pass', function () {
    test('returns no failures when every file is under threshold', function () {
        $root = TempDir::create('check-file-sizes-');
        try {
            TempDir::write($root, [
                'src/A.php' => str_repeat("line\n", 50),
                'src/Sub/B.php' => str_repeat("line\n", 120),
                'scripts/x.php' => str_repeat("line\n", 80),
            ]);
            expect(scanSizeFixture($root, 500, [], ['src', 'scripts']))->toBe(['failures' => [], 'staleBudgetEntries' => []]);
        } finally {
            TempDir::remove($root);
        }
    });

    test('file with explicit budget passes when within budget', function () {
        $root = TempDir::create('check-file-sizes-');
        try {
            TempDir::write($root, ['src/Big.php' => str_repeat("line\n", 700)]);
            expect(scanSizeFixture($root, 500, ['src/Big.php' => 750])['failures'])->toBe([]);
        } finally {
            TempDir::remove($root);
        }
    });

    test('fixture inputs and non-PHP files are not measured', function () {
        $root = TempDir::create('check-file-sizes-');
        try {
            TempDir::write($root, [
                'src/Fixtures/Huge.php' => str_repeat("line\n", 900),
                'src/__golden__/report.php' => str_repeat("line\n", 900),
                'src/notes.md' => str_repeat("line\n", 900),
            ]);
            expect(scanSizeFixture($root, 500)['failures'])->toBe([]);
        } finally {
            TempDir::remove($root);
        }
    });
});

describe('scan — synthetic violation', function () {
    test('flags a file that exceeds the threshold', function () {
        $root = TempDir::create('check-file-sizes-');
        try {
            TempDir::write($root, ['src/Huge.php' => str_repeat("line\n", 800)]);
            $failures = scanSizeFixture($root, 500)['failures'];
            expect($failures)->toHaveCount(1)
                ->and($failures[0])->toMatchArray(['path' => 'src/Huge.php', 'lines' => 800, 'budget' => 500]);
        } finally {
            TempDir::remove($root);
        }
    });

    test('flags a file that exceeds its frozen budget', function () {
        $root = TempDir::create('check-file-sizes-');
        try {
            TempDir::write($root, ['src/Grandfathered.php' => str_repeat("line\n", 900)]);
            $failures = scanSizeFixture($root, 500, ['src/Grandfathered.php' => 800])['failures'];
            expect($failures)->toHaveCount(1)
                ->and($failures[0])->toMatchArray(['budget' => 800, 'lines' => 900]);
        } finally {
            TempDir::remove($root);
        }
    });

    test('reports stale budget entries that no longer match a file', function () {
        $root = TempDir::create('check-file-sizes-');
        try {
            TempDir::write($root, ['src/Keep.php' => "x\n"]);
            expect(scanSizeFixture($root, 500, ['src/Gone.php' => 700]))->toBe(['failures' => [], 'staleBudgetEntries' => ['src/Gone.php']]);
        } finally {
            TempDir::remove($root);
        }
    });
});

describe('CLI integration', function () {
    test('CLI exits 0 on a synthetic-pass tree', function () {
        $root = TempDir::create('check-file-sizes-');
        try {
            TempDir::write($root, ['src/A.php' => str_repeat("line\n", 100)]);
            writeSizeBudget("{$root}/budget.json", 500);
            $run = ScriptRunner::run('check-file-sizes.php', ['--repo-root', $root, '--budget', "{$root}/budget.json", '--root', 'src']);
            expect($run['exitCode'])->toBe(0);
        } finally {
            TempDir::remove($root);
        }
    });

    test('CLI exits 1 on a synthetic-violation tree', function () {
        $root = TempDir::create('check-file-sizes-');
        try {
            TempDir::write($root, ['src/Huge.php' => str_repeat("line\n", 800)]);
            writeSizeBudget("{$root}/budget.json", 500);
            $run = ScriptRunner::run('check-file-sizes.php', ['--repo-root', $root, '--budget', "{$root}/budget.json", '--root', 'src']);
            expect($run['exitCode'])->toBe(1)
                ->and($run['stderr'])->toContain('src/Huge.php: exceeds default threshold (800 > 500)');
        } finally {
            TempDir::remove($root);
        }
    });

    test('CLI exits 1 on a 2-line no-trailing-newline file against threshold=1', function () {
        $root = TempDir::create('check-file-sizes-');
        try {
            TempDir::write($root, ['src/Bypass.php' => "line1\nline2"]);
            writeSizeBudget("{$root}/budget.json", 1);
            $run = ScriptRunner::run('check-file-sizes.php', ['--repo-root', $root, '--budget', "{$root}/budget.json", '--root', 'src']);
            expect($run['exitCode'])->toBe(1);
        } finally {
            TempDir::remove($root);
        }
    });
});

describe('countLines', function () {
    test('counts logical lines with and without a trailing newline', function (string $content, int $expected) {
        $root = TempDir::create('check-file-sizes-');
        try {
            file_put_contents("{$root}/f.php", $content);
            expect(CheckFileSizes::countLines("{$root}/f.php"))->toBe($expected);
        } finally {
            TempDir::remove($root);
        }
    })->with([
        'empty file' => ['', 0],
        'trailing newline' => ["line1\nline2\n", 2],
        'no trailing newline (newlineCount + 1)' => ["line1\nline2", 2],
        'single line, no newline' => ['just one line', 1],
    ]);

    test('flags a 2-line file without trailing newline against threshold=1', function () {
        $root = TempDir::create('check-file-sizes-');
        try {
            TempDir::write($root, ['src/TwoLinesNoTrailing.php' => "line1\nline2"]);
            $failures = scanSizeFixture($root, 1)['failures'];
            expect($failures)->toHaveCount(1)
                ->and($failures[0])->toMatchArray(['path' => 'src/TwoLinesNoTrailing.php', 'lines' => 2, 'budget' => 1]);
        } finally {
            TempDir::remove($root);
        }
    });
});

describe('co-located budget JSON', function () {
    test('scripts/file-size-budgets.json is well-formed', function () {
        $budgets = CheckFileSizes::loadBudgets(CheckFileSizes::DEFAULT_BUDGETS_PATH);
        expect($budgets['threshold'])->toBeGreaterThan(0)
            ->and($budgets['budgets'])->toBeArray();
    });
});
