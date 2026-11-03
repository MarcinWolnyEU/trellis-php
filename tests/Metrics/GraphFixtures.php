<?php

declare(strict_types=1);

namespace Trellis\Tests\Metrics;

use Trellis\Contract\Finding;
use Trellis\Contract\Metric;
use Trellis\Discovery\Inventory as DiscoveryInventory;
use Trellis\Metrics\AnalyzeCycles;
use Trellis\Metrics\AnalyzeGraph;
use Trellis\Metrics\GraphResolve;
use Trellis\Metrics\GraphResolver;
use Trellis\Syntax\Inventory as SyntaxInventory;

/**
 * Shared helpers for the dependency-graph and cycle suites (the peers of
 * upstream's per-file `analyze()` / `byId()` / `projectEdges()` helpers).
 */
final class GraphFixtures
{
    /** A minimal range for hand-built sites and edges. */
    public const RANGE = ['start' => ['line' => 1], 'end' => ['line' => 1]];

    /** A root manifest mapping `App\` to `src/`. */
    public const APP_COMPOSER = '{"name": "acme/app", "autoload": {"psr-4": {"App\\\\": "src/"}}}';

    /**
     * Discover + parse + resolve the dependency graph of `$repo`.
     *
     * @return array<string, mixed>
     */
    public static function graph(string $repo): array
    {
        $source = DiscoveryInventory::discoverSourceInventory($repo);

        return AnalyzeGraph::analyzeDependencyGraph($source, SyntaxInventory::buildSyntaxInventory($source));
    }

    /**
     * Discover + parse + resolve + measure cycles over `$repo`.
     *
     * @return array<string, mixed>
     */
    public static function cycles(string $repo): array
    {
        return AnalyzeCycles::analyzeCycles(self::graph($repo));
    }

    /** The resolver over `$repo`. */
    public static function resolver(string $repo): GraphResolver
    {
        $source = DiscoveryInventory::discoverSourceInventory($repo);

        return GraphResolve::createGraphResolver($source, SyntaxInventory::buildSyntaxInventory($source));
    }

    /**
     * A hand-built reference site.
     *
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    public static function site(string $kind, ?string $specifier, array $extra = []): array
    {
        return ['kind' => $kind, 'typeOnly' => false, 'specifier' => $specifier, 'range' => self::RANGE, ...$extra];
    }

    /**
     * A hand-built literal include site.
     *
     * @return array<string, mixed>
     */
    public static function include(?int $base, string $text, string $specifier): array
    {
        return self::site('include', $specifier, ['path' => ['base' => $base, 'text' => $text]]);
    }

    /**
     * Index `$metrics` by id.
     *
     * @param list<array<string, mixed>> $metrics
     * @return array<string, array<string, mixed>>
     */
    public static function byId(array $metrics): array
    {
        $indexed = [];
        foreach ($metrics as $metric) {
            $indexed[$metric['id']] = $metric;
        }

        return $indexed;
    }

    /**
     * Edges projected to their comparable shape (range dropped).
     *
     * @param list<array<string, mixed>> $edges
     * @return list<array<string, mixed>>
     */
    public static function projectEdges(array $edges): array
    {
        return array_map(static fn(array $edge): array => [
            'from' => $edge['from'],
            'kind' => $edge['kind'],
            'typeOnly' => $edge['typeOnly'],
            'specifier' => $edge['specifier'],
            'resolution' => $edge['resolution'],
        ], $edges);
    }

    /**
     * Every emitted metric and finding satisfies the contract schemas (SPEC §6).
     *
     * @param array{metrics: list<array<string, mixed>>, findings: list<array<string, mixed>>} $analysis
     */
    public static function assertContractValid(array $analysis): void
    {
        foreach ($analysis['metrics'] as $metric) {
            Metric::metricValue()->parse($metric);
        }
        foreach ($analysis['findings'] as $finding) {
            Finding::finding()->parse($finding);
        }
    }

    /** A one-line class declaration file in namespace `App` (every reference sits on line 3). */
    public static function appClass(string $name, string $members): string
    {
        return "<?php\nnamespace App;\nfinal class {$name} { {$members} }\n";
    }
}
