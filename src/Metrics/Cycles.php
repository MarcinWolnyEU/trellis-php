<?php

declare(strict_types=1);

namespace Trellis\Metrics;

/**
 * Port of src/metrics/cycles.ts — import-cycle measurement core: complete
 * cyclic module groups over the resolved dependency graph (SPEC §5.4 "Cycle
 * measurement", trellis-cbde).
 *
 * This module replaces first-cycle-only detection with **strongly connected
 * components**: every module (PHP file) that sits on any cycle lands in
 * exactly one group per edge class, so overlapping cycles merge into their
 * complete group and disjoint cycles stay separate. No architecture boundary
 * rules are added — the measurement reports what is cyclic, never what may
 * depend on what.
 *
 * The versioned {@see self::CYCLE_POLICY} fixes the documented outcomes
 * (unchanged from upstream — the policy is a function of the graph, and the
 * PHP graph keeps upstream's edge contract):
 *
 * - **Edge classes.** Runtime and type-only edges form two *separate*
 *   subgraphs; a pair linked runtime one way and type-only the other is not
 *   a cycle in either. A module group cyclic in both classes appears once
 *   per class, and the classes are **scored separately** (the scorer weights
 *   them — measurement only keeps them distinct).
 * - **Self-edges.** A retained self-edge (graph policy `selfEdges:
 *   retained` — in PHP a literal include of the file itself) is a size-1
 *   cyclic group whose representative path is `[p, p]`.
 * - **Stable identity.** Group ids (`cycle-<n>`) follow (smallest member,
 *   edge class) sort order, and the representative path is the shortest
 *   cycle from the group's lexicographically smallest member over sorted
 *   adjacency (ties break lexicographically) — byte-stable across
 *   filesystem enumeration order.
 * - **Package views.** Cross-package groups carry one id listed in every
 *   touched package's view; module counts stay per-package (each module
 *   belongs to exactly one package), so repo totals never double-count.
 *
 * Everything here is a pure function of the DependencyGraph: same graph in
 * ⇒ byte-equal groups out (SPEC §3.5).
 *
 * RawCycleGroup shape: `['edgeClass' => 'runtime'|'type-only', 'members' =>
 * list<string> (sorted), 'representativePath' => list<string> (first element
 * equals the last)]`.
 */
final class Cycles
{
    /** The versioned cycle policy (SPEC §5.4 "fixed by the (versioned) graph policy"). */
    public const CYCLE_POLICY_VERSION = '1.0.0';

    public const CYCLE_POLICY = [
        'version' => self::CYCLE_POLICY_VERSION,
        /**
         * Runtime and type-only edges form separate subgraphs; groups keep their
         * class and the two classes are scored separately (weighted downstream).
         */
        'edgeClasses' => 'runtime-and-type-only-separate',
        /** A self-edge is a size-1 cyclic group whose representative path is `[p, p]`. */
        'selfEdges' => 'size-1-groups',
        /**
         * Ids `cycle-<n>` follow (smallest member, class) order; the representative
         * path is the shortest cycle from the smallest member over sorted adjacency.
         */
        'identity' => 'sorted-members-shortest-path',
        /**
         * Cross-package groups keep one id across package views; module counts stay
         * per-package so repo totals never double-count a cross-package group.
         */
        'packageView' => 'shared-ids-per-package-modules',
    ];

    /** Deterministic string comparison (byte order; upstream code-unit order). */
    public static function compareStrings(string $a, string $b): int
    {
        return strcmp($a, $b) <=> 0;
    }

    /**
     * Sorted adjacency over `$nodes`; duplicate edges collapse, edges from
     * unknown nodes are dropped.
     *
     * @param list<string> $nodes
     * @param list<array{from: string, to: string}> $edges
     * @return array<string, list<string>>
     */
    public static function buildAdjacency(array $nodes, array $edges): array
    {
        $targets = [];
        foreach ($nodes as $node) {
            $targets[$node] = [];
        }
        foreach ($edges as $edge) {
            if (array_key_exists($edge['from'], $targets)) {
                $targets[$edge['from']][$edge['to']] = true;
            }
        }
        $adjacency = [];
        foreach ($targets as $node => $set) {
            $list = array_map('strval', array_keys($set));
            usort($list, self::compareStrings(...));
            $adjacency[(string) $node] = $list;
        }

        return $adjacency;
    }

    /**
     * All strongly connected components, each sorted, sorted by first member.
     * Nodes and adjacency are (re)sorted internally, so the result is stable
     * across input enumeration order. Singletons are included; the caller
     * decides which are cyclic. Iterative Tarjan (no recursion depth limit).
     *
     * @param list<string> $nodes
     * @param array<string, list<string>> $adjacency
     * @return list<list<string>>
     */
    public static function stronglyConnectedComponents(array $nodes, array $adjacency): array
    {
        $state = [
            'indexOf' => [],
            'lowlink' => [],
            'onStack' => [],
            'stack' => [],
            'nextIndex' => 0,
            'components' => [],
        ];
        $sorted = $nodes;
        usort($sorted, self::compareStrings(...));
        foreach ($sorted as $root) {
            if (array_key_exists($root, $state['indexOf'])) {
                continue;
            }
            self::pushNode($state, $root);
            $frames = [['node' => $root, 'child' => 0]];
            while ($frames !== []) {
                self::stepFrame($state, $adjacency, $frames);
            }
        }
        $components = $state['components'];
        usort($components, static fn(array $a, array $b): int => self::compareStrings($a[0] ?? '', $b[0] ?? ''));

        return $components;
    }

    /**
     * The representative cycle of one group: a self-loop when present, else
     * the shortest cycle from `$start` (the group's smallest member) over
     * sorted adjacency restricted to the group — deterministic, ties break
     * lexicographically.
     *
     * @param array<string, true> $members member set
     * @param array<string, list<string>> $adjacency
     * @return list<string>
     */
    public static function representativeCycle(string $start, array $members, array $adjacency): array
    {
        $startTargets = self::memberTargets($start, $members, $adjacency);
        if (in_array($start, $startTargets, true)) {
            return [$start, $start];
        }
        $predecessor = [];
        $queue = [];
        foreach ($startTargets as $target) {
            if (!array_key_exists($target, $predecessor)) {
                $predecessor[$target] = $start;
                $queue[] = $target;
            }
        }
        for ($head = 0; $head < count($queue); $head++) {
            $node = $queue[$head];
            foreach (self::memberTargets($node, $members, $adjacency) as $target) {
                if ($target === $start) {
                    return self::tracePath($predecessor, $start, $node);
                }
                if (!array_key_exists($target, $predecessor)) {
                    $predecessor[$target] = $node;
                    $queue[] = $target;
                }
            }
        }

        // Unreachable for a genuinely cyclic component: a path back to start exists.
        return [$start];
    }

    /**
     * The sorted successors of `$node` that belong to the group (`$members`).
     *
     * @param array<string, true> $members
     * @param array<string, list<string>> $adjacency
     * @return list<string>
     */
    private static function memberTargets(string $node, array $members, array $adjacency): array
    {
        return array_values(array_filter(
            $adjacency[$node] ?? [],
            static fn(string $target): bool => isset($members[$target]),
        ));
    }

    /**
     * The cyclic groups of one edge class over the graph's resolved local
     * edges (an SCC of size > 1, or a singleton carrying a self-edge).
     *
     * @param array{nodes: list<array{path: string}>, edges: list<array{from: string, typeOnly: bool, resolution: array<string, mixed>}>} $graph
     * @return list<array{edgeClass: string, members: list<string>, representativePath: list<string>}>
     */
    public static function detectClassGroups(array $graph, string $edgeClass): array
    {
        $typeOnly = $edgeClass === 'type-only';
        $pairs = [];
        $selfLoops = [];
        foreach ($graph['edges'] as $edge) {
            if ($edge['typeOnly'] === $typeOnly && $edge['resolution']['status'] === 'local') {
                $pairs[] = ['from' => $edge['from'], 'to' => $edge['resolution']['target']];
                if ($edge['from'] === $edge['resolution']['target']) {
                    $selfLoops[$edge['from']] = true;
                }
            }
        }
        $nodes = array_map(static fn(array $node): string => $node['path'], $graph['nodes']);
        $adjacency = self::buildAdjacency($nodes, $pairs);
        $groups = [];
        foreach (self::stronglyConnectedComponents($nodes, $adjacency) as $component) {
            $first = $component[0] ?? '';
            if (count($component) === 1 && !isset($selfLoops[$first])) {
                continue;
            }
            $groups[] = [
                'edgeClass' => $edgeClass,
                'members' => $component,
                'representativePath' => self::representativeCycle($first, array_fill_keys($component, true), $adjacency),
            ];
        }

        return $groups;
    }

    /**
     * Assign the next DFS index to `$node` and push it.
     *
     * @param array<string, mixed> $state
     */
    private static function pushNode(array &$state, string $node): void
    {
        $state['indexOf'][$node] = $state['nextIndex'];
        $state['lowlink'][$node] = $state['nextIndex'];
        $state['nextIndex']++;
        $state['stack'][] = $node;
        $state['onStack'][$node] = true;
    }

    /**
     * Propagate the lowlink to the parent and extract a rooted component.
     *
     * @param array<string, mixed> $state
     */
    private static function settleNode(array &$state, string $node, ?string $parent): void
    {
        if ($parent !== null) {
            $state['lowlink'][$parent] = min($state['lowlink'][$parent] ?? 0, $state['lowlink'][$node] ?? 0);
        }
        if (($state['lowlink'][$node] ?? null) !== ($state['indexOf'][$node] ?? null)) {
            return;
        }
        $component = [];
        while ($state['stack'] !== []) {
            $member = array_pop($state['stack']);
            unset($state['onStack'][$member]);
            $component[] = $member;
            if ($member === $node) {
                break;
            }
        }
        usort($component, self::compareStrings(...));
        $state['components'][] = $component;
    }

    /**
     * Deepen or retire the top DFS frame (iterative Tarjan step).
     *
     * @param array<string, mixed> $state
     * @param array<string, list<string>> $adjacency
     * @param list<array{node: string, child: int}> $frames
     */
    private static function stepFrame(array &$state, array $adjacency, array &$frames): void
    {
        $top = count($frames) - 1;
        $node = $frames[$top]['node'];
        $targets = $adjacency[$node] ?? [];
        if ($frames[$top]['child'] >= count($targets)) {
            array_pop($frames);
            $parent = $frames === [] ? null : $frames[count($frames) - 1]['node'];
            self::settleNode($state, $node, $parent);

            return;
        }
        $target = $targets[$frames[$top]['child']];
        $frames[$top]['child']++;
        if (!array_key_exists($target, $state['indexOf'])) {
            self::pushNode($state, $target);
            $frames[] = ['node' => $target, 'child' => 0];
        } elseif (isset($state['onStack'][$target])) {
            $state['lowlink'][$node] = min($state['lowlink'][$node] ?? 0, $state['indexOf'][$target] ?? 0);
        }
    }

    /**
     * Reconstruct `start → … → end` from BFS predecessors, closed back to `start`.
     *
     * @param array<string, string> $predecessor
     * @return list<string>
     */
    private static function tracePath(array $predecessor, string $start, string $end): array
    {
        $chain = [];
        $current = $end;
        while ($current !== null && $current !== $start) {
            array_unshift($chain, $current);
            $current = $predecessor[$current] ?? null;
        }

        return [$start, ...$chain, $start];
    }
}
