<?php

declare(strict_types=1);

/*
 * Port of src/compare/compare.test.ts — compareReports, compareFindings and
 * compareMetrics over minimal pre-provider reports (SPEC §9).
 */

use Trellis\Compare\Compare;
use Trellis\Compare\Diff;
use Trellis\Support\Json;
use Trellis\Tests\Compare\Fixtures\CompareFixtures as F;
use Trellis\Tests\Compare\Fixtures\LegacyReports as L;

describe('compareReports', function () {
    test('computes score, metric, and finding deltas for compatible reports', function () {
        $baseline = L::compareBaseReport();
        $current = L::compareBaseReport();
        $current['score']['index'] = 27;
        $current['metrics']['duplication.density']['value'] = 0.05;
        $current['findings'] = [
            L::finding('complexity.hotspot', 'src/A.php', 10),
            L::finding('import-cycle', 'src/CycA.php', 1),
        ];
        $comparison = Compare::compareReports($baseline, $current);
        expect($comparison['compatibility'])->toBe([
            'comparable' => true,
            'issues' => [],
            'caveats' => [[
                'code' => 'configuration-unverifiable',
                'message' => 'audit configurations were not supplied: configuration compatibility could not be verified',
            ]],
        ]);
        expect($comparison['score'])->toBe(['baseline' => 20, 'current' => 27, 'delta' => 7]);
        expect(array_column($comparison['findings']['new'], 'kind'))->toBe(['import-cycle']);
        expect($comparison['findings']['persistent'])->toHaveCount(1);
        $deltas = $comparison['metrics'];
        expect(F::delta($deltas, 'duplication.density')['delta'])->toEqualWithDelta(0.02, 1e-9);
        expect(F::delta($deltas, 'import-cycle.groups')['delta'])->toBe(0);
    });

    test('refuses version mismatches explicitly and computes no deltas', function () {
        foreach ([
            ['schemaVersion', 'schema-version'],
            ['analyzerVersion', 'analyzer-version'],
            ['scoringVersion', 'scoring-version'],
        ] as [$key, $code]) {
            $baseline = L::compareBaseReport();
            $current = [...L::compareBaseReport(), $key => '9.9.9'];
            $comparison = Compare::compareReports($baseline, $current);
            expect($comparison['compatibility']['comparable'])->toBeFalse();
            expect(array_column($comparison['compatibility']['issues'], 'code'))->toBe([$code]);
            expect($comparison)->not->toHaveKey('score')
                ->and($comparison)->not->toHaveKey('metrics')
                ->and($comparison)->not->toHaveKey('findings');
        }
    });

    test('refuses reports whose metric catalogs differ', function () {
        $baseline = L::compareBaseReport();
        $current = L::compareBaseReport();
        unset($current['metrics']['import-cycle.groups']);
        $current['score']['contributions'] = array_values(array_filter(
            $current['score']['contributions'],
            static fn(array $c): bool => $c['dimension'] !== 'import-cycle',
        ));
        $comparison = Compare::compareReports($baseline, $current);
        expect($comparison['compatibility']['comparable'])->toBeFalse();
        expect(array_column($comparison['compatibility']['issues'], 'code'))->toContain('metric-set');
    });

    test('treats changed exclusions as a configuration incompatibility when configs are supplied', function () {
        $comparison = Compare::compareReports(L::compareBaseReport(), L::compareBaseReport(), [
            'baselineConfig' => L::config(),
            'currentConfig' => L::config(['exclude' => ['src/generated/**']]),
        ]);
        expect($comparison['compatibility']['comparable'])->toBeFalse();
        expect(array_column($comparison['compatibility']['issues'], 'code'))->toContain('configuration');
    });

    test('treats changed classification as a configuration incompatibility', function () {
        $comparison = Compare::compareReports(L::compareBaseReport(), L::compareBaseReport(), [
            'baselineConfig' => L::config(),
            'currentConfig' => L::config(['classify' => ['scripts/**' => 'test']]),
        ]);
        expect(array_column($comparison['compatibility']['issues'], 'code'))->toContain('configuration');
    });

    test('accepts equivalent configurations supplied in different exclusion order', function () {
        $comparison = Compare::compareReports(L::compareBaseReport(), L::compareBaseReport(), [
            'baselineConfig' => L::config(['exclude' => ['b/**', 'a/**']]),
            'currentConfig' => L::config(['exclude' => ['a/**', 'b/**']]),
        ]);
        expect($comparison['compatibility']['comparable'])->toBeTrue();
        expect($comparison['compatibility']['caveats'])->toBe([]);
    });

    test('flags changed source scope as an explicit caveat, not a refusal', function () {
        $baseline = L::compareBaseReport();
        $current = L::compareBaseReport();
        $current['sourceCoverage'] = [
            ...$current['sourceCoverage'],
            'production' => ['files' => 12, 'sloc' => 560],
            'excluded' => ['files' => 3],
        ];
        $comparison = Compare::compareReports($baseline, $current);
        expect($comparison['compatibility']['comparable'])->toBeTrue();
        expect(array_column($comparison['compatibility']['caveats'], 'code'))->toContain('source-scope-changed');
        expect($comparison)->toHaveKey('score');
    });

    test('compares incomplete reports by state, without inventing values', function () {
        $baseline = L::compareBaseReport();
        $current = L::compareBaseReport();
        $current['completeness'] = 'incomplete';
        $current['score']['partial'] = true;
        $current['metrics']['import-cycle.groups'] = [
            'id' => 'import-cycle.groups',
            'state' => 'incomplete',
            'unit' => 'count',
            'reason' => '12 references unresolved without vendor/',
        ];
        $comparison = Compare::compareReports($baseline, $current);
        expect($comparison['compatibility']['comparable'])->toBeTrue();
        $delta = F::delta($comparison['metrics'], 'import-cycle.groups');
        expect($delta['baseline'])->toBe(['state' => 'complete', 'value' => 1]);
        expect($delta['current'])->toBe(['state' => 'incomplete']);
        expect($delta)->not->toHaveKey('delta');
    });

    test('produces byte-identical results on repeated comparison', function () {
        $baseline = L::compareBaseReport();
        $current = L::compareBaseReport();
        $current['score']['index'] = 24;
        $current['findings'] = [L::finding('import-cycle', 'src/CycA.php', 1)];
        $first = Compare::compareReports($baseline, $current);
        $second = Compare::compareReports($baseline, $current);
        expect(Json::encode($second))->toBe(Json::encode($first));
    });
});

describe('compareFindings', function () {
    test('classifies new, resolved, and persistent findings', function () {
        $result = Diff::compareFindings(
            [L::finding('complexity.hotspot', 'src/A.php', 10), L::finding('import-cycle', 'src/Old.php', 1)],
            [L::finding('complexity.hotspot', 'src/A.php', 10), L::finding('import-cycle', 'src/New.php', 1)],
        );
        expect($result['persistent'])->toHaveCount(1);
        expect(array_column($result['resolved'], 'path'))->toBe(['src/Old.php']);
        expect(array_column($result['new'], 'path'))->toBe(['src/New.php']);
    });

    test('tolerates line shifts within a kind+path pair and records the shift', function () {
        $result = Diff::compareFindings(
            [L::finding('complexity.hotspot', 'src/A.php', 10)],
            [L::finding('complexity.hotspot', 'src/A.php', 42)],
        );
        expect($result['persistent'])->toHaveCount(1);
        expect($result['persistent'][0]['lineShift'])->toBe(32);
        expect($result['new'])->toBe([]);
        expect($result['resolved'])->toBe([]);
    });

    test('reports ambiguous same-file groups as resolved + new pairs, never silently paired', function () {
        $result = Diff::compareFindings(
            [L::finding('complexity.hotspot', 'src/A.php', 10), L::finding('complexity.hotspot', 'src/A.php', 60)],
            [L::finding('complexity.hotspot', 'src/A.php', 12), L::finding('complexity.hotspot', 'src/A.php', 64)],
        );
        expect($result['persistent'])->toBe([]);
        expect($result['resolved'])->toHaveCount(2);
        expect($result['new'])->toHaveCount(2);
    });

    test('reports a 1:2 group as one resolved and two new findings', function () {
        $result = Diff::compareFindings(
            [L::finding('import-cycle', 'src/A.php', 1)],
            [L::finding('import-cycle', 'src/A.php', 1), L::finding('import-cycle', 'src/A.php', 20)],
        );
        expect($result['persistent'])->toBe([]);
        expect($result['resolved'])->toHaveCount(1);
        expect($result['new'])->toHaveCount(2);
    });

    test('orders output deterministically by kind, path, and line', function () {
        $result = Diff::compareFindings([], [
            L::finding('import-cycle', 'src/B.php', 5),
            L::finding('complexity.hotspot', 'src/Z.php', 3),
            L::finding('import-cycle', 'src/A.php', 9),
        ]);
        expect(array_map(static fn(array $f): string => "{$f['kind']}:{$f['path']}", $result['new']))->toBe([
            'complexity.hotspot:src/Z.php',
            'import-cycle:src/A.php',
            'import-cycle:src/B.php',
        ]);
    });
});

describe('compareMetrics', function () {
    test('reports a null side for a metric absent from one report', function () {
        $baseline = L::compareBaseReport();
        $current = L::compareBaseReport();
        unset($current['metrics']['import-cycle.groups']);
        $delta = F::delta(Diff::compareMetrics($baseline, $current), 'import-cycle.groups');
        expect($delta['current'])->toBeNull();
        expect($delta['baseline'])->toBe(['state' => 'complete', 'value' => 1]);
        expect($delta)->not->toHaveKey('delta');
    });
});
