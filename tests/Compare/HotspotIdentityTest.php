<?php

declare(strict_types=1);

/*
 * Port of src/compare/hotspot-identity.test.ts — scoped hotspot comparison
 * (SPEC §9, docs/hotspot-identity.md): modern hotspots pair only on unique
 * compatible scoped identities; duplicates and ambiguity are never silently
 * paired; historical findings keep the kind+path fallback.
 *
 * As upstream, the controls audit real sources through the audit core
 * (`Audit::auditWorkspace` over a temp `a.php`), with the PHP peers of
 * upstream's TypeScript (conventions §6.2): `function alpha(int $n) {…}` →
 * `function-declaration`, `class A { public function run(int $n) {…} }` →
 * `method` (`instance`) under its `class` scope, an unbound closure passed to
 * `array_map()` → `ambiguous` (`anonymous`). The pure cases build findings
 * directly, as upstream does.
 */

use Trellis\Audit\Audit;
use Trellis\Compare\Compare;
use Trellis\Compare\Diff;
use Trellis\Contract\Finding;
use Trellis\Tests\Compare\Fixtures\CompareFixtures as F;
use Trellis\Tests\Contract\Fixtures\Arr;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->root = TempDir::create('trellis-identity-compare-');
});

afterEach(function () {
    TempDir::remove($this->root);
});

/** Eleven `if` returns: CC 12 for the enclosing function (upstream's `BODY`). */
function hotspotIdentityBody(): string
{
    return implode("\n", array_map(static fn(int $i): string => "if (\$n === {$i}) return {$i};", range(0, 10)));
}

/** `function $name(int $n) {…}` with the CC-12 body. */
function hotspotIdentityFunction(string $name): string
{
    return "function {$name}(int \$n)\n{\n" . hotspotIdentityBody() . "\n}\n";
}

/** `class $name { public function run(int $n) {…} }` with the CC-12 body. */
function hotspotIdentityClass(string $name): string
{
    return "class {$name} { public function run(int \$n) {\n" . hotspotIdentityBody() . "\n} }\n";
}

/**
 * Write `a.php` (`<?php` + `$source`) into `$root` and audit it through the core.
 *
 * @return array<string, mixed>
 */
function hotspotIdentityAudit(string $root, string $source): array
{
    file_put_contents("{$root}/a.php", "<?php\n{$source}");

    return Audit::auditWorkspace($root);
}

/**
 * An identified hotspot in `a.php` (the pure cases' finding builder).
 *
 * @return array<string, mixed>
 */
function hotspotIdentityFinding(string $name = 'alpha', int $line = 1): array
{
    return [
        'kind' => 'complexity.hotspot',
        'path' => 'a.php',
        'range' => ['start' => ['line' => $line], 'end' => ['line' => $line + 15]],
        'summary' => 'CC 12',
        'identity' => [
            'version' => '1.0.0',
            'state' => 'identified',
            'sourceSet' => 'production',
            'scopes' => [],
            'function' => ['kind' => 'function-declaration', 'name' => $name, 'member' => 'none'],
        ],
    ];
}

/** @param list<array<string, mixed>> $list */
function hotspotIdentityCount(array $list): int
{
    return count(array_filter($list, static fn(array $finding): bool => $finding['kind'] === 'complexity.hotspot'));
}

describe('scoped hotspot comparison', function () {
    $controls = [
        'persists shifted alpha/beta' => [
            hotspotIdentityFunction('alpha') . hotspotIdentityFunction('beta'),
            // `// shift` prepended: both functions move one line down.
            "// shift\n" . hotspotIdentityFunction('alpha') . hotspotIdentityFunction('beta'),
            [0, 0, 2],
            1,
        ],
        'reports only added gamma' => [
            hotspotIdentityFunction('alpha') . hotspotIdentityFunction('beta'),
            hotspotIdentityFunction('alpha') . hotspotIdentityFunction('beta') . hotspotIdentityFunction('gamma'),
            [1, 0, 2],
            null,
        ],
        'resolves alpha and introduces replacement beta' => [
            hotspotIdentityFunction('alpha'),
            hotspotIdentityFunction('beta'),
            [1, 1, 0],
            null,
        ],
        'distinguishes B::run from existing A::run' => [
            hotspotIdentityClass('A'),
            hotspotIdentityClass('A') . hotspotIdentityClass('B'),
            [1, 0, 1],
            null,
        ],
    ];
    foreach ($controls as $name => [$before, $after, $counts, $shift]) {
        test($name, function () use ($before, $after, $counts, $shift) {
            $baseline = hotspotIdentityAudit($this->root, $before);
            $current = hotspotIdentityAudit($this->root, $after);
            $comparison = Compare::compareReports($baseline, $current);
            expect($comparison['compatibility']['comparable'])->toBeTrue();
            $findings = $comparison['findings'];
            expect([
                hotspotIdentityCount($findings['new']),
                hotspotIdentityCount($findings['resolved']),
                hotspotIdentityCount(array_column($findings['persistent'], 'current')),
            ])->toBe($counts);
            if ($shift !== null) {
                $hotspots = array_filter(
                    $findings['persistent'],
                    static fn(array $pair): bool => $pair['current']['kind'] === 'complexity.hotspot',
                );
                expect(array_values(array_column($hotspots, 'lineShift')))->toBe([$shift, $shift]);
            }
            expect(Compare::compareReports($baseline, $current))->toBe($comparison);
        });
    }

    test('keeps a CC increase persistent with separate metric deltas', function () {
        $baseline = hotspotIdentityAudit($this->root, hotspotIdentityFunction('alpha'));
        $grown = str_replace(hotspotIdentityBody(), hotspotIdentityBody() . "\nif (\$n > 20) return 21;", hotspotIdentityFunction('alpha'));
        $current = hotspotIdentityAudit($this->root, $grown);
        $comparison = Compare::compareReports($baseline, $current);
        expect($comparison['findings']['new'])->toHaveCount(0);
        expect($comparison['findings']['persistent'])->toHaveCount(1);
        expect(F::delta($comparison['metrics'], 'complexity.cc.max.production')['delta'])->toBe(1);
    });

    test('keeps repeated anonymous callbacks new and resolved even in one-to-one groups', function () {
        $report = hotspotIdentityAudit($this->root, "array_map(function (\$n) {\n" . hotspotIdentityBody() . "\n}, \$values);\n");
        expect($report['findings'][0]['identity'])->toBe(['version' => '1.0.0', 'state' => 'ambiguous', 'reason' => 'anonymous']);
        $findings = Compare::compareReports($report, $report)['findings'];
        expect($findings['persistent'])->toHaveCount(0);
        expect($findings['new'])->toHaveCount(1);
        expect($findings['resolved'])->toHaveCount(1);
    });

    test('preserves every duplicate-key occurrence instead of inheriting one baseline match', function () {
        foreach ([[1, 2], [2, 1], [2, 2], [0, 2]] as [$beforeCount, $afterCount]) {
            $before = array_map(static fn(int $i): array => hotspotIdentityFinding('alpha', $i + 1), $beforeCount === 0 ? [] : range(0, $beforeCount - 1));
            $after = array_map(static fn(int $i): array => hotspotIdentityFinding('alpha', $i + 20), range(0, $afterCount - 1));
            $result = Diff::compareFindings($before, $after);
            expect($result['persistent'])->toHaveCount(0);
            expect($result['new'])->toBe($after);
            expect($result['resolved'])->toBe($before);
        }
    });

    test('retains historical fallback but never pairs mixed or unknown identity provenance', function () {
        $modern = hotspotIdentityFinding();
        $legacy = Arr::omit($modern, 'identity');
        expect(Diff::compareFindings([$legacy], [[...$legacy, 'range' => ['start' => ['line' => 8], 'end' => ['line' => 20]]]])['persistent'][0]['lineShift'])
            ->toBe(7);
        $unknown = $modern;
        $unknown['identity']['version'] = '99.0.0';
        foreach ([[$modern, $legacy], [$legacy, $modern], [$unknown, $unknown]] as [$before, $after]) {
            $result = Diff::compareFindings([$before], [$after]);
            expect($result['persistent'])->toHaveCount(0);
            expect($result['new'])->toHaveCount(1);
            expect($result['resolved'])->toHaveCount(1);
        }
    });

    test('uses structured keys independent of object property order, source location and summary', function () {
        $before = hotspotIdentityFinding('x|y');
        $after = hotspotIdentityFinding('x|y', 20);
        $after['summary'] = 'changed CC';
        $after['identity']['function'] = ['member' => 'none', 'name' => 'x|y', 'kind' => 'function-declaration'];
        expect(Diff::compareFindings([$before], [$after])['persistent'])->toHaveCount(1);
        expect(Diff::compareFindings([$before], [[...$after, 'path' => 'b.php']])['persistent'])->toHaveCount(0);
        $otherSet = $after;
        $otherSet['identity']['sourceSet'] = 'test';
        expect(Diff::compareFindings([$before], [$otherSet])['persistent'])->toHaveCount(0);
        // The modern identities are schema-valid findings.
        expect(Finding::finding()->accepts($after))->toBeTrue();
    });
});
