<?php

declare(strict_types=1);

use Trellis\Metrics\Cycles;
use Trellis\Tests\Metrics\GraphFixtures as G;

/** One directed edge pair for buildAdjacency(). */
function cyclesEdge(string $from, string $to): array
{
    return ['from' => $from, 'to' => $to];
}

/**
 * Fisher–Yates shuffle with a fixed seed walk (deterministic permutation; upstream's LCG).
 *
 * @template T
 * @param list<T> $items
 * @return list<T>
 */
function cyclesShuffled(array $items, int $seed): array
{
    $copy = $items;
    $state = $seed;
    for ($i = count($copy) - 1; $i > 0; $i--) {
        $state = ($state * 1103515245 + 12345) % 2147483648;
        $j = $state % ($i + 1);
        [$copy[$i], $copy[$j]] = [$copy[$j], $copy[$i]];
    }

    return $copy;
}

/**
 * A minimal graph with local edges only, for detectClassGroups().
 *
 * @param list<string> $nodes
 * @param list<array{from: string, to: string, typeOnly?: bool}> $edges
 * @return array<string, mixed>
 */
function cyclesGraphWith(array $nodes, array $edges): array
{
    return [
        'policyVersion' => '2.0.0',
        'root' => '/repo',
        'nodes' => array_map(static fn(string $path): array => ['path' => $path, 'packagePath' => '.', 'sourceSet' => 'production'], $nodes),
        'edges' => array_map(static fn(array $e): array => [
            'from' => $e['from'],
            'kind' => 'class',
            'typeOnly' => $e['typeOnly'] ?? false,
            'specifier' => $e['to'],
            'range' => G::RANGE,
            'resolution' => ['status' => 'local', 'target' => $e['to']],
        ], $edges),
        'externals' => [],
        'configs' => [],
        'completeness' => 'complete',
    ];
}

describe('stronglyConnectedComponents', function () {
    test('returns only singletons for an acyclic graph', function () {
        $nodes = ['a', 'b', 'c'];
        $adjacency = Cycles::buildAdjacency($nodes, [cyclesEdge('a', 'b'), cyclesEdge('b', 'c')]);
        expect(Cycles::stronglyConnectedComponents($nodes, $adjacency))->toBe([['a'], ['b'], ['c']]);
    });

    test('keeps disjoint cycles as separate components', function () {
        $nodes = ['a', 'b', 'c', 'd', 'e'];
        $adjacency = Cycles::buildAdjacency($nodes, [
            cyclesEdge('a', 'b'),
            cyclesEdge('b', 'a'),
            cyclesEdge('d', 'e'),
            cyclesEdge('e', 'd'),
            cyclesEdge('b', 'c'),
        ]);
        expect(Cycles::stronglyConnectedComponents($nodes, $adjacency))->toBe([['a', 'b'], ['c'], ['d', 'e']]);
    });

    test('merges overlapping cycles into one complete component', function () {
        $nodes = ['a', 'b', 'c'];
        $adjacency = Cycles::buildAdjacency($nodes, [
            cyclesEdge('a', 'b'),
            cyclesEdge('b', 'a'),
            cyclesEdge('b', 'c'),
            cyclesEdge('c', 'b'),
        ]);
        expect(Cycles::stronglyConnectedComponents($nodes, $adjacency))->toBe([['a', 'b', 'c']]);
    });

    test('is stable across node and edge enumeration order', function () {
        $nodes = ['a', 'b', 'c', 'd', 'e', 'f'];
        $edges = [
            cyclesEdge('a', 'b'),
            cyclesEdge('b', 'c'),
            cyclesEdge('c', 'a'),
            cyclesEdge('d', 'e'),
            cyclesEdge('e', 'd'),
            cyclesEdge('c', 'f'),
        ];
        $expected = Cycles::stronglyConnectedComponents($nodes, Cycles::buildAdjacency($nodes, $edges));
        foreach ([1, 42, 1337] as $seed) {
            $permutedNodes = cyclesShuffled($nodes, $seed);
            $permutedEdges = cyclesShuffled($edges, $seed * 7);
            expect(Cycles::stronglyConnectedComponents($permutedNodes, Cycles::buildAdjacency($permutedNodes, $permutedEdges)))
                ->toBe($expected);
        }
    });

    test('walks long chains iteratively without recursion limits', function () {
        $nodes = array_map(static fn(int $i): string => sprintf('m%05d', $i), range(0, 19999));
        $edges = [];
        foreach ($nodes as $i => $node) {
            $edges[] = cyclesEdge($node, $nodes[($i + 1) % count($nodes)]);
        }
        $components = Cycles::stronglyConnectedComponents($nodes, Cycles::buildAdjacency($nodes, $edges));
        expect($components)->toHaveCount(1)
            ->and($components[0])->toHaveCount(20000);
    });
});

describe('representativeCycle', function () {
    test('returns [p, p] for a self-loop even when a longer cycle exists', function () {
        $adjacency = Cycles::buildAdjacency(['a', 'b'], [cyclesEdge('a', 'a'), cyclesEdge('a', 'b'), cyclesEdge('b', 'a')]);
        expect(Cycles::representativeCycle('a', ['a' => true, 'b' => true], $adjacency))->toBe(['a', 'a']);
    });

    test('returns the shortest cycle from the smallest member', function () {
        // a → b → c → a is length 3; a → d → a is length 2 and wins.
        $adjacency = Cycles::buildAdjacency(
            ['a', 'b', 'c', 'd'],
            [cyclesEdge('a', 'b'), cyclesEdge('b', 'c'), cyclesEdge('c', 'a'), cyclesEdge('a', 'd'), cyclesEdge('d', 'a')],
        );
        expect(Cycles::representativeCycle('a', array_fill_keys(['a', 'b', 'c', 'd'], true), $adjacency))->toBe(['a', 'd', 'a']);
    });

    test('breaks ties lexicographically over sorted adjacency', function () {
        $adjacency = Cycles::buildAdjacency(
            ['a', 'b', 'c'],
            [cyclesEdge('a', 'c'), cyclesEdge('a', 'b'), cyclesEdge('b', 'a'), cyclesEdge('c', 'a')],
        );
        expect(Cycles::representativeCycle('a', array_fill_keys(['a', 'b', 'c'], true), $adjacency))->toBe(['a', 'b', 'a']);
    });
});

describe('detectClassGroups', function () {
    test('detects a self-edge as a size-1 cyclic group', function () {
        $graph = cyclesGraphWith(['a', 'b'], [['from' => 'a', 'to' => 'a'], ['from' => 'a', 'to' => 'b']]);
        expect(Cycles::detectClassGroups($graph, 'runtime'))->toBe([
            ['edgeClass' => 'runtime', 'members' => ['a'], 'representativePath' => ['a', 'a']],
        ]);
    });

    test('computes runtime and type-only subgraphs separately', function () {
        // a → b runtime, b → a type-only: not a cycle in either class.
        $graph = cyclesGraphWith(['a', 'b'], [['from' => 'a', 'to' => 'b'], ['from' => 'b', 'to' => 'a', 'typeOnly' => true]]);
        expect(Cycles::detectClassGroups($graph, 'runtime'))->toBe([])
            ->and(Cycles::detectClassGroups($graph, 'type-only'))->toBe([]);
    });

    test('reports a module group cyclic in both classes once per class', function () {
        $graph = cyclesGraphWith(['a', 'b'], [
            ['from' => 'a', 'to' => 'b'],
            ['from' => 'b', 'to' => 'a'],
            ['from' => 'a', 'to' => 'b', 'typeOnly' => true],
            ['from' => 'b', 'to' => 'a', 'typeOnly' => true],
        ]);
        expect(Cycles::detectClassGroups($graph, 'runtime'))->toBe([
            ['edgeClass' => 'runtime', 'members' => ['a', 'b'], 'representativePath' => ['a', 'b', 'a']],
        ])->and(Cycles::detectClassGroups($graph, 'type-only'))->toBe([
            ['edgeClass' => 'type-only', 'members' => ['a', 'b'], 'representativePath' => ['a', 'b', 'a']],
        ]);
    });

    test('is stable across graph edge enumeration order', function () {
        $edges = [
            ['from' => 'a', 'to' => 'b'],
            ['from' => 'b', 'to' => 'c'],
            ['from' => 'c', 'to' => 'a'],
            ['from' => 'd', 'to' => 'e'],
            ['from' => 'e', 'to' => 'd'],
        ];
        $nodes = ['a', 'b', 'c', 'd', 'e', 'f'];
        $expected = Cycles::detectClassGroups(cyclesGraphWith($nodes, $edges), 'runtime');
        expect(Cycles::detectClassGroups(cyclesGraphWith(cyclesShuffled($nodes, 9), cyclesShuffled($edges, 99)), 'runtime'))
            ->toBe($expected);
    });

    test('ignores non-local edges', function () {
        $graph = cyclesGraphWith(['a', 'b'], [['from' => 'a', 'to' => 'b']]);
        $graph['edges'][] = [
            'from' => 'b', 'kind' => 'class', 'typeOnly' => false, 'specifier' => 'A', 'range' => G::RANGE,
            'resolution' => ['status' => 'out-of-scope', 'target' => 'a'],
        ];
        expect(Cycles::detectClassGroups($graph, 'runtime'))->toBe([]);
    });
});
