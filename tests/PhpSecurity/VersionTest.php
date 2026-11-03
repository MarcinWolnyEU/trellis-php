<?php

declare(strict_types=1);

use Trellis\PhpSecurity\Severity;
use Trellis\PhpSecurity\Version;

describe('Version', function () {
    test('parses the numeric triple and ignores pre-release suffixes', function () {
        expect(Version::parse('8.3.13'))->toBe([8, 3, 13])
            ->and(Version::parse('8.4.0RC1'))->toBe([8, 4, 0])
            ->and(Version::parse('8.3.13-dev'))->toBe([8, 3, 13])
            ->and(Version::parse('8.2'))->toBe([8, 2, 0])
            ->and(Version::parse('nope'))->toBeNull();
    });

    test('derives the branch', function () {
        expect(Version::minor('8.3.13'))->toBe('8.3')
            ->and(Version::minor('7.4.33'))->toBe('7.4')
            ->and(Version::minor('x'))->toBeNull();
    });

    test('compares numerically, not lexically', function () {
        expect(Version::compare('8.3.9', '8.3.10'))->toBe(-1)
            ->and(Version::compare('8.10.0', '8.9.9'))->toBe(1)
            ->and(Version::compare('8.3.13', '8.3.13'))->toBe(0);
    });

    test('evaluates every operator of a range', function () {
        expect(Version::inRange('8.1.20', ['>' => '8.1.11', '<' => '8.1.28']))->toBeTrue()
            ->and(Version::inRange('8.1.11', ['>' => '8.1.11', '<' => '8.1.28']))->toBeFalse()
            ->and(Version::inRange('8.1.28', ['>=' => '8.1.0', '<=' => '8.1.28']))->toBeTrue()
            ->and(Version::inRange('8.3.6', ['=' => '8.3.6']))->toBeTrue()
            ->and(Version::inRange('8.3.7', ['=' => '8.3.6']))->toBeFalse()
            ->and(Version::inRange('8.3.7', ['~' => '8.3.6']))->toBeFalse();
    });

    test('finds the first release above a range', function () {
        expect(Version::firstAbove(['<' => '8.2.34']))->toBe('8.2.34')
            ->and(Version::firstAbove(['>=' => '8.1.0', '<=' => '8.1.15']))->toBe('8.1.16')
            ->and(Version::firstAbove(['=' => '8.3.6']))->toBe('8.3.7')
            ->and(Version::firstAbove(['>=' => '8.5.0']))->toBeNull();
    });
});

describe('Severity', function () {
    test('maps CVSS scores onto the qualitative scale', function () {
        expect(Severity::rating(9.8))->toBe('Critical')
            ->and(Severity::rating(9.0))->toBe('Critical')
            ->and(Severity::rating(8.9))->toBe('High')
            ->and(Severity::rating(5.3))->toBe('Medium')
            ->and(Severity::rating(4.0))->toBe('Medium')
            ->and(Severity::rating(3.9))->toBe('Low')
            ->and(Severity::rating(0.0))->toBe('None');
    });

    test('ranks Critical first and unknown ratings last', function () {
        expect(Severity::rank('Critical'))->toBe(0)
            ->and(Severity::rank('Low'))->toBeLessThan(Severity::rank('None'))
            ->and(Severity::rank('Unrated'))->toBe(count(Severity::RATINGS));
    });
});
