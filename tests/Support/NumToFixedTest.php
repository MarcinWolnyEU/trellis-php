<?php

declare(strict_types=1);

use Trellis\Support\Num;

/*
 * Num::toFixed on exact ties (no upstream test: the pure-PHP tie path replaces bcmath, so every tie that carries
 * through a run of 9s is pinned here).
 */

describe('Num::toFixed exact ties', function () {
    test('carries a rounded-up tie through nines', function (float $value, int $digits, string $expected) {
        expect(Num::toFixed($value, $digits))->toBe($expected);
    })->with([
        'tie in the last digit carries once' => [9.75, 1, '9.8'],
        'tie carries into a new leading digit' => [99.5, 0, '100'],
        'tie at three decimals' => [0.0625, 3, '0.063'],
        'negative tie rounds away from zero' => [-0.125, 2, '-0.13'],
        'tie carries across the decimal point' => [9.5, 0, '10'],
        'carry through a run of nines' => [999.5, 0, '1000'],
        'carry stops at the first digit below nine' => [19.5, 0, '20'],
        'half rounds up at zero digits' => [0.5, 0, '1'],
        'negative half at zero digits' => [-0.5, 0, '-1'],
        'twenty decimals' => [0.5, 20, '0.50000000000000000000'],
    ]);

    test('never needs the bcmath extension', function () {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Support/Num.php');

        expect(preg_match('/\bbc[a-z]+\s*\(/', $source))->toBe(0);
    });
});
