<?php

declare(strict_types=1);

/*
 * Port of src/compare/compatibility.test.ts — scored-basis compatibility
 * (SPEC §3.5, §9, §16.6 — trellis-bd0c): the native index/metric/finding
 * comparison is gated per basis. Advisory-only changes never enter it;
 * scored measurement/scoring changes fail closed; versioned artifact pairs
 * (1.0.0/1.1.0/1.2.0) are explicit about what compares.
 */

use Trellis\Compare\Compare;
use Trellis\Compare\Compatibility;
use Trellis\Support\Json;
use Trellis\Tests\Compare\Fixtures\CompareFixtures as F;

describe('assessScoredBasis advisory-only changes', function () {
    test('adding an optional external analysis preserves an otherwise compatible scored basis', function () {
        $baseline = F::evidenceReport([F::nativeComplexityAnalysis()]);
        $current = F::evidenceReport([F::nativeComplexityAnalysis(), F::jscpdAnalysis()], ['index' => 14]);
        $basis = Compatibility::assessScoredBasis($baseline, $current);
        expect($basis['comparable'])->toBeTrue();
        expect($basis['issues'])->toBe([]);
        // The native comparison itself is untouched by the provider addition.
        $comparison = Compare::compareReports($baseline, $current);
        expect($comparison['score'])->toBe(['baseline' => 10, 'current' => 14, 'delta' => 4]);
        expect(F::provider($comparison['evidence'], 'jscpd')['status'])->toBe('absent-on-baseline');
    });

    test('removing an optional external analysis preserves the scored basis', function () {
        $baseline = F::evidenceReport([F::nativeComplexityAnalysis(), F::jscpdAnalysis()]);
        $current = F::evidenceReport([F::nativeComplexityAnalysis()]);
        expect(Compatibility::assessScoredBasis($baseline, $current)['comparable'])->toBeTrue();
        expect(F::provider(Compare::compareReports($baseline, $current)['evidence'], 'jscpd')['status'])
            ->toBe('absent-on-current');
    });

    test('adding an advisory native analysis and its metrics keeps the scored catalogs comparable', function () {
        $baseline = F::evidenceReport([F::nativeComplexityAnalysis()]);
        $current = F::evidenceReport([
            F::nativeComplexityAnalysis(),
            F::nativeComplexityAnalysis(['id' => 'trellis.wrappers', 'metricIds' => ['wrapper.forwarding'], 'scoring' => 'advisory']),
        ]);
        $basis = Compatibility::assessScoredBasis($baseline, $current);
        expect($basis['comparable'])->toBeTrue();
        expect($basis['issues'])->toBe([]);
        // The advisory metrics appear in the diff with an absent baseline side — never as a refusal.
        $delta = F::delta(Compare::compareReports($baseline, $current)['metrics'], 'wrapper.forwarding');
        expect($delta['baseline'])->toBeNull();
        expect($delta['current'])->toBe(['state' => 'complete', 'value' => 1]);
        expect($delta)->not->toHaveKey('delta');
    });
});

describe('assessScoredBasis scored measurement changes', function () {
    test('a scored analysis recording different measurement semantics fails closed per measurement', function () {
        $baseline = F::evidenceReport([F::nativeComplexityAnalysis()]);
        $current = F::evidenceReport([
            F::nativeComplexityAnalysis(['parser' => ['engine' => 'trellis.php-parser', 'version' => '6.0.0']]),
        ]);
        $basis = Compatibility::assessScoredBasis($baseline, $current);
        expect($basis['comparable'])->toBeFalse();
        expect(array_column($basis['issues'], 'code'))->toBe(['scored-measurement']);
        // No numeric score-regression comparison exists to read (§9 fail-closed).
        $comparison = Compare::compareReports($baseline, $current);
        expect($comparison)->not->toHaveKey('score')
            ->and($comparison)->not->toHaveKey('metrics')
            ->and($comparison)->not->toHaveKey('findings');
        // The evidence dimension carries the explicit parser reason.
        $native = F::provider($comparison['evidence'], 'trellis.complexity');
        expect($native['status'])->toBe('noncomparable');
        expect(array_column($native['reasons'], 'code'))->toBe(['parser-identity']);
    });

    test('a changed declared scored analysis set fails closed on the scoring basis', function () {
        $baseline = F::evidenceReport([F::nativeComplexityAnalysis(), F::jscpdAnalysis()]);
        $current = F::evidenceReport([F::nativeComplexityAnalysis(), F::jscpdAnalysis(['scoring' => 'scored'])]);
        $basis = Compatibility::assessScoredBasis($baseline, $current);
        expect($basis['comparable'])->toBeFalse();
        expect(array_column($basis['issues'], 'code'))->toBe(['scoring-basis']);
        expect($basis['issues'][0]['message'])
            ->toBe("the declared scored analyses differ (trellis.complexity vs jscpd, trellis.complexity): the score's inputs are not the same set");
        expect(Compare::compareReports($baseline, $current))->not->toHaveKey('score');
    });

    test('a changed scored metric catalog still fails closed under the established rule', function () {
        $baseline = F::evidenceReport([F::nativeComplexityAnalysis()]);
        $current = F::evidenceReport([
            F::nativeComplexityAnalysis(['metricIds' => ['complexity.average-cc', 'complexity.max-cc']]),
        ]);
        $basis = Compatibility::assessScoredBasis($baseline, $current);
        expect($basis['comparable'])->toBeFalse();
        expect(array_column($basis['issues'], 'code'))->toBe(['metric-set']);
        expect($basis['issues'][0]['message'])
            ->toBe('the scored metric catalogs differ (1 vs 2 metric ids): the two runs did not measure the same scored metric set');
    });
});

describe('assessScoredBasis versioned artifact pairs', function () {
    test('refuses modern/historical schemas in both directions even with matching analyzer fields', function () {
        $modern = F::evidenceReport([F::nativeComplexityAnalysis()]);
        foreach ([
            F::preProviderReport(),
            F::evidenceReport([F::nativeComplexityAnalysis()], ['schemaVersion' => '1.1.0']),
        ] as $old) {
            foreach ([[$old, $modern], [$modern, $old]] as [$baseline, $current]) {
                $comparison = Compare::compareReports($baseline, $current);
                expect($comparison['compatibility']['comparable'])->toBeFalse();
                expect(array_column($comparison['compatibility']['issues'], 'code'))->toContain('schema-version');
                expect($comparison)->not->toHaveKey('findings');
            }
        }
    });

    test('retains scored-input compatibility checks for historical evidence schemas', function () {
        $baseline = F::evidenceReport([F::nativeComplexityAnalysis()], ['schemaVersion' => '1.1.0']);
        $current = F::evidenceReport(
            [F::nativeComplexityAnalysis(), F::jscpdAnalysis(['scoring' => 'scored'])],
            ['schemaVersion' => '1.1.0'],
        );
        expect(array_column(Compatibility::assessScoredBasis($baseline, $current)['issues'], 'code'))
            ->toContain('scoring-basis');
    });

    test('a 1.0.0 vs 1.1.0 pair compares the scored basis explicitly with a schema-span caveat', function () {
        $baseline = F::preProviderReport();
        $current = F::evidenceReport(
            [F::nativeComplexityAnalysis(), F::jscpdAnalysis()],
            ['index' => 15, 'schemaVersion' => '1.1.0'],
        );
        $basis = Compatibility::assessScoredBasis($baseline, $current);
        expect($basis['comparable'])->toBeTrue();
        expect($basis['issues'])->toBe([]);
        expect(array_column($basis['caveats'], 'code'))->toContain('schema-span');
        $comparison = Compare::compareReports($baseline, $current);
        expect($comparison['score'])->toBe(['baseline' => 10, 'current' => 15, 'delta' => 5]);
        // The pre-provider side's provider evidence reads as unrequested — never a regression.
        $jscpd = F::provider($comparison['evidence'], 'jscpd');
        expect($jscpd['status'])->toBe('absent-on-baseline');
        expect($jscpd['reasons'][0]['message'])->toContain('predates the provider-evidence area');
    });

    test('the reverse span reads the current side as unrequested', function () {
        $baseline = F::evidenceReport([F::nativeComplexityAnalysis(), F::jscpdAnalysis()], ['schemaVersion' => '1.1.0']);
        $current = F::preProviderReport(['complexity.average-cc' => F::completeMetric('complexity.average-cc')]);
        $comparison = Compare::compareReports($baseline, $current);
        expect($comparison['compatibility']['comparable'])->toBeTrue();
        expect(F::provider($comparison['evidence'], 'jscpd')['status'])->toBe('absent-on-current');
    });

    test('old-old pairs compare under the original interpretation with no evidence area', function () {
        $baseline = F::preProviderReport();
        $current = F::preProviderReport(['complexity.average-cc' => F::completeMetric('complexity.average-cc', 2)]);
        $comparison = Compare::compareReports($baseline, $current);
        expect($comparison['compatibility']['comparable'])->toBeTrue();
        expect(array_column($comparison['compatibility']['caveats'], 'code'))->toBe(['configuration-unverifiable']);
        expect($comparison['evidence']['providers'])->toBe([]);
        expect(F::delta($comparison['metrics'], 'complexity.average-cc')['delta'])->toBe(1);
    });

    test('new-new pairs compare both bases per measurement', function () {
        $baseline = F::evidenceReport([F::nativeComplexityAnalysis(), F::jscpdAnalysis()]);
        $current = F::evidenceReport(
            [
                F::nativeComplexityAnalysis(),
                F::jscpdAnalysis(['metrics' => [F::completeMetric('provider.jscpd.pairs', 3)]]),
            ],
            ['index' => 12],
        );
        $comparison = Compare::compareReports($baseline, $current);
        expect($comparison['compatibility']['comparable'])->toBeTrue();
        expect(array_map(
            static fn(array $provider): string => "{$provider['providerId']}:{$provider['status']}",
            $comparison['evidence']['providers'],
        ))->toBe(['jscpd:comparable', 'trellis.complexity:comparable']);
        $jscpd = F::provider($comparison['evidence'], 'jscpd');
        expect(F::delta($jscpd['metrics'], 'provider.jscpd.pairs')['delta'])->toBe(2);
        expect(Json::encode($comparison))->toBe(Json::encode(Compare::compareReports($baseline, $current)));
    });

    test('names an unreadable schema version as a defensive hard refusal with no evidence', function () {
        // Not in upstream's suite: the defensive branch artifact loading normally
        // pre-empts (§16.6) — the pair is refused and no evidence is compared.
        $baseline = F::evidenceReport([F::nativeComplexityAnalysis()]);
        $current = [...$baseline, 'schemaVersion' => '9.9.9'];
        $comparison = Compare::compareReports($baseline, $current);
        expect($comparison['compatibility'])->toBe([
            'comparable' => false,
            'issues' => [[
                'code' => 'schema-version',
                'message' => "a report's schema version is not one this trellis reads (1.2.0 vs 9.9.9): the reports cannot be interpreted under one contract",
            ]],
            'caveats' => [],
        ]);
        expect($comparison['evidence'])->toBe(['providers' => []]);
    });
});
