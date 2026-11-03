<?php

declare(strict_types=1);

use Trellis\Scoring\Formula;

/** Port of src/scoring/formula.test.ts. */
describe('SCORING_FORMULA', function () {
    test('is pinned to the contract scoring version and labelled provisional', function () {
        expect(Formula::SCORING_FORMULA['version'])->toBe(Formula::SCORING_VERSION)
            ->and(Formula::SCORING_FORMULA['version'])->toBe('0.2.0-provisional')
            ->and(Formula::SCORING_FORMULA['provisional'])->toBeTrue();
        // The Contract package owns SCORING_VERSION upstream; once it lands the two must agree.
        if (defined('Trellis\Contract\Version::SCORING_VERSION')) {
            expect(Formula::SCORING_VERSION)->toBe(constant('Trellis\Contract\Version::SCORING_VERSION'));
        }
    });

    test('matches the documented §7.1 constants exactly (recalibration bumps the version)', function () {
        expect(Formula::SCORING_FORMULA['dimensions'])->toBe([
            [
                'dimension' => 'complexity-erosion',
                'weight' => 0.5,
                'terms' => [
                    ['metricId' => 'erosion.eroded-count.production', 'countScale' => 20, 'share' => 0.5],
                    ['metricId' => 'erosion.eroded-share.production', 'saturatesAt' => 0.25, 'share' => 0.5],
                ],
            ],
            [
                'dimension' => 'duplication',
                'weight' => 0.3,
                'terms' => [
                    ['metricId' => 'duplication.density.production', 'saturatesAt' => 0.15, 'share' => 0.5],
                    ['metricId' => 'duplication.groups.production', 'countScale' => 15, 'share' => 0.5],
                ],
            ],
            [
                'dimension' => 'import-cycle',
                'weight' => 0.2,
                'terms' => [
                    ['metricId' => 'import-cycle.density', 'saturatesAt' => 0.1, 'share' => 0.5],
                    ['metricId' => 'import-cycle.groups', 'countScale' => 5, 'share' => 0.5],
                ],
            ],
        ]);
    });

    test('dimension weights sum to 1 and term shares sum to 1 per dimension', function () {
        $totalWeight = array_sum(array_column(Formula::SCORING_FORMULA['dimensions'], 'weight'));
        expect($totalWeight)->toEqualWithDelta(1, 5e-13);
        foreach (Formula::SCORING_FORMULA['dimensions'] as $dimension) {
            expect(array_sum(array_column($dimension['terms'], 'share')))->toEqualWithDelta(1, 5e-13);
            foreach ($dimension['terms'] as $term) {
                expect(array_key_exists('countScale', $term) ? $term['countScale'] : $term['saturatesAt'])
                    ->toBeGreaterThan(0);
            }
        }
    });

    test('term metric ids are unique across the formula', function () {
        $ids = [];
        foreach (Formula::SCORING_FORMULA['dimensions'] as $dimension) {
            foreach ($dimension['terms'] as $term) {
                $ids[] = $term['metricId'];
            }
        }
        expect(array_unique($ids))->toHaveCount(count($ids));
    });
});

describe('clamp01 / normalizeTerm', function () {
    test('clamps to the unit interval', function () {
        expect(Formula::clamp01(-0.5))->toBe(0.0)
            ->and(Formula::clamp01(0))->toBe(0.0)
            ->and(Formula::clamp01(0.25))->toBe(0.25)
            ->and(Formula::clamp01(1))->toBe(1.0)
            ->and(Formula::clamp01(7))->toBe(1.0);
    });

    test('normalizes linearly up to saturation and clamps beyond (bounds)', function () {
        expect(Formula::normalizeTerm(0, 0.25))->toBe(0.0)
            ->and(Formula::normalizeTerm(0.125, 0.25))->toBe(50.0)
            ->and(Formula::normalizeTerm(0.25, 0.25))->toBe(100.0)
            ->and(Formula::normalizeTerm(0.9, 0.25))->toBe(100.0)
            ->and(Formula::normalizeTerm(-3, 0.25))->toBe(0.0);
    });

    test('is non-decreasing in the raw value (lower-is-better monotonicity)', function () {
        $ladder = [0, 0.01, 0.1, 0.249, 0.25, 0.4, 10];
        $normalized = array_map(static fn(float|int $value): float => Formula::normalizeTerm($value, 0.25), $ladder);
        foreach ($normalized as $index => $value) {
            if ($index > 0) {
                expect($value)->toBeGreaterThanOrEqual($normalized[$index - 1]);
            }
        }
    });
});

describe('roundHalfUp', function () {
    test('rounds halves up — stable across runs and platforms', function () {
        expect(Formula::roundHalfUp(0))->toBe(0)
            ->and(Formula::roundHalfUp(0.4))->toBe(0)
            ->and(Formula::roundHalfUp(0.5))->toBe(1)
            ->and(Formula::roundHalfUp(12.5))->toBe(13)
            ->and(Formula::roundHalfUp(36.25))->toBe(36)
            ->and(Formula::roundHalfUp(99.5))->toBe(100);
    });
});

describe('apportionPoints', function () {
    test('apportioned integers sum exactly to the rounded total', function () {
        $parts = [
            ['key' => 'a', 'exact' => 18.75],
            ['key' => 'b', 'exact' => 7.5],
            ['key' => 'c', 'exact' => 15],
        ];
        $result = Formula::apportionPoints(41.25, $parts);
        expect(array_sum($result))->toBe(41)
            ->and($result['a'])->toBe(19) // largest fraction (0.75) wins the remainder
            ->and($result['b'])->toBe(7)
            ->and($result['c'])->toBe(15);
    });

    test('ties on fractional parts break by key ascending, independent of input order', function () {
        $parts = [
            ['key' => 'zeta', 'exact' => 1.5],
            ['key' => 'alpha', 'exact' => 2.5],
        ];
        $forward = Formula::apportionPoints(4, $parts);
        $reversed = Formula::apportionPoints(4, array_reverse($parts));
        expect($forward['alpha'])->toBe(3)
            ->and($forward['zeta'])->toBe(1);
        $sorted = $forward;
        ksort($sorted, SORT_STRING);
        expect($reversed)->toBe($sorted);
    });

    test('a zero total apportions to all zeros', function () {
        $result = Formula::apportionPoints(0, [
            ['key' => 'a', 'exact' => 0],
            ['key' => 'b', 'exact' => 0],
        ]);
        expect(array_values($result))->toBe([0, 0]);
    });
});
