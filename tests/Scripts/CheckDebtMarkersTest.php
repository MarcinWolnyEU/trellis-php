<?php

declare(strict_types=1);

use Trellis\Scripts\CheckDebtMarkers;
use Trellis\Tests\Scripts\Support\ScriptRunner;
use Trellis\Tests\Support\TempDir;

require_once __DIR__ . '/../../scripts/check-debt-markers.php';

const DEBT_PATTERNS = ['\btrellis-[0-9a-f]+\b', '#\d+\b', 'https?://\S+'];

/** @param list<string> $allowlist */
function writeDebtBudget(string $path, array $patterns, array $allowlist = []): void
{
    file_put_contents($path, json_encode(['trackerPatterns' => $patterns, 'allowlist' => $allowlist]));
}

/** Scan a fixture tree's src/ with no default exclusions. */
function scanDebtFixture(string $root, array $allowlist = []): array
{
    writeDebtBudget("{$root}/budget.json", DEBT_PATTERNS, $allowlist);

    return CheckDebtMarkers::scan([
        'repoRoot' => $root,
        'budgetPath' => "{$root}/budget.json",
        'scanRoots' => ['src'],
        'excludePathPrefixes' => [],
        'selfExclude' => [],
    ]);
}

describe('loadBudget', function () {
    test('compiles tracker patterns into case-insensitive regexes', function () {
        $root = TempDir::create('check-debt-markers-');
        try {
            writeDebtBudget("{$root}/b.json", DEBT_PATTERNS);
            $regexes = CheckDebtMarkers::loadBudget("{$root}/b.json")['trackerRegexes'];
            expect($regexes)->toHaveCount(3)
                ->and(preg_match($regexes[0], '// TODO(trellis-abc1): later'))->toBe(1)
                ->and(preg_match($regexes[0], '// TODO(TRELLIS-ABC1): later'))->toBe(1)
                ->and(preg_match($regexes[1], '// TODO #42'))->toBe(1)
                ->and(preg_match($regexes[2], '// TODO https://x.example/'))->toBe(1);
        } finally {
            TempDir::remove($root);
        }
    });

    test('rejects non-array trackerPatterns', function () {
        $root = TempDir::create('check-debt-markers-');
        try {
            file_put_contents("{$root}/b.json", json_encode(['trackerPatterns' => 'nope', 'allowlist' => []]));
            expect(fn() => CheckDebtMarkers::loadBudget("{$root}/b.json"))->toThrow(RuntimeException::class, 'trackerPatterns');
        } finally {
            TempDir::remove($root);
        }
    });

    test('rejects an invalid tracker regex', function () {
        $root = TempDir::create('check-debt-markers-');
        try {
            writeDebtBudget("{$root}/b.json", ['[unclosed']);
            expect(fn() => CheckDebtMarkers::loadBudget("{$root}/b.json"))->toThrow(RuntimeException::class, 'not a valid regex');
        } finally {
            TempDir::remove($root);
        }
    });

    test('rejects malformed allowlist entry', function () {
        $root = TempDir::create('check-debt-markers-');
        try {
            writeDebtBudget("{$root}/b.json", DEBT_PATTERNS, ['bad-no-colon']);
            expect(fn() => CheckDebtMarkers::loadBudget("{$root}/b.json"))->toThrow(RuntimeException::class, 'path:line');
        } finally {
            TempDir::remove($root);
        }
    });
});

describe('scan — synthetic pass', function () {
    test('returns no untracked markers when every marker has a tracker', function () {
        $root = TempDir::create('check-debt-markers-');
        try {
            TempDir::write($root, [
                'src/A.php' => "<?php\n// TODO(trellis-7f2b): later\nconst A = 1;\n",
                'src/B.php' => "<?php\n// FIXME #123 wire this up\nconst B = 2;\n",
                'src/C.php' => "<?php\n// HACK https://example.com/x — temporary\nconst C = 3;\n",
            ]);
            $result = scanDebtFixture($root);
            expect($result['untracked'])->toBe([])
                ->and($result['staleAllowlistEntries'])->toBe([]);
        } finally {
            TempDir::remove($root);
        }
    });

    test('placeholder strings like trellis-XXXX are not flagged as markers', function () {
        $root = TempDir::create('check-debt-markers-');
        try {
            TempDir::write($root, ['src/A.php' => "<?php\n// example placeholder: trellis-XXXX (no real marker)\nconst A = 1;\n"]);
            expect(scanDebtFixture($root)['untracked'])->toBe([]);
        } finally {
            TempDir::remove($root);
        }
    });

    test('non-PHP files are not scanned', function () {
        $root = TempDir::create('check-debt-markers-');
        try {
            TempDir::write($root, ['src/notes.md' => "TODO: write docs\n"]);
            expect(scanDebtFixture($root)['untracked'])->toBe([]);
        } finally {
            TempDir::remove($root);
        }
    });
});

describe('scan — synthetic violation', function () {
    test('flags a bare TODO with no tracker reference', function () {
        $root = TempDir::create('check-debt-markers-');
        try {
            TempDir::write($root, ['src/A.php' => "// TODO: revisit later\n<?php const A = 1;\n"]);
            $untracked = scanDebtFixture($root)['untracked'];
            expect($untracked)->toHaveCount(1)
                ->and($untracked[0])->toMatchArray(['path' => 'src/A.php', 'line' => 1, 'marker' => 'TODO']);
        } finally {
            TempDir::remove($root);
        }
    });

    test('flags FIXME and HACK alongside TODO', function () {
        $root = TempDir::create('check-debt-markers-');
        try {
            TempDir::write($root, ['src/A.php' => "<?php\n// FIXME later\n// HACK so it works\nconst A = 1;\n"]);
            $markers = array_column(scanDebtFixture($root)['untracked'], 'marker');
            sort($markers);
            expect($markers)->toBe(['FIXME', 'HACK']);
        } finally {
            TempDir::remove($root);
        }
    });

    test('a removed upstream tracker prefix (mx-) no longer counts as a tracker', function () {
        $root = TempDir::create('check-debt-markers-');
        try {
            TempDir::write($root, ['src/A.php' => "<?php\n// TODO(mx-5fee96): mulch record\n"]);
            expect(scanDebtFixture($root)['untracked'])->toHaveCount(1);
        } finally {
            TempDir::remove($root);
        }
    });

    test('allowlist silences a known untracked marker', function () {
        $root = TempDir::create('check-debt-markers-');
        try {
            TempDir::write($root, ['src/A.php' => "// TODO: revisit later\n<?php const A = 1;\n"]);
            $result = scanDebtFixture($root, ['src/A.php:1']);
            expect($result['untracked'])->toBe([])
                ->and($result['allowedSilenced'])->toHaveCount(1)
                ->and($result['staleAllowlistEntries'])->toBe([]);
        } finally {
            TempDir::remove($root);
        }
    });

    test('stale allowlist entries are reported', function () {
        $root = TempDir::create('check-debt-markers-');
        try {
            TempDir::write($root, ['src/A.php' => "<?php const A = 1;\n"]);
            expect(scanDebtFixture($root, ['src/A.php:1'])['staleAllowlistEntries'])->toBe(['src/A.php:1']);
        } finally {
            TempDir::remove($root);
        }
    });
});

describe('CLI integration', function () {
    test('CLI exits 0 when every marker carries a tracker', function () {
        $root = TempDir::create('check-debt-markers-');
        try {
            TempDir::write($root, ['src/A.php' => "<?php\n// TODO(trellis-7f2b): later\n"]);
            writeDebtBudget("{$root}/budget.json", DEBT_PATTERNS);
            $run = ScriptRunner::run('check-debt-markers.php', ['--repo-root', $root, '--budget', "{$root}/budget.json", '--root', 'src']);
            expect($run['exitCode'])->toBe(0)
                ->and($run['stdout'])->toContain('Debt-marker guard ok.');
        } finally {
            TempDir::remove($root);
        }
    });

    test('CLI exits 1 on a bare-TODO tree', function () {
        $root = TempDir::create('check-debt-markers-');
        try {
            TempDir::write($root, ['src/A.php' => "<?php\n// TODO: revisit later\n"]);
            writeDebtBudget("{$root}/budget.json", DEBT_PATTERNS);
            $run = ScriptRunner::run('check-debt-markers.php', ['--repo-root', $root, '--budget', "{$root}/budget.json", '--root', 'src']);
            expect($run['exitCode'])->toBe(1)
                ->and($run['stderr'])->toContain('src/A.php:2  TODO');
        } finally {
            TempDir::remove($root);
        }
    });
});

describe('co-located budget JSON', function () {
    test('scripts/debt-markers-budget.json is well-formed', function () {
        $budget = CheckDebtMarkers::loadBudget(CheckDebtMarkers::DEFAULT_BUDGET_PATH);
        expect($budget['trackerRegexes'])->not->toBeEmpty()
            ->and($budget['rawAllowlist'])->toBeArray();
    });

    test('the repo tree carries no untracked debt markers', function () {
        $result = CheckDebtMarkers::scan();
        expect($result['untracked'])->toBe([])
            ->and($result['staleAllowlistEntries'])->toBe([]);
    });
});
