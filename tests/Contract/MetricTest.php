<?php

declare(strict_types=1);

use Trellis\Contract\Metric;
use Trellis\Tests\Contract\Fixtures\Arr;

/** The SPEC §6.1 example: a complete ratio metric with its raw pair. */
function completeRatioMetric(): array
{
    return [
        'id' => 'duplication.density',
        'state' => 'complete',
        'value' => 0.031,
        'unit' => 'ratio',
        'numerator' => 412,
        'denominator' => 13280,
        'detail' => ['cloneGroups' => 9],
    ];
}

describe('metricValue schema', function () {
    test('round-trips the SPEC §6.1 example', function () {
        expect(Metric::metricValue()->parse(completeRatioMetric()))->toBe(completeRatioMetric());
    });

    test('accepts an incomplete metric with a reason and a partial value', function () {
        $parsed = Metric::metricValue()->parse([
            'id' => 'duplication.density',
            'state' => 'incomplete',
            'value' => 0.02,
            'unit' => 'ratio',
            'reason' => 'corpus exceeds the declared memory budget',
        ]);
        expect($parsed['state'])->toBe('incomplete');
    });

    test('accepts unsupported and not-applicable metrics without a value', function () {
        foreach (['unsupported', 'not-applicable'] as $state) {
            $parsed = Metric::metricValue()->parse(['id' => 'complexity.cc.p90', 'state' => $state, 'unit' => 'count']);
            expect($parsed['state'])->toBe($state);
        }
    });

    test('rejects a complete metric without a value', function () {
        $result = Metric::metricValue()->safeParse(['id' => 'complexity.cc.p90', 'state' => 'complete', 'unit' => 'count']);
        expect($result->success)->toBeFalse()
            ->and($result->issues()[0]['path'])->toBe(['value'])
            ->and($result->issues()[0]['message'])->toBe('a complete metric must carry a finite value');
    });

    test('rejects non-finite values', function () {
        foreach ([NAN, INF, -INF] as $value) {
            expect(Metric::metricValue()->accepts([...completeRatioMetric(), 'value' => $value]))->toBeFalse();
        }
    });

    test('rejects a value on unsupported or not-applicable metrics', function () {
        foreach (['unsupported', 'not-applicable'] as $state) {
            expect(Metric::metricValue()->accepts([...completeRatioMetric(), 'state' => $state]))->toBeFalse();
        }
    });

    test('rejects an incomplete metric without a reason', function () {
        expect(Metric::metricValue()->accepts([
            'id' => 'duplication.density',
            'state' => 'incomplete',
            'unit' => 'ratio',
        ]))->toBeFalse();
    });

    test('rejects a reason on non-incomplete metrics', function () {
        expect(Metric::metricValue()->accepts([...completeRatioMetric(), 'reason' => 'no failure to report']))->toBeFalse();
    });

    test('rejects half of a numerator/denominator pair', function () {
        expect(Metric::metricValue()->accepts(Arr::omit(completeRatioMetric(), 'denominator')))->toBeFalse()
            ->and(Metric::metricValue()->accepts(Arr::omit(completeRatioMetric(), 'numerator')))->toBeFalse();
    });

    test('rejects a zero or negative denominator and a negative numerator', function () {
        expect(Metric::metricValue()->accepts([...completeRatioMetric(), 'denominator' => 0]))->toBeFalse()
            ->and(Metric::metricValue()->accepts([...completeRatioMetric(), 'numerator' => -1]))->toBeFalse();
    });

    test('rejects malformed ids, empty units, and unknown keys', function () {
        expect(Metric::metricValue()->accepts([...completeRatioMetric(), 'id' => 'Duplication']))->toBeFalse()
            ->and(Metric::metricValue()->accepts([...completeRatioMetric(), 'unit' => '']))->toBeFalse()
            ->and(Metric::metricValue()->accepts([...completeRatioMetric(), 'extra' => true]))->toBeFalse();
    });
});
