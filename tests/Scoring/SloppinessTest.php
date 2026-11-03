<?php

declare(strict_types=1);

namespace Trellis\Tests\Scoring;

use InvalidArgumentException;
use Trellis\Contract\Config;
use Trellis\Contract\Report;
use Trellis\Scoring\Formula;
use Trellis\Scoring\Sloppiness;

/** Port of src/scoring/sloppiness.test.ts. */

/** A complete metric (or any state) with minimal ceremony. */
function metric(string $id, float|int $value, string $state = 'complete'): array
{
    return ['id' => $id, 'unit' => 'test', 'state' => $state] + ($state === 'complete' ? ['value' => $value] : []);
}

/** An incomplete metric with the mandated reason (SPEC §3.3). */
function incomplete(string $id, float|int|null $value = null): array
{
    return ['id' => $id, 'unit' => 'test', 'state' => 'incomplete', 'reason' => 'test-induced partial analysis']
        + ($value === null ? [] : ['value' => $value]);
}

/** The formula's required metric ids, in formula order. */
function requiredIds(): array
{
    $ids = [];
    foreach (Formula::SCORING_FORMULA['dimensions'] as $dimension) {
        foreach ($dimension['terms'] as $term) {
            $ids[] = $term['metricId'];
        }
    }

    return $ids;
}

/** The six required production metrics, complete, with the given values (default 0). */
function productionMetrics(array $values = []): array
{
    return array_map(static fn(string $id): array => metric($id, $values[$id] ?? 0), requiredIds());
}

/** The §7.1 fixture: density terms are binary-exact; count terms use bounded logs. */
function goldenMetrics(): array
{
    return productionMetrics([
        'erosion.eroded-share.production' => 0.125, // → 50
        'erosion.eroded-count.production' => 5, //     → 18.243447
        'duplication.density.production' => 0.075, //  → 50
        'duplication.groups.production' => 0, //       → 0
        'import-cycle.density' => 0.05, //             → 50
        'import-cycle.groups' => 5, //                 → 40.938389
    ]);
}

/** Drop the metric with `$id` from a metric list. */
function without(array $metrics, string $id): array
{
    return array_values(array_filter($metrics, static fn(array $m): bool => $m['id'] !== $id));
}

/** Find a dimension score by id. */
function dimension(array $result, string $id): ?array
{
    foreach ($result['dimensions'] as $dimension) {
        if ($dimension['dimension'] === $id) {
            return $dimension;
        }
    }

    return null;
}

/** Upstream `scoreSchema.safeParse(score).success` (src/contract/report.ts). */
function isValidScore(mixed $score): bool
{
    return Report::score()->safeParse($score)->success;
}

describe('scoreSloppiness — bounds, rounding, and contribution totals', function () {
    test('a clean repo scores 0 even with sloppy test code (test never offsets production)', function () {
        $result = Sloppiness::scoreSloppiness([
            ...productionMetrics(),
            metric('erosion.eroded-share.test', 0.9),
            metric('duplication.density.test', 0.5),
        ]);
        expect($result['index'])->toBe(0)
            ->and($result['partial'])->toBeFalse()
            ->and($result['direction'])->toBe('lower-is-better')
            ->and($result['provisional'])->toBeTrue()
            ->and(array_column($result['dimensions'], 'points'))->toBe([0, 0, 0]);
    });

    test('retains count headroom when all density terms saturate', function () {
        $result = Sloppiness::scoreSloppiness(productionMetrics([
            'erosion.eroded-share.production' => 0.9,
            'erosion.eroded-count.production' => 50,
            'duplication.density.production' => 0.5,
            'duplication.groups.production' => 40,
            'import-cycle.density' => 0.4,
            'import-cycle.groups' => 9,
        ]));
        expect($result['index'])->toBe(77)
            ->and(array_column($result['score']['contributions'], 'points'))->toBe([39, 23, 15]);
    });

    test('golden fixture: index, rounding, and apportioned contributions match §7.1 arithmetic', function () {
        $result = Sloppiness::scoreSloppiness(goldenMetrics());
        // Bounded-log counts: complexity ≈17.060862, duplication 7.5, cycles ≈9.093839.
        expect($result['index'])->toBe(34)
            ->and(array_map(
                static fn(array $c): array => [$c['dimension'], $c['points'], is_array($c['metricIds'])],
                $result['score']['contributions'],
            ))->toBe([
                ['complexity-erosion', 17, true],
                ['duplication', 8, true],
                ['import-cycle', 9, true],
            ]);
        $complexity = $result['dimensions'][0];
        expect($complexity['normalized'])->toEqualWithDelta(34.121724, 0.5e-5)
            ->and($complexity['exactPoints'])->toEqualWithDelta(17.060862, 0.5e-5);
    });

    test('contribution points always sum exactly to the index', function () {
        $fixtures = [
            productionMetrics(),
            goldenMetrics(),
            productionMetrics(['duplication.groups.production' => 1]),
            productionMetrics(['erosion.eroded-share.production' => 0.013, 'import-cycle.groups' => 2]),
        ];
        foreach ($fixtures as $fixture) {
            $result = Sloppiness::scoreSloppiness($fixture);
            expect(array_sum(array_column($result['score']['contributions'], 'points')))->toBe($result['index'])
                ->and($result['index'])->toBeGreaterThanOrEqual(0)
                ->and($result['index'])->toBeLessThanOrEqual(100);
        }
    });

    test('the index never decreases when any single raw metric worsens (monotonicity)', function () {
        $ladder = [0, 0.01, 0.4, 2.5, 1000];
        foreach (requiredIds() as $id) {
            $indexes = array_map(
                static fn(float|int $value): int => Sloppiness::scoreSloppiness(productionMetrics([$id => $value]))['index'],
                $ladder,
            );
            foreach ($indexes as $position => $index) {
                if ($position > 0) {
                    expect($index)->toBeGreaterThanOrEqual($indexes[$position - 1]);
                }
            }
        }
    });

    test('input order does not affect the result (determinism)', function () {
        $metrics = goldenMetrics();
        expect(Sloppiness::scoreSloppiness(array_reverse($metrics)))->toBe(Sloppiness::scoreSloppiness($metrics))
            ->and(Sloppiness::scoreSloppiness($metrics))->toBe(Sloppiness::scoreSloppiness($metrics));
    });

    test('duplicate metric ids are a caller error, never silently merged', function () {
        $metrics = [...goldenMetrics(), metric('import-cycle.groups', 5)];
        expect(fn() => Sloppiness::scoreSloppiness($metrics))
            ->toThrow(InvalidArgumentException::class, 'duplicate metric id');
    });
});

describe('scoreSloppiness — missing-analysis policy', function () {
    test('an incomplete required metric degrades its dimension to full weight, never zero debt', function () {
        $result = Sloppiness::scoreSloppiness([
            ...without(productionMetrics(), 'duplication.density.production'),
            incomplete('duplication.density.production'),
        ]);
        $duplication = dimension($result, 'duplication');
        expect($duplication['state'])->toBe('degraded')
            ->and($duplication['normalized'])->toBe(100.0)
            ->and($duplication['points'])->toBe(30) // full 0.3 weight
            ->and($result['index'])->toBe(30)
            ->and($result['partial'])->toBeTrue()
            ->and($result['score']['partial'])->toBeTrue()
            ->and($duplication['explanation'])->toMatch('/never treated as zero debt/');
    });

    test('an incomplete metric with a partial value still degrades the whole dimension', function () {
        $result = Sloppiness::scoreSloppiness([
            ...without(productionMetrics(), 'erosion.eroded-share.production'),
            incomplete('erosion.eroded-share.production', 0.01),
        ]);
        expect($result['dimensions'][0]['normalized'])->toBe(100.0)
            ->and($result['index'])->toBe(50) // full 0.5 weight of complexity-erosion
            ->and($result['partial'])->toBeTrue();
    });

    test('absent required metrics are missing: worst case, flagged, and listed', function () {
        $result = Sloppiness::scoreSloppiness(array_values(array_filter(
            productionMetrics(),
            static fn(array $m): bool => !str_starts_with($m['id'], 'import-cycle.'),
        )));
        expect($result['missing'])->toBe(['import-cycle.density', 'import-cycle.groups'])
            ->and($result['index'])->toBe(20) // full 0.2 weight
            ->and($result['partial'])->toBeTrue()
            ->and(dimension($result, 'import-cycle')['metricIds'])->toBe([])
            ->and(isValidScore($result['score']))->toBeTrue();
    });

    test('an incomplete test-set metric flags partial without distorting the production index', function () {
        $result = Sloppiness::scoreSloppiness([...productionMetrics(), incomplete('complexity.cc.p90.test')]);
        expect($result['index'])->toBe(0)
            ->and($result['partial'])->toBeTrue();
    });

    test('a not-applicable ratio with complete zero counts is an empty scope, not missing', function () {
        $result = Sloppiness::scoreSloppiness([
            ...without(productionMetrics(), 'duplication.density.production'),
            ['id' => 'duplication.density.production', 'unit' => 'ratio', 'state' => 'not-applicable'],
        ]);
        $duplication = dimension($result, 'duplication');
        expect($duplication['state'])->toBe('scored')
            ->and($duplication['normalized'])->toBe(0.0)
            ->and($result['index'])->toBe(0)
            ->and($result['partial'])->toBeFalse();
    });
});

describe('scoreSloppiness — counts and densities are both retained', function () {
    test('large clean additions dilute the density term but never the hotspot-count term', function () {
        $before = Sloppiness::scoreSloppiness(productionMetrics([
            'erosion.eroded-share.production' => 0.2,
            'erosion.eroded-count.production' => 10,
        ]));
        $after = Sloppiness::scoreSloppiness(productionMetrics([
            'erosion.eroded-share.production' => 0.02, // diluted by clean mass
            'erosion.eroded-count.production' => 10, // the same hotspots persist
        ]));
        $countTerm = static function (array $result): array {
            foreach ($result['dimensions'][0]['terms'] as $term) {
                if ($term['metricId'] === 'erosion.eroded-count.production') {
                    return $term;
                }
            }

            return [];
        };
        expect($countTerm($before)['normalized'])->toEqualWithDelta(28.849176, 0.5e-5)
            ->and($countTerm($after)['normalized'])->toBe($countTerm($before)['normalized']) // counts are not diluted
            ->and($after['index'])->toBeLessThan($before['index']) // only the density term moved
            ->and($after['index'])->toBeGreaterThan(0) // and the count term still weighs in
            // Both the count and the density metric remain traceable on the contribution.
            ->and($after['dimensions'][0]['metricIds'])->toBe([
                'erosion.eroded-count.production',
                'erosion.eroded-share.production',
            ])
            ->and($after['dimensions'][0]['explanation'])
            ->toContain('erosion.eroded-count.production bounded-log(10, scale=20)');
    });
});

describe('scoreSloppiness — policy independence and traceability', function () {
    test('audit configuration cannot carry scoring weights; budgets parse without touching the formula', function () {
        expect(Config::auditConfig()->safeParse(['scoring' => ['weights' => []]])->success)->toBeFalse()
            ->and(Config::auditConfig()->safeParse([
                'policy' => ['budgets' => ['duplication.density.production' => ['max' => 0.05]]],
            ])->success)->toBeTrue();
        // Scoring has no configuration input at all: same metrics ⇒ same score.
        expect(Sloppiness::scoreSloppiness(goldenMetrics())['score'])
            ->toBe(Sloppiness::scoreSloppiness(goldenMetrics())['score']);
    });

    test('the formula consumes summed repo values, never averaged per-package ratios', function () {
        $summed = metric('erosion.eroded-share.production', 0.05) + [
            'numerator' => 10,
            'denominator' => 200,
            'detail' => ['packages' => [['erodedShare' => 0.3], ['erodedShare' => 0.002]]],
        ];
        $result = Sloppiness::scoreSloppiness([...without(productionMetrics(), $summed['id']), $summed]);
        $shareTerm = null;
        foreach ($result['dimensions'][0]['terms'] as $term) {
            if ($term['metricId'] === $summed['id']) {
                $shareTerm = $term;
            }
        }
        expect($shareTerm['normalized'])->toBe(20.0); // 0.05/0.25×100, not the 0.151 average
    });

    test('every contribution traces to present raw metrics and explains its terms', function () {
        $metrics = goldenMetrics();
        $result = Sloppiness::scoreSloppiness($metrics);
        $ids = array_column($metrics, 'id');
        foreach ($result['score']['contributions'] as $contribution) {
            foreach ($contribution['metricIds'] as $id) {
                expect($ids)->toContain($id);
            }
        }
        foreach ($result['dimensions'] as $dimension) {
            foreach ($dimension['terms'] as $term) {
                expect($dimension['explanation'])->toContain($term['metricId']);
            }
        }
        expect(isValidScore($result['score']))->toBeTrue();
    });

    test('explanations print numbers exactly as upstream (String(Number(x.toFixed(6))))', function () {
        $result = Sloppiness::scoreSloppiness(goldenMetrics());
        expect(array_column($result['dimensions'], 'explanation'))->toBe([
            'complexity-erosion = weight 0.5 × normalized 34.121724 [erosion.eroded-count.production '
                . 'bounded-log(5, scale=20) → 18.243447 (×0.5); erosion.eroded-share.production 0.125/0.25 → 50 (×0.5)]',
            'duplication = weight 0.3 × normalized 25 [duplication.density.production 0.075/0.15 → 50 (×0.5); '
                . 'duplication.groups.production bounded-log(0, scale=15) → 0 (×0.5)]',
            'import-cycle = weight 0.2 × normalized 45.469195 [import-cycle.density 0.05/0.1 → 50 (×0.5); '
                . 'import-cycle.groups bounded-log(5, scale=5) → 40.938389 (×0.5)]',
        ]);
        // toFixed(6) of 50.0000004999… is 50.000000 (number_format would print 50.000001).
        $saturated = Sloppiness::scoreSloppiness(productionMetrics([
            'duplication.density.production' => 1000,
            'duplication.groups.production' => 1.5e-7,
        ]));
        expect(dimension($saturated, 'duplication')['explanation'])
            ->toStartWith('duplication = weight 0.3 × normalized 50 [')
            ->toContain('duplication.groups.production bounded-log(0, scale=15) → 0.000001 (×0.5)');
    });
});
