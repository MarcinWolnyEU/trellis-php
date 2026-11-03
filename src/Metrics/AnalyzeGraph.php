<?php

declare(strict_types=1);

namespace Trellis\Metrics;

use Trellis\Discovery\SourceInventory;
use Trellis\Syntax\SyntaxInventory;

/**
 * Port of src/metrics/analyze-graph.ts — dependency-graph analysis over the
 * shared syntax inventory (SPEC §5.4, trellis-d214; conventions §6.5).
 *
 * {@see self::analyzeDependencyGraph()} resolves every reference site of
 * every classified file ({@see GraphImports::collectImportSites()} over the
 * one shared parse; {@see GraphResolve::createGraphResolver()} over local
 * files/configuration only) into the typed, versioned DependencyGraph (see
 * {@see GraphTypes}) — the graph foundation cycle measurement consumes.
 *
 * Edges are aggregated per file: all references of one file to the same
 * resolved target (local or out-of-scope file, external name) — or to the
 * same unresolved symbol/include path — form **one** edge, runtime when any
 * of its references is runtime, located at its first reference of that
 * class. A non-literal include is always its own edge.
 *
 * Contract outputs:
 *
 * - `graph.files` — node count (every classified file), always `complete`.
 * - `graph.edges.local` — resolved intra-workspace edges; `detail` splits
 *   out `typeOnly` and `includes` and counts `outOfScope` edges (resolved to
 *   real files outside the classified scope).
 * - `graph.edges.external` — external edges; `detail.packages` counts the
 *   distinct external names. Externals are recorded, never resolved into
 *   (versioned policy `externalPackages: recorded-never-resolved`).
 * - `graph.edges.unresolved` — local-intent edges that failed to resolve;
 *   `incomplete` with the count and a reason when non-zero (SPEC §3.3:
 *   unresolved references are an incompleteness cause).
 *
 * State rules (SPEC §3.3): files with parse diagnostics may hide reference
 * sites, so their presence makes every edge metric `incomplete` with partial
 * values and a reason naming the affected file count; `graph.files` stays
 * `complete` (the nodes are known).
 *
 * One `graph.unresolved-import` finding (upstream kind, kept although PHP has
 * no imports) per unresolved edge carries the exact location, specifier,
 * kind, and machine-checkable reason. Determinism: nodes follow the (sorted)
 * inventory, edges follow source order within each file, and every
 * aggregate is sorted — same tree in ⇒ byte-equal graph out (SPEC §3.5).
 *
 * @phpstan-import-type ImportSite from GraphImports
 * @phpstan-import-type GraphResolution from GraphResolver
 * @phpstan-type GraphEdge array{from: string, kind: string, typeOnly: bool, specifier: ?string, range: array{start: array{line: int, column: int}, end: array{line: int, column: int}}, resolution: GraphResolution}
 * @phpstan-type DependencyGraph array{policyVersion: string, root: string, nodes: list<array{path: string, packagePath: string, sourceSet: string}>, edges: list<GraphEdge>, externals: list<array{name: string, edges: int}>, configs: list<array{path: string, status: string}>, completeness: string}
 */
final class AnalyzeGraph
{
    /**
     * Resolve the workspace's dependency graph (see the class docblock for
     * the outputs and state rules). Resolution touches local files and
     * configuration only — never the network, never `vendor/`.
     *
     * @return array{graph: DependencyGraph, metrics: list<array<string, mixed>>, findings: list<array<string, mixed>>}
     */
    public static function analyzeDependencyGraph(SourceInventory $source, SyntaxInventory $syntax): array
    {
        $resolver = GraphResolve::createGraphResolver($source, $syntax);
        $edges = [];
        $nodes = [];
        $diagnosticFiles = 0;
        foreach ($syntax->files as $file) {
            $nodes[] = ['path' => $file->path, 'packagePath' => $file->packagePath, 'sourceSet' => $file->sourceSet];
            foreach (self::fileEdges($file->path, GraphImports::collectImportSites($file->sourceFile), $resolver) as $edge) {
                $edges[] = $edge;
            }
            if ($file->diagnostics !== []) {
                $diagnosticFiles++;
            }
        }
        $graph = [
            'policyVersion' => GraphTypes::GRAPH_POLICY_VERSION,
            'root' => $syntax->root,
            'nodes' => $nodes,
            'edges' => $edges,
            'externals' => self::externalPackages($edges),
            'configs' => $resolver->configs(),
            'completeness' => 'complete',
        ];
        $metrics = self::graphMetrics($graph, $diagnosticFiles);
        foreach ($metrics as $metric) {
            if ($metric['state'] === 'incomplete') {
                $graph['completeness'] = 'incomplete';
            }
        }

        return ['graph' => $graph, 'metrics' => $metrics, 'findings' => self::unresolvedFindings($edges)];
    }

    /**
     * Resolve and aggregate one file's sites into edges (see the class docblock).
     *
     * @param list<ImportSite> $sites
     * @return list<GraphEdge>
     */
    private static function fileEdges(string $from, array $sites, GraphResolver $resolver): array
    {
        /** @var array<string, array{first: int, runtime: ?int}> $groups */
        $groups = [];
        $resolutions = [];
        foreach ($sites as $index => $site) {
            $resolution = $resolver->resolve($from, $site);
            if ($resolution === null) {
                continue;
            }
            $resolutions[$index] = $resolution;
            $key = self::groupKey($site, $resolution, $index);
            if (!isset($groups[$key])) {
                $groups[$key] = ['first' => $index, 'runtime' => null];
            }
            if (!$site['typeOnly'] && $groups[$key]['runtime'] === null) {
                $groups[$key]['runtime'] = $index;
            }
        }
        $edges = [];
        foreach ($groups as $group) {
            $representative = $group['runtime'] ?? $group['first'];
            $site = $sites[$representative];
            $edges[$representative] = [
                'from' => $from,
                'kind' => $site['kind'],
                'typeOnly' => $group['runtime'] === null,
                'specifier' => $site['specifier'],
                'range' => $site['range'],
                'resolution' => $resolutions[$representative],
            ];
        }
        ksort($edges);

        return array_values($edges);
    }

    /**
     * Aggregation key: the resolved target/name, or the unresolved symbol or
     * include path; a non-literal include is unique per site.
     *
     * @param array<string, mixed> $site
     * @param array<string, string> $resolution
     */
    private static function groupKey(array $site, array $resolution, int $index): string
    {
        return match ($resolution['status']) {
            'local', 'out-of-scope' => $resolution['status'] . "\0" . $resolution['target'],
            'external' => "external\0" . $resolution['packageName'],
            default => $site['specifier'] === null
                ? "unresolved\0#" . $index
                : "unresolved\0" . $site['kind'] . "\0" . $site['specifier'] . "\0" . $resolution['reason'],
        };
    }

    /**
     * Distinct external names with edge counts, sorted by name.
     *
     * @param list<array<string, mixed>> $edges
     * @return list<array{name: string, edges: int}>
     */
    private static function externalPackages(array $edges): array
    {
        $counts = [];
        foreach ($edges as $edge) {
            if ($edge['resolution']['status'] === 'external') {
                $name = $edge['resolution']['packageName'];
                $counts[$name] = ($counts[$name] ?? 0) + 1;
            }
        }
        $names = array_map('strval', array_keys($counts));
        usort($names, strcmp(...));

        return array_map(static fn(string $name): array => ['name' => $name, 'edges' => $counts[$name]], $names);
    }

    /** The shared incompleteness reason, when any (SPEC §3.3). */
    private static function incompletenessReason(int $unresolved, int $diagnosticFiles): ?string
    {
        $parts = [];
        if ($unresolved > 0) {
            $parts[] = "{$unresolved} local dependency edge(s) could not be resolved";
        }
        if ($diagnosticFiles > 0) {
            $parts[] = "{$diagnosticFiles} file(s) produced parse diagnostics; their references may be missing";
        }

        return $parts === [] ? null : implode('; ', $parts);
    }

    /**
     * One metric's state + optional value under the documented state rules.
     *
     * @return array<string, mixed>
     */
    private static function stateAndValue(int $value, ?string $reason): array
    {
        return $reason === null
            ? ['state' => 'complete', 'value' => $value]
            : ['state' => 'incomplete', 'value' => $value, 'reason' => $reason];
    }

    /**
     * @param list<array<string, mixed>> $edges
     */
    private static function countBy(array $edges, callable $keep): int
    {
        return count(array_filter($edges, $keep));
    }

    /**
     * Emit the graph metric set, sorted by id.
     *
     * @param array{policyVersion: string, nodes: list<array<string, string>>, edges: list<array<string, mixed>>, externals: list<array{name: string, edges: int}>} $graph
     * @return list<array<string, mixed>>
     */
    private static function graphMetrics(array $graph, int $diagnosticFiles): array
    {
        $edges = $graph['edges'];
        $unresolved = self::countBy($edges, static fn(array $e): bool => $e['resolution']['status'] === 'unresolved');
        $localReason = self::incompletenessReason(0, $diagnosticFiles);
        $unresolvedReason = self::incompletenessReason($unresolved, $diagnosticFiles);
        $local = array_values(array_filter($edges, static fn(array $e): bool => $e['resolution']['status'] === 'local'));
        $metrics = [
            ['id' => 'graph.files', 'unit' => 'count', 'state' => 'complete', 'value' => count($graph['nodes'])],
            [
                'id' => 'graph.edges.local',
                'unit' => 'count',
                ...self::stateAndValue(count($local), $localReason),
                'detail' => [
                    'typeOnly' => self::countBy($local, static fn(array $e): bool => $e['typeOnly']),
                    'includes' => self::countBy($local, static fn(array $e): bool => $e['kind'] === 'include'),
                    'outOfScope' => self::countBy($edges, static fn(array $e): bool => $e['resolution']['status'] === 'out-of-scope'),
                ],
            ],
            [
                'id' => 'graph.edges.external',
                'unit' => 'count',
                ...self::stateAndValue(
                    self::countBy($edges, static fn(array $e): bool => $e['resolution']['status'] === 'external'),
                    $localReason,
                ),
                'detail' => ['packages' => count($graph['externals'])],
            ],
            [
                'id' => 'graph.edges.unresolved',
                'unit' => 'count',
                ...self::stateAndValue($unresolved, $unresolvedReason),
                'detail' => ['policyVersion' => $graph['policyVersion']],
            ],
        ];
        usort($metrics, static fn(array $a, array $b): int => strcmp($a['id'], $b['id']) <=> 0);

        return $metrics;
    }

    /**
     * One `graph.unresolved-import` finding per unresolved edge (SPEC §6.2), in edge order.
     *
     * @param list<array<string, mixed>> $edges
     * @return list<array<string, mixed>>
     */
    private static function unresolvedFindings(array $edges): array
    {
        $findings = [];
        foreach ($edges as $edge) {
            if ($edge['resolution']['status'] !== 'unresolved') {
                continue;
            }
            $findings[] = [
                'kind' => 'graph.unresolved-import',
                'path' => $edge['from'],
                'range' => $edge['range'],
                'summary' => sprintf(
                    "unresolved %s '%s': %s",
                    $edge['kind'],
                    $edge['specifier'] ?? '(non-literal)',
                    $edge['resolution']['detail'],
                ),
                'facts' => [
                    'specifier' => $edge['specifier'],
                    'edgeKind' => $edge['kind'],
                    'typeOnly' => $edge['typeOnly'],
                    'reason' => $edge['resolution']['reason'],
                ],
            ];
        }

        return $findings;
    }
}
