<?php

declare(strict_types=1);

/*
 * Port of src/analysis/registry.test.ts — the native-analyzer capability
 * registry (SPEC §16, trellis-cb51): explicit ids, deterministic validation
 * errors (AC4), topological order, and the scoring-required derivation (AC3).
 */

use Trellis\Analysis\Registry;

/**
 * A valid native identity for tests.
 *
 * @return array<string, mixed>
 */
function analysisRegistryIdentity(string $id): array
{
    return [
        'kind' => 'native',
        'id' => $id,
        'toolVersion' => '0.2.1',
        'adapterVersion' => '0.2.1',
        'mode' => 'test',
        'options' => [],
    ];
}

/**
 * A minimal valid registration, overridable per test.
 *
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function analysisRegistryEntry(string $id, array $overrides = []): array
{
    return [
        'identity' => analysisRegistryIdentity($id),
        'capabilities' => [str_replace('trellis.', '', $id)],
        'metrics' => [],
        'requires' => [],
        ...$overrides,
    ];
}

/** @param list<array<string, mixed>> $analyzers */
function analysisRegistryIds(array $analyzers): array
{
    return array_map(static fn(array $analyzer): string => $analyzer['identity']['id'], $analyzers);
}

describe('buildNativeRegistry', function () {
    test('registers analyzers addressable by id in sorted order', function () {
        $registry = Registry::buildNativeRegistry([analysisRegistryEntry('trellis.b'), analysisRegistryEntry('trellis.a')]);
        expect(analysisRegistryIds($registry->analyzers))->toBe(['trellis.a', 'trellis.b'])
            ->and($registry->has('trellis.a'))->toBeTrue()
            ->and($registry->get('trellis.a')['identity']['id'])->toBe('trellis.a')
            ->and($registry->has('trellis.ghost'))->toBeFalse()
            ->and($registry->get('trellis.ghost'))->toBeNull();
    });

    test('orders prerequisites first with id-ascending ties', function () {
        $registry = Registry::buildNativeRegistry([
            analysisRegistryEntry('trellis.cycles', ['requires' => ['trellis.graph']]),
            analysisRegistryEntry('trellis.alpha'),
            analysisRegistryEntry('trellis.graph', ['capabilities' => ['graph'], 'requires' => ['trellis.alpha']]),
        ]);
        expect(analysisRegistryIds($registry->ordered()))->toBe(['trellis.alpha', 'trellis.graph', 'trellis.cycles']);
    });

    test('rejects a duplicate analyzer id deterministically', function () {
        expect(fn() => Registry::buildNativeRegistry([analysisRegistryEntry('trellis.a'), analysisRegistryEntry('trellis.a')]))
            ->toThrow(InvalidArgumentException::class, 'analyzer "trellis.a" is registered more than once');
    });

    test('rejects a capability owned by two analyzers deterministically', function () {
        expect(fn() => Registry::buildNativeRegistry([
            analysisRegistryEntry('trellis.a', ['capabilities' => ['shared']]),
            analysisRegistryEntry('trellis.b', ['capabilities' => ['shared']]),
        ]))->toThrow(InvalidArgumentException::class, 'capability "shared" is declared by both "trellis.a" and "trellis.b"');
    });

    test('rejects a metric id owned by two analyzers deterministically', function () {
        expect(fn() => Registry::buildNativeRegistry([
            analysisRegistryEntry('trellis.a', ['metrics' => ['metric.one']]),
            analysisRegistryEntry('trellis.b', ['metrics' => ['metric.one']]),
        ]))->toThrow(InvalidArgumentException::class, 'metric "metric.one" is declared by both "trellis.a" and "trellis.b"');
    });

    test('rejects a prerequisite that names no registered analyzer', function () {
        expect(fn() => Registry::buildNativeRegistry([analysisRegistryEntry('trellis.a', ['requires' => ['trellis.ghost']])]))
            ->toThrow(InvalidArgumentException::class, 'analyzer "trellis.a" requires unregistered analyzer "trellis.ghost"');
    });

    test('rejects a direct dependency cycle with a canonical path', function () {
        expect(fn() => Registry::buildNativeRegistry([
            analysisRegistryEntry('trellis.b', ['requires' => ['trellis.a']]),
            analysisRegistryEntry('trellis.a', ['requires' => ['trellis.b']]),
        ]))->toThrow(InvalidArgumentException::class, 'analyzer dependency cycle: "trellis.a" -> "trellis.b" -> "trellis.a"');
    });

    test('rejects a self-dependency as a one-step cycle', function () {
        expect(fn() => Registry::buildNativeRegistry([analysisRegistryEntry('trellis.a', ['requires' => ['trellis.a']])]))
            ->toThrow(InvalidArgumentException::class, 'analyzer dependency cycle: "trellis.a" -> "trellis.a"');
    });

    test('normalizes an entered-from-outside cycle to its smallest member', function () {
        expect(fn() => Registry::buildNativeRegistry([
            analysisRegistryEntry('trellis.x', ['requires' => ['trellis.z']]),
            analysisRegistryEntry('trellis.z', ['requires' => ['trellis.y']]),
            analysisRegistryEntry('trellis.y', ['requires' => ['trellis.z']]),
        ]))->toThrow(InvalidArgumentException::class, 'analyzer dependency cycle: "trellis.y" -> "trellis.z" -> "trellis.y"');
    });

    test('rejects an identity that violates the native namespace contract', function () {
        expect(fn() => Registry::buildNativeRegistry([
            analysisRegistryEntry('trellis.ok'),
            [
                'identity' => [...analysisRegistryIdentity('foreign.tool'), 'kind' => 'native'],
                'capabilities' => ['foreign'],
                'metrics' => [],
                'requires' => [],
            ],
        ]))->toThrow(
            InvalidArgumentException::class,
            "native analyzer identity \"foreign.tool\" is invalid: id: a native provider id must be under the 'trellis.' namespace",
        );
    });

    test('validates every identity before any other declaration check', function () {
        // A malformed identity fails first even when the ids also collide.
        expect(fn() => Registry::buildNativeRegistry([
            analysisRegistryEntry('trellis.a'),
            ['identity' => [...analysisRegistryIdentity('trellis.a'), 'toolVersion' => 'latest'], 'capabilities' => [], 'metrics' => [], 'requires' => []],
        ]))->toThrow(InvalidArgumentException::class, 'native analyzer identity "trellis.a" is invalid: toolVersion: ');
    });
});

describe('scoringCatalogMetricIds', function () {
    test("returns the current scoring formula's term ids, sorted and unique", function () {
        expect(Registry::scoringCatalogMetricIds())->toBe([
            'duplication.density.production',
            'duplication.groups.production',
            'erosion.eroded-count.production',
            'erosion.eroded-share.production',
            'import-cycle.density',
            'import-cycle.groups',
        ]);
    });
});

describe('requiredForScoring', function () {
    test('derives catalog owners plus transitive prerequisites, excluding metric-free analyzers', function () {
        $registry = Registry::buildNativeRegistry([
            analysisRegistryEntry('trellis.complexity', ['metrics' => ['erosion.eroded-count.production']]),
            analysisRegistryEntry('trellis.duplication', ['metrics' => ['duplication.groups.production']]),
            analysisRegistryEntry('trellis.dependency-graph', ['metrics' => ['graph.files']]),
            analysisRegistryEntry('trellis.import-cycles', [
                'metrics' => ['import-cycle.groups'],
                'requires' => ['trellis.dependency-graph'],
            ]),
            analysisRegistryEntry('trellis.safeguards'),
        ]);
        expect(Registry::requiredForScoring($registry))->toBe([
            'trellis.complexity',
            'trellis.dependency-graph',
            'trellis.duplication',
            'trellis.import-cycles',
        ]);
    });

    test('honors an explicit catalog', function () {
        $registry = Registry::buildNativeRegistry([
            analysisRegistryEntry('trellis.a', ['metrics' => ['metric.a']]),
            analysisRegistryEntry('trellis.b'),
        ]);
        expect(Registry::requiredForScoring($registry, ['metric.a']))->toBe(['trellis.a']);
    });
});
