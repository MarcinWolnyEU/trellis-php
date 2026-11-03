<?php

declare(strict_types=1);

use Trellis\Scripts\CheckAll;

require_once __DIR__ . '/../../scripts/check-all.php';

/** @return list<string> */
function canonicalOrder(): array
{
    return array_column(CheckAll::CANONICAL_GATES, 'name');
}

describe('check-all', function () {
    test('canonical order: lint first, coverage second-to-last, ci-parity last', function () {
        $order = canonicalOrder();
        expect($order[0])->toBe('lint')
            ->and($order[count($order) - 2])->toBe('check:coverage')
            ->and($order[count($order) - 1])->toBe('check:ci-parity');
    });

    test('analyse replaces upstream typecheck as the static-analysis gate', function () {
        expect(canonicalOrder())->toContain('analyse')->not->toContain('typecheck');
    });

    test('resolveGates includes every core gate even when scripts are missing', function () {
        $core = array_column(array_filter(CheckAll::CANONICAL_GATES, fn(array $g): bool => !$g['conditional']), 'name');
        expect(CheckAll::resolveGates([]))->toBe(array_values($core));
    });

    test('resolveGates includes conditional gates only when defined, preserving order', function () {
        $gates = CheckAll::resolveGates(['gen:docs:check' => 'php scripts/generate-docs.php --check']);
        expect($gates)->toContain('gen:docs:check')
            ->not->toContain('check:bundle-size')
            ->not->toContain('check:security-data')
            ->not->toContain('gen:openapi:check');
        expect(array_search('gen:docs:check', $gates, true))->toBeGreaterThan(array_search('check:debt', $gates, true))
            ->and(array_search('gen:docs:check', $gates, true))->toBeLessThan(array_search('check:coverage', $gates, true));
    });

    test('resolveGates with all conditionals defined yields the full canonical list', function () {
        $gates = CheckAll::resolveGates([
            'check:bundle-size' => 'x', 'check:security-data' => 'x', 'check:security' => 'x', 'check:rector' => 'x',
            'gen:docs:check' => 'x', 'gen:openapi:check' => 'x', 'check:perf' => 'x',
        ]);
        expect($gates)->toBe(canonicalOrder());
    });

    test('the security, Rector and performance gates are conditional and run between the static gates and the tests', function () {
        $conditional = array_column(array_filter(CheckAll::CANONICAL_GATES, fn(array $g): bool => $g['conditional']), 'name');
        $order = canonicalOrder();
        expect($conditional)->toContain('check:security', 'check:rector', 'check:perf');
        foreach (['check:security', 'check:rector', 'check:perf'] as $gate) {
            expect(array_search($gate, $order, true))->toBeGreaterThan(array_search('check:debt', $order, true))
                ->and(array_search($gate, $order, true))->toBeLessThan(array_search('check:coverage', $order, true));
        }
        expect(array_search('check:perf', $order, true))->toBe(array_search('check:coverage', $order, true) - 1);
    });

    test('this repository defines the three gates, so check:all runs them', function () {
        expect(CheckAll::gates())->toContain('check:security', 'check:rector', 'check:perf');
    });

    test('gates() is a canonical-order subsequence ending in check:ci-parity', function () {
        $gates = CheckAll::gates();
        $indices = array_map(fn(string $g): int|false => array_search($g, canonicalOrder(), true), $gates);
        expect($indices)->not->toContain(false);
        $sorted = $indices;
        sort($sorted);
        expect($indices)->toBe($sorted)
            ->and($gates[count($gates) - 1])->toBe('check:ci-parity');
    });

    test('every core gate is defined as a composer script in this repo', function () {
        $scripts = CheckAll::loadScripts();
        foreach (CheckAll::resolveGates([]) as $gate) {
            expect($scripts)->toHaveKey($gate);
        }
    });

    test('loadScripts tolerates a missing composer.json', function () {
        expect(CheckAll::loadScripts('/nonexistent/composer.json'))->toBe([]);
    });

    test('loadScripts normalizes string and array scripts to command lists', function () {
        $root = Trellis\Tests\Support\TempDir::create('check-all-');
        try {
            Trellis\Tests\Support\TempDir::write($root, ['composer.json' => json_encode(['scripts' => [
                'lint' => 'php-cs-fixer check',
                'check:all' => ['Composer\\Config::disableProcessTimeout', '@php scripts/check-all.php'],
            ]])]);
            expect(CheckAll::loadScripts($root . '/composer.json'))->toBe([
                'lint' => ['php-cs-fixer check'],
                'check:all' => ['Composer\\Config::disableProcessTimeout', '@php scripts/check-all.php'],
            ]);
        } finally {
            Trellis\Tests\Support\TempDir::remove($root);
        }
    });

    test('formatGateLine aligns names and renders status marks', function () {
        expect(CheckAll::formatGateLine('ok', 'lint', 1.23, 10))->toBe('✓ lint       (1.2s)')
            ->and(CheckAll::formatGateLine('fail', 'check:dups', 0.05, 10))->toBe('✗ check:dups (0.1s)');
    });

    test('extractFailureSignatures picks Pest failure lines over noise', function () {
        $output = implode("\n", [
            '   PASS  Tests\Scoring\FormulaTest',
            '  ✓ suite → passing test',
            '   FAILED  Tests\Scoring\SloppinessTest > suite → broken test',
            '  Failed asserting that 2 is identical to 1.',
            '  ⨯ suite → other broken test',
            '  Tests:    2 failed, 12 passed',
        ]);
        $sig = CheckAll::extractFailureSignatures($output);
        expect($sig)->toContain('   FAILED  Tests\Scoring\SloppinessTest > suite → broken test')
            ->toContain('  ⨯ suite → other broken test')
            ->not->toContain('  ✓ suite → passing test');
    });

    test('extractFailureSignatures picks PHPStan error lines', function () {
        $output = implode("\n", [
            "src/Foo.php:12:Parameter #1 \$x of method Foo::bar() expects int, string given. [identifier=argument.type]",
            ' [ERROR] Found 1 error',
        ]);
        expect(CheckAll::extractFailureSignatures($output)[0])->toContain('identifier=argument.type');
    });

    test('extractFailureSignatures picks the PHP-CS-Fixer file list', function () {
        $output = implode("\n", ['Loaded config default.', '   1) src\Foo.php', '   2) src\Bar.php', 'Found 2 of 10 files that can be fixed']);
        expect(CheckAll::extractFailureSignatures($output))->toBe(['   1) src\Foo.php', '   2) src\Bar.php']);
    });

    test('extractFailureSignatures picks PHPStan table rows, ignoring ANSI colour codes', function () {
        $output = implode("\n", [
            ' ------ ---------------------------------------',
            '  Line   src/Fleet/Report.php',
            ' ------ ---------------------------------------',
            '  40     Method Report::render() has parameter $report with no value type.',
            "\x1B[37;41m [ERROR] Found 1 error \x1B[39;49m",
        ]);
        expect(CheckAll::extractFailureSignatures($output))->toBe([
            '  40     Method Report::render() has parameter $report with no value type.',
            ' [ERROR] Found 1 error ',
        ]);
    });

    test('extractFailureSignatures keeps ratchet violations but skips passing test names', function () {
        $output = implode("\n", [
            "  \x1B[32;1m✓\x1B[39;22m scan → flags a file that exceeds its frozen budget",
            '  ✓ ratchetVerdict → passes clean, and fails on failures',
            'Coverage — functions 75.15% (floor 83.00%), lines 87.51% (floor 95.00%)',
            'check-coverage: [All files] lines coverage 87.51% is below floor 95.00%. Add tests.',
            '✗ AGENTS.md validation failed:',
            '  [missing-doc] AGENTS.md: AGENTS.md not found',
        ]);
        expect(CheckAll::extractFailureSignatures($output))->toBe([
            'check-coverage: [All files] lines coverage 87.51% is below floor 95.00%. Add tests.',
            '✗ AGENTS.md validation failed:',
            '  [missing-doc] AGENTS.md: AGENTS.md not found',
        ]);
    });

    test('extractFailureSignatures picks the policy lines of a trellis audit', function () {
        $output = implode("\n", [
            '  "schemaVersion": "1.2.0",',
            'trellis: policy failed',
            '  sloppiness index 36 exceeds the configured maximum 35',
            '  metric "import-cycle.groups" is 5 count, over the budgeted max 4',
            '  budgeted metric "erosion.typo" is absent from the report — check the budget configuration',
        ]);
        expect(CheckAll::extractFailureSignatures($output))->toBe([
            '  sloppiness index 36 exceeds the configured maximum 35',
            '  metric "import-cycle.groups" is 5 count, over the budgeted max 4',
            '  budgeted metric "erosion.typo" is absent from the report — check the budget configuration',
        ]);
    });

    test('extractFailureSignatures picks every policy failure message of Policy and PolicyEvidence', function () {
        $messages = [
            'sloppiness index 36 exceeds the configured maximum 35',
            'budgeted metric "erosion.typo" is absent from the report — check the budget configuration',
            'budgeted metric "duplication.ratio" is unknown and carries no value to compare against max 0.05',
            'metric "import-cycle.groups" is 5 count, over the budgeted max 4',
            'budgeted metric "phpstan.errors" is not emitted by the complete "phpstan" analysis — check the budget configuration',
            'budgeted metric "acme.score" names no supported provider analysis — supported: phpstan, psalm',
            'budgeted metric "phpstan.errors" has no value: the "phpstan" analysis is unavailable — a required analysis\'s budget fails closed',
        ];
        $lines = array_map(fn(string $message): string => "  {$message}", $messages);
        expect(CheckAll::extractFailureSignatures(implode("\n", ['trellis: policy failed', ...$lines, 'done'])))->toBe($lines);
    });

    test('extractFailureSignatures picks composer audit, Rector and corpus budget failures', function () {
        $audit = "Found 14 security vulnerability advisories affecting 1 package:\n+---------+\n| Package | guzzlehttp/guzzle |";
        $abandoned = "No security vulnerability advisories found.\nFound 1 abandoned package:\n+---------+";
        $rector = "1) src/Config/Load.php:88\n\n    ---------- begin diff ----------\n [OK] 22 files would have been changed (dry-run) by Rector";
        $perf = '| trellis-php-self | 335 | 36506 | 36 | false | 19230 | 622 | median 19230ms exceeds budget 10000ms |';
        expect(CheckAll::extractFailureSignatures($audit))->toBe(['Found 14 security vulnerability advisories affecting 1 package:'])
            ->and(CheckAll::extractFailureSignatures($abandoned))->toBe(['Found 1 abandoned package:'])
            ->and(CheckAll::extractFailureSignatures($rector))->toBe(['1) src/Config/Load.php:88'])
            ->and(CheckAll::extractFailureSignatures($perf))->toBe([$perf]);
    });

    test('extractFailureSignatures falls back to the output tail', function () {
        $sig = CheckAll::extractFailureSignatures(implode("\n", ['line one', '', 'line two', 'budget exceeded somehow']));
        expect($sig)->not->toBeEmpty()->not->toContain('');
    });

    test('composerCommand runs the launching Composer phar under this PHP when known', function () {
        $previous = getenv('COMPOSER_BINARY');
        try {
            putenv('COMPOSER_BINARY=' . __FILE__);
            expect(CheckAll::composerCommand('lint'))->toBe([PHP_BINARY, __FILE__, 'run-script', '--no-interaction', 'lint']);
            putenv('COMPOSER_BINARY');
            expect(CheckAll::composerCommand('lint'))->toBe('composer run-script --no-interaction ' . escapeshellarg('lint'));
        } finally {
            putenv($previous === false ? 'COMPOSER_BINARY' : 'COMPOSER_BINARY=' . $previous);
        }
    });
});
