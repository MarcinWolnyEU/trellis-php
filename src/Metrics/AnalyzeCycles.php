<?php

declare(strict_types=1);

namespace Trellis\Metrics;

/**
 * Port of src/metrics/analyze-cycles.ts — import-cycle analysis over the
 * resolved dependency graph (SPEC §5.4, trellis-cbde).
 *
 * {@see self::analyzeCycles()} consumes the DependencyGraphAnalysis of
 * {@see AnalyzeGraph::analyzeDependencyGraph()} and reports **complete
 * cyclic module groups** (strongly connected components, never
 * first-cycle-only) under the versioned {@see Cycles::CYCLE_POLICY}. The
 * metric ids and the finding kind keep upstream's `import-cycle` name
 * although PHP modules depend on each other through symbol references and
 * includes rather than imports:
 *
 * - groups carry their edge class (`runtime` / `type-only` — computed over
 *   separate subgraphs and scored separately), sorted members, the touched
 *   packages, and a deterministic representative path;
 * - per-package views list the groups touching each package by shared id —
 *   cross-package cycles appear in every affected package's view while
 *   module counts stay per-package, so the repo-level affected-module total
 *   (the union over all groups) never double-counts;
 * - contract metrics `import-cycle.groups` (count, split by class in
 *   `detail`), `import-cycle.modules` (affected-module union), and
 *   `import-cycle.density` (affected modules / graph nodes, a ratio of
 *   compatible quantities), plus one located `import-cycle` finding per
 *   group.
 *
 * State rules (SPEC §3.3):
 *
 * - Counts are always finite (`0` when acyclic) → `complete` on a complete
 *   graph. The density is `not-applicable` only for a node-free graph (a 0/0
 *   ratio is meaningless).
 * - Unresolved graph coverage accompanies the results: when the dependency
 *   graph is `incomplete` (unresolved edges or parse diagnostics), every
 *   cycle metric is `incomplete` with the partial values measured over the
 *   resolved edges and a reason carrying the graph's own incompleteness
 *   reasons; `detail.unresolvedEdges` keeps the unresolved-edge count
 *   machine-readable. An incomplete graph never yields an apparently clean
 *   cycle result.
 *
 * Determinism (SPEC §3.5): group ids and representative paths derive from
 * sorted members and sorted adjacency only, so the analysis is byte-stable
 * across filesystem enumeration order. The analysis never reads files and
 * never scores.
 *
 * Shapes:
 *
 * - CycleGroup `['id' => 'cycle-<n>', 'edgeClass' => 'runtime'|'type-only',
 *   'members' => list<string>, 'packages' => list<string>,
 *   'representativePath' => list<string>]`;
 * - PackageCycleView `['packagePath' => string, 'modules' => int,
 *   'affectedModules' => int, 'groups' => list<string>]`;
 * - CycleAnalysis `['policyVersion' => string, 'groups' => list<CycleGroup>,
 *   'packages' => list<PackageCycleView>, 'affectedModules' => int,
 *   'metrics' => list<MetricValue> (sorted by id), 'findings' =>
 *   list<Finding> (one `import-cycle` per group, in id order)]`.
 *
 * @phpstan-import-type DependencyGraph from AnalyzeGraph
 */
final class AnalyzeCycles
{
    /**
     * Measure the cycles of a resolved dependency graph (see the class
     * docblock for the outputs and state rules). Pure function of the
     * analysis: never reads files, never re-parses, never scores.
     *
     * @param array{graph: DependencyGraph, metrics: list<array<string, mixed>>, findings: list<array<string, mixed>>} $analysis
     * @return array{policyVersion: string, groups: list<array<string, mixed>>, packages: list<array<string, mixed>>, affectedModules: int, metrics: list<array<string, mixed>>, findings: list<array<string, mixed>>}
     */
    public static function analyzeCycles(array $analysis): array
    {
        $graph = $analysis['graph'];
        $groups = self::buildGroups($graph);
        $affected = self::countAffected($groups);
        $reason = self::graphIncompleteness($analysis);

        return [
            'policyVersion' => Cycles::CYCLE_POLICY_VERSION,
            'groups' => $groups,
            'packages' => self::packageViews($graph, $groups),
            'affectedModules' => $affected['all'],
            'metrics' => self::cycleMetrics($graph, $groups, $affected, $reason),
            'findings' => array_map(static fn(array $group): array => self::cycleFinding($graph, $group), $groups),
        ];
    }

    /**
     * Detect both classes' raw groups and assign stable ids + package lists.
     *
     * @param DependencyGraph $graph
     * @return list<array{id: string, edgeClass: string, members: list<string>, packages: list<string>, representativePath: list<string>}>
     */
    private static function buildGroups(array $graph): array
    {
        $raws = [...Cycles::detectClassGroups($graph, 'runtime'), ...Cycles::detectClassGroups($graph, 'type-only')];
        usort($raws, static fn(array $a, array $b): int => Cycles::compareStrings($a['members'][0] ?? '', $b['members'][0] ?? '')
            ?: Cycles::compareStrings($a['edgeClass'], $b['edgeClass']));
        $packageOf = [];
        foreach ($graph['nodes'] as $node) {
            $packageOf[$node['path']] = $node['packagePath'];
        }
        $groups = [];
        foreach ($raws as $index => $raw) {
            $packages = [];
            foreach ($raw['members'] as $member) {
                $packages[$packageOf[$member] ?? ''] = true;
            }
            $packageList = array_map('strval', array_keys($packages));
            usort($packageList, Cycles::compareStrings(...));
            $groups[] = [
                'id' => 'cycle-' . ($index + 1),
                'edgeClass' => $raw['edgeClass'],
                'members' => $raw['members'],
                'packages' => $packageList,
                'representativePath' => $raw['representativePath'],
            ];
        }

        return $groups;
    }

    /**
     * Union counts: each module counts once overall and once per class.
     *
     * @param list<array<string, mixed>> $groups
     * @return array{all: int, runtime: int, typeOnly: int}
     */
    private static function countAffected(array $groups): array
    {
        $all = [];
        $byClass = ['runtime' => [], 'type-only' => []];
        foreach ($groups as $group) {
            foreach ($group['members'] as $member) {
                $all[$member] = true;
                $byClass[$group['edgeClass']][$member] = true;
            }
        }

        return ['all' => count($all), 'runtime' => count($byClass['runtime']), 'typeOnly' => count($byClass['type-only'])];
    }

    /**
     * Per-package views; only packages touched by at least one group appear.
     *
     * @param array<string, mixed> $graph
     * @param list<array<string, mixed>> $groups
     * @return list<array{packagePath: string, modules: int, affectedModules: int, groups: list<string>}>
     */
    private static function packageViews(array $graph, array $groups): array
    {
        $totals = [];
        $packageOf = [];
        foreach ($graph['nodes'] as $node) {
            $totals[$node['packagePath']] = ($totals[$node['packagePath']] ?? 0) + 1;
            $packageOf[$node['path']] = $node['packagePath'];
        }
        $affected = [];
        $groupIds = [];
        foreach ($groups as $group) {
            foreach ($group['packages'] as $package) {
                $groupIds[$package][] = $group['id'];
            }
            foreach ($group['members'] as $member) {
                $affected[$packageOf[$member] ?? ''][$member] = true;
            }
        }
        $packages = array_map('strval', array_keys($groupIds));
        usort($packages, Cycles::compareStrings(...));

        return array_map(static fn(string $package): array => [
            'packagePath' => $package,
            'modules' => $totals[$package] ?? 0,
            'affectedModules' => count($affected[$package] ?? []),
            'groups' => $groupIds[$package] ?? [],
        ], $packages);
    }

    /**
     * The shared incompleteness reason, when the underlying graph is incomplete (SPEC §3.3).
     *
     * @param array{graph: array<string, mixed>, metrics: list<array<string, mixed>>} $analysis
     */
    private static function graphIncompleteness(array $analysis): ?string
    {
        if ($analysis['graph']['completeness'] !== 'incomplete') {
            return null;
        }
        $distinct = [];
        foreach ($analysis['metrics'] as $metric) {
            if ($metric['state'] === 'incomplete' && isset($metric['reason'])) {
                $distinct[$metric['reason']] = true;
            }
        }

        return $distinct === []
            ? 'the dependency graph is incomplete'
            : 'dependency graph incomplete: ' . implode('; ', array_map('strval', array_keys($distinct)));
    }

    /**
     * State + partial value under the documented state rules.
     *
     * @return array<string, mixed>
     */
    private static function stateAndValue(int|float $value, ?string $reason): array
    {
        return $reason === null
            ? ['state' => 'complete', 'value' => $value]
            : ['state' => 'incomplete', 'value' => $value, 'reason' => $reason];
    }

    /**
     * The density over the compatible denominator (graph nodes).
     *
     * @return array<string, mixed>
     */
    private static function densityMetric(int $nodes, int $affected, ?string $reason): array
    {
        if ($nodes === 0) {
            return ['id' => 'import-cycle.density', 'unit' => 'ratio', 'state' => 'not-applicable'];
        }

        return [
            'id' => 'import-cycle.density',
            'unit' => 'ratio',
            ...self::stateAndValue(Erosion::roundTo($affected / $nodes, 6), $reason),
            'numerator' => $affected,
            'denominator' => $nodes,
        ];
    }

    /**
     * Emit the cycle metric set, sorted by id.
     *
     * @param array<string, mixed> $graph
     * @param list<array<string, mixed>> $groups
     * @param array{all: int, runtime: int, typeOnly: int} $affected
     * @return list<array<string, mixed>>
     */
    private static function cycleMetrics(array $graph, array $groups, array $affected, ?string $reason): array
    {
        $runtime = count(array_filter($groups, static fn(array $group): bool => $group['edgeClass'] === 'runtime'));
        $unresolvedEdges = count(array_filter(
            $graph['edges'],
            static fn(array $edge): bool => $edge['resolution']['status'] === 'unresolved',
        ));
        $metrics = [
            [
                'id' => 'import-cycle.groups',
                'unit' => 'count',
                ...self::stateAndValue(count($groups), $reason),
                'detail' => [
                    'runtime' => $runtime,
                    'typeOnly' => count($groups) - $runtime,
                    'policyVersion' => Cycles::CYCLE_POLICY_VERSION,
                    'unresolvedEdges' => $unresolvedEdges,
                ],
            ],
            [
                'id' => 'import-cycle.modules',
                'unit' => 'count',
                ...self::stateAndValue($affected['all'], $reason),
                'detail' => ['runtime' => $affected['runtime'], 'typeOnly' => $affected['typeOnly']],
            ],
            self::densityMetric(count($graph['nodes']), $affected['all'], $reason),
        ];
        usort($metrics, static fn(array $a, array $b): int => Cycles::compareStrings($a['id'], $b['id']));

        return $metrics;
    }

    /**
     * The range locating a group: the first edge of its representative path.
     *
     * @param array<string, mixed> $graph
     * @param array<string, mixed> $group
     * @return array<string, mixed>
     */
    private static function findingRange(array $graph, array $group): array
    {
        $from = $group['representativePath'][0] ?? '';
        $to = $group['representativePath'][1] ?? $from;
        $typeOnly = $group['edgeClass'] === 'type-only';
        foreach ($graph['edges'] as $edge) {
            if (
                $edge['from'] === $from
                && $edge['typeOnly'] === $typeOnly
                && $edge['resolution']['status'] === 'local'
                && $edge['resolution']['target'] === $to
            ) {
                return $edge['range'];
            }
        }

        return ['start' => ['line' => 1], 'end' => ['line' => 1]];
    }

    /**
     * One `import-cycle` finding per group (SPEC §6.2).
     *
     * @param array<string, mixed> $graph
     * @param array<string, mixed> $group
     * @return array<string, mixed>
     */
    private static function cycleFinding(array $graph, array $group): array
    {
        return [
            'kind' => 'import-cycle',
            'path' => $group['representativePath'][0] ?? '',
            'range' => self::findingRange($graph, $group),
            'summary' => sprintf(
                '%s import cycle over %d module(s): %s',
                $group['edgeClass'],
                count($group['members']),
                implode(' → ', $group['representativePath']),
            ),
            'facts' => [
                'group' => $group['id'],
                'edgeClass' => $group['edgeClass'],
                'members' => count($group['members']),
                'packages' => $group['packages'],
                'representativePath' => $group['representativePath'],
            ],
        ];
    }
}
