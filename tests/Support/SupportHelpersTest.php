<?php

declare(strict_types=1);

use Trellis\Support\Json;
use Trellis\Support\Num;
use Trellis\Support\Path;

describe('Json', function () {
    test('pretty prints with two-space indentation like JSON.stringify', function () {
        expect(Json::pretty(['a' => [1, ['b' => 'x/y']], 'e' => Json::object([])]))
            ->toBe("{\n  \"a\": [\n    1,\n    {\n      \"b\": \"x/y\"\n    }\n  ],\n  \"e\": {}\n}");
    });

    test('encodes integral floats without a fraction', function () {
        expect(Json::encode([2.0, 0.031]))->toBe('[2,0.031]');
    });
});

describe('Num', function () {
    test('rounds half toward positive infinity like Math.round', function () {
        expect(Num::roundHalfUp(2.5))->toBe(3)
            ->and(Num::roundHalfUp(-2.5))->toBe(-2)
            ->and(Num::roundHalfUp(26.49))->toBe(26);
    });
});

describe('Path', function () {
    test('joins and normalizes with forward slashes', function () {
        expect(Path::join('a\b', '../c', './d.php'))->toBe('a/c/d.php')
            ->and(Path::normalize('C:\x\..\y'))->toBe('C:/y')
            ->and(Path::normalize('/a//b/../c'))->toBe('/a/c');
    });

    test('computes relative paths between absolute directories', function () {
        expect(Path::relative('/repo', '/repo/src/a.php'))->toBe('src/a.php')
            ->and(Path::relative('/repo/src', '/repo/lib/b.php'))->toBe('../lib/b.php')
            ->and(Path::relative('/repo', '/repo'))->toBe('')
            ->and(Path::isWithin('/repo', '/repo/x'))->toBeTrue()
            ->and(Path::isWithin('/repo', '/repository'))->toBeFalse();
    });

    test('splits basename and extension', function () {
        expect(Path::basename('src/Foo.php', '.php'))->toBe('Foo')
            ->and(Path::extname('a/b.blade.php'))->toBe('.php')
            ->and(Path::extname('.env'))->toBe('');
    });
});

describe('Num::toFixed', function () {
    test('matches Number.prototype.toFixed on ties, binary drift and signs', function () {
        expect(Num::toFixed(1.005, 2))->toBe('1.00')
            ->and(Num::toFixed(2.5, 0))->toBe('3')
            ->and(Num::toFixed(-1.5, 0))->toBe('-2')
            ->and(Num::toFixed(0.125, 2))->toBe('0.13')
            ->and(Num::toFixed(1.45, 1))->toBe('1.4')
            ->and(Num::toFixed(50.0000004999, 6))->toBe('50.000000')
            ->and(Num::toFixed(-0.0000001, 2))->toBe('-0.00')
            ->and(Num::toFixed(1e21, 2))->toBe('1e+21');
    });

    test('prints numbers like String(number)', function () {
        expect(Num::jsString(1e-7))->toBe('1e-7')
            ->and(Num::jsString(0.1 + 0.2))->toBe('0.30000000000000004')
            ->and(Num::jsString(123.0))->toBe('123')
            ->and(Num::jsString(-0.0))->toBe('0');
    });
});
