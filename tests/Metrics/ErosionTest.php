<?php

declare(strict_types=1);

use Trellis\Metrics\Erosion;
use Trellis\Metrics\Types;

describe('functionMass', function () {
    test('is CC times the square root of SLOC', function () {
        expect(Erosion::functionMass(10, 25))->toEqual(50) // 10 × √25
            ->and(Erosion::functionMass(7, 9))->toEqual(21) // 7 × √9
            ->and(Erosion::functionMass(1, 1))->toEqual(1);
    });

    test('is zero when either factor is zero', function () {
        expect(Erosion::functionMass(0, 25))->toEqual(0)
            ->and(Erosion::functionMass(5, 0))->toEqual(0);
    });
});

describe('isEroded', function () {
    test('triggers strictly above the documented threshold', function () {
        expect(Types::EROSION_CC_THRESHOLD)->toBe(10) // SPEC §5.2 "CC > 10"
            ->and(Erosion::isEroded(10))->toBeFalse()
            ->and(Erosion::isEroded(11))->toBeTrue();
    });
});

describe('roundTo', function () {
    test('rounds to the requested decimals deterministically', function () {
        expect(Erosion::roundTo(1.23456, 3))->toBe(1.235)
            ->and(Erosion::roundTo(1 / 3, 6))->toBe(0.333333)
            ->and(Erosion::roundTo(2, 3))->toBe(2);
    });

    test('rounds halves toward positive infinity like Math.round', function () {
        // Math.round(2.5) = 3 and Math.round(-2.5) = -2; PHP round() would give -3.
        expect(Erosion::roundTo(2.5, 0))->toBe(3)
            ->and(Erosion::roundTo(-2.5, 0))->toBe(-2)
            ->and(Erosion::roundTo(-0.0005, 3))->toEqual(0);
    });

    test('returns an int for integral results and a float otherwise', function () {
        expect(Erosion::roundTo(4.0, 3))->toBe(4)
            ->and(Erosion::roundTo(33.0000001, 3))->toBe(33)
            ->and(Erosion::roundTo(11 * sqrt(8), 3))->toBe(31.113);
    });

    test('passes non-finite and very large values through', function () {
        expect(Erosion::roundTo(INF, 3))->toBe(INF)
            ->and(is_nan(Erosion::roundTo(NAN, 3)))->toBeTrue()
            // Already integral once scaled: no re-rounding, same float arithmetic as JS.
            ->and(Erosion::roundTo(1.0e20, 3))->toBe(1.0e20 * 1000 / 1000);
    });
});

describe('nearestRank', function () {
    test('picks the value at rank ceil(p/100 × n)', function () {
        $sorted = [1, 2, 3, 4];
        expect(Erosion::nearestRank($sorted, 50))->toBe(2) // rank ceil(2.0) = 2
            ->and(Erosion::nearestRank($sorted, 90))->toBe(4) // rank ceil(3.6) = 4
            ->and(Erosion::nearestRank($sorted, 100))->toBe(4)
            ->and(Erosion::nearestRank([7], 50))->toBe(7);
    });

    test('is null for an empty sample', function () {
        expect(Erosion::nearestRank([], 50))->toBeNull();
    });
});

describe('ccDistribution', function () {
    test('sorts the sample and reports p50/p90/max', function () {
        expect(Erosion::ccDistribution([4, 1, 3, 2]))->toBe(['p50' => 2, 'p90' => 4, 'max' => 4])
            ->and(Erosion::ccDistribution([5]))->toBe(['p50' => 5, 'p90' => 5, 'max' => 5]);
    });

    test('is null for a function-free scope', function () {
        expect(Erosion::ccDistribution([]))->toBeNull();
    });
});

describe('aggregateMass', function () {
    test('sums masses and derives the share from the sums', function () {
        // 33 of 36 total mass is eroded → share 33/36, not an averaged percentage.
        $aggregate = Erosion::aggregateMass(2, 18, [
            ['mass' => 33, 'eroded' => true],
            ['mass' => 3, 'eroded' => false],
        ]);
        expect($aggregate)->toBe([
            'files' => 2,
            'sloc' => 18,
            'functionCount' => 2,
            'mass' => 36,
            'erodedMass' => 33,
            'erodedCount' => 1,
            'erodedShare' => 33 / 36,
        ]);
    });

    test('gives a function-free scope finite zeros and a null share', function () {
        expect(Erosion::aggregateMass(1, 12, []))->toBe([
            'files' => 1,
            'sloc' => 12,
            'functionCount' => 0,
            'mass' => 0,
            'erodedMass' => 0,
            'erodedCount' => 0,
            'erodedShare' => null,
        ]);
    });
});

describe('packageAggregate', function () {
    test('carries the package path alongside the summed masses', function () {
        $aggregate = Erosion::packageAggregate('packages/big', 1, 9, [['mass' => 33, 'eroded' => true]]);
        expect($aggregate['packagePath'])->toBe('packages/big')
            ->and(array_key_first($aggregate))->toBe('packagePath')
            ->and($aggregate['mass'])->toBe(33)
            ->and($aggregate['erodedShare'])->toEqual(1);
    });
});
