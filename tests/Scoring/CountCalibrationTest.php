<?php

declare(strict_types=1);

namespace Trellis\Tests\Scoring\CountCalibration;

use Trellis\Scoring\Formula;
use Trellis\Scoring\Sloppiness;

/** Port of src/scoring/count-calibration.test.ts. */

/**
 * Controlled metric profiles, not measured repositories (trellis-831b).
 *
 * @param list<float|int> $counts per dimension, formula order
 * @param list<float|int> $densities per dimension, formula order
 */
function profile(array $counts, array $densities): array
{
    $metrics = [];
    foreach (Formula::SCORING_FORMULA['dimensions'] as $i => $dimension) {
        foreach ($dimension['terms'] as $term) {
            $metrics[] = [
                'id' => $term['metricId'],
                'unit' => 'test',
                'state' => 'complete',
                'value' => (array_key_exists('countScale', $term) ? $counts[$i] : $densities[$i]) ?? 0,
            ];
        }
    }

    return $metrics;
}

/** The normalized count-term values of a score, in dimension order. */
function countTerms(array $score): array
{
    $out = [];
    foreach ($score['dimensions'] as $dimension) {
        foreach ($dimension['terms'] as $term) {
            if (array_key_exists('countScale', $term)) {
                $out[] = $term['normalized'];
            }
        }
    }

    return $out;
}

describe('count calibration', function () {
    test('retains a gradient beyond every former cutoff through large repository counts', function () {
        foreach ([20, 15, 5] as $scale) {
            $previous = 0.0;
            foreach ([1, $scale, 100, 1000, 10_000, 100_000] as $count) {
                $normalized = Formula::normalizeCount($count, $scale);
                expect($normalized)->toBeGreaterThan($previous)
                    ->and($normalized)->toBeLessThan(100);
                $previous = $normalized;
            }
            expect(Formula::normalizeCount(0, $scale))->toBe(0.0)
                ->and(Formula::normalizeCount(-1, $scale))->toBe(0.0);
        }
    });

    test('distinguishes controlled quality profiles at equal sizes across three orders of magnitude', function () {
        foreach ([1, 10, 100] as $kloc) {
            $cleaner = Sloppiness::scoreSloppiness(profile([$kloc, $kloc, 0], [0.01, 0.01, 0]));
            $worse = Sloppiness::scoreSloppiness(profile([20 * $kloc, 15 * $kloc, 5 * $kloc], [0.3, 0.2, 0.1]));
            expect($worse['index'] - $cleaner['index'])->toBeGreaterThan(40);
        }
    });

    test('rewards removing 1300 clone groups even when density remains saturated', function () {
        $before = Sloppiness::scoreSloppiness(profile([263, 1381, 10], [0.3041, 0.2059, 0.0278]));
        $after = Sloppiness::scoreSloppiness(profile([263, 81, 10], [0.3041, 0.2059, 0.0278]));
        expect($before['index'])->toBe(78)
            ->and($after['index'])->toBe(76);
    });

    test('preserves all count contributions under arbitrarily large clean additions', function () {
        $before = Sloppiness::scoreSloppiness(profile([263, 1381, 10], [0.3, 0.2, 0.1]));
        $after = Sloppiness::scoreSloppiness(profile([263, 1381, 10], [0.0003, 0.0002, 0.0001]));
        expect(countTerms($after))->toBe(countTerms($before))
            ->and($after['index'])->toBeGreaterThan(0);
    });
});
