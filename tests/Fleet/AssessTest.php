<?php

declare(strict_types=1);

/*
 * Port of src/fleet/assess.test.ts — the fleet exit rollup: target errors and
 * tripped declarative policies fail the fleet; canonical drift never does.
 */

use Trellis\Fleet\Assess;

function fleetOf(array $entries): array
{
    return [
        'auditedAt' => '2026-06-06T00:00:00.000Z',
        'entries' => $entries,
        'summary' => [
            'ok' => count(array_filter($entries, static fn(array $e): bool => $e['ok'])),
            'error' => count(array_filter($entries, static fn(array $e): bool => !$e['ok'])),
            'policyFailed' => count(array_filter($entries, static fn(array $e): bool => $e['ok'] && $e['policy']['failed'])),
        ],
    ];
}

/** A minimal scored entry; only the fields the assessment reads are real. */
function okFleetEntry(string $id, array $policy = ['failed' => false, 'results' => []]): array
{
    return [
        'id' => $id,
        'path' => "/abs/{$id}",
        'ok' => true,
        'report' => ['score' => ['index' => 12]],
        'policy' => $policy,
        'drift' => ['match' => 0, 'allowed-delta' => 0, 'drift' => 3, 'missing' => 1, 'extra' => 0],
        'driftError' => null,
        'previousIndex' => null,
        'indexDelta' => null,
    ];
}

const FLEET_TRIPPED = [
    'failed' => true,
    'results' => [[
        'policy' => 'max-index',
        'status' => 'fail',
        'reasons' => [['code' => 'index-exceeds-max', 'message' => 'sloppiness index 12 exceeds the configured maximum 0']],
    ]],
];

const FLEET_ERR = ['id' => 'gone', 'path' => '/abs/gone', 'ok' => false, 'error' => 'path not found'];

describe('assessFleet', function () {
    test('a clean fleet does not fail', function () {
        expect(Assess::assessFleet(fleetOf([okFleetEntry('a'), okFleetEntry('b')])))->toBe(['failed' => false, 'reasons' => []]);
    });

    test('an errored target fails with its error as the reason', function () {
        $a = Assess::assessFleet(fleetOf([okFleetEntry('a'), FLEET_ERR]));
        expect($a['failed'])->toBeTrue()
            ->and(implode(' ', $a['reasons']))->toContain('gone: path not found');
    });

    test("a target's tripped declarative policy fails with the policy reasons", function () {
        $a = Assess::assessFleet(fleetOf([okFleetEntry('a', FLEET_TRIPPED), okFleetEntry('b')]));
        expect($a['failed'])->toBeTrue()
            ->and($a['reasons'])->toHaveCount(1)
            ->and($a['reasons'][0])->toContain('a: policy failed')
            ->and($a['reasons'][0])->toContain('sloppiness index 12 exceeds the configured maximum 0')
            ->and(implode(' ', $a['reasons']))->not->toContain('b:');
    });

    test('canonical drift never gates the fleet (a separate, non-scoring capability)', function () {
        // The entries above carry failing drift states; the fleet stays clean.
        expect(Assess::assessFleet(fleetOf([okFleetEntry('a')]))['failed'])->toBeFalse();
    });

    test('joins every failed reason of a target into one line (PHP addition)', function () {
        $policy = ['failed' => true, 'results' => [
            ['policy' => 'max-index', 'status' => 'fail', 'reasons' => [['code' => 'x', 'message' => 'one']]],
            ['policy' => 'budgets', 'status' => 'pass', 'reasons' => [['code' => 'y', 'message' => 'ignored']]],
            ['policy' => 'new-findings', 'status' => 'fail', 'reasons' => [['code' => 'z', 'message' => 'two']]],
        ]];
        expect(Assess::assessFleet(fleetOf([okFleetEntry('a', $policy)]))['reasons'])->toBe(['a: policy failed — one; two']);
    });
});
