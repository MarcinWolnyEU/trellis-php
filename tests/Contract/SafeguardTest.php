<?php

declare(strict_types=1);

use Trellis\Contract\Safeguard;

/** The SPEC §6.3 example: a structurally wired pre-commit hook. */
function wiredHookSafeguard(): array
{
    return [
        'id' => 'pre-commit-hook',
        'evidence' => 'structurally-wired',
        'locations' => [['path' => 'scripts/hooks/pre-commit']],
        'notes' => 'invoked via core.hooksPath; check referenced from CI',
    ];
}

describe('safeguardResult schema', function () {
    test('round-trips the SPEC §6.3 example', function () {
        expect(Safeguard::safeguardResult()->parse(wiredHookSafeguard()))->toBe(wiredHookSafeguard());
    });

    test('accepts an absent safeguard with no locations', function () {
        $parsed = Safeguard::safeguardResult()->parse(['id' => 'coverage-budget', 'evidence' => 'absent', 'locations' => []]);
        expect($parsed['evidence'])->toBe('absent');
    });

    test('accepts an unknown safeguard without locations', function () {
        $parsed = Safeguard::safeguardResult()->parse([
            'id' => 'pre-commit-hook',
            'evidence' => 'unknown',
            'locations' => [],
            'notes' => 'hook body is arbitrary shell',
        ]);
        expect($parsed['evidence'])->toBe('unknown');
    });

    test('accepts a located reference range on a location', function () {
        $parsed = Safeguard::safeguardResult()->parse([
            'id' => 'pre-commit-hook',
            'evidence' => 'configured',
            'locations' => [
                ['path' => 'scripts/hooks/pre-commit', 'range' => ['start' => ['line' => 1], 'end' => ['line' => 4]]],
            ],
        ]);
        expect($parsed['locations'][0]['range']['end']['line'])->toBe(4);
    });

    test('rejects evidence levels outside the four documented values', function () {
        expect(Safeguard::safeguardResult()->accepts([...wiredHookSafeguard(), 'evidence' => 'passing']))->toBeFalse();
    });

    test('rejects an absent safeguard carrying locations', function () {
        expect(Safeguard::safeguardResult()->accepts([
            'id' => 'coverage-budget',
            'evidence' => 'absent',
            'locations' => [['path' => 'scripts/check-coverage.php']],
        ]))->toBeFalse();
    });

    test('rejects configured and structurally-wired safeguards without locations', function () {
        foreach (['configured', 'structurally-wired'] as $evidence) {
            $result = Safeguard::safeguardResult()->safeParse(['id' => 'pre-commit-hook', 'evidence' => $evidence, 'locations' => []]);
            expect($result->success)->toBeFalse()
                ->and($result->issues()[0]['message'])->toBe("a {$evidence} safeguard must point at its configuration surface");
        }
    });

    test('rejects non-relative location paths and unknown keys', function () {
        expect(Safeguard::safeguardResult()->accepts([...wiredHookSafeguard(), 'locations' => [['path' => '/abs/hook']]]))->toBeFalse()
            ->and(Safeguard::safeguardResult()->accepts([...wiredHookSafeguard(), 'extra' => true]))->toBeFalse();
    });
});
