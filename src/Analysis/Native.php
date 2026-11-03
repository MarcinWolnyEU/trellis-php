<?php

declare(strict_types=1);

namespace Trellis\Analysis;

use LogicException;
use Trellis\Contract\CloneEvidence;
use Trellis\Discovery\SourceInventory;
use Trellis\Metrics\Analyze;
use Trellis\Metrics\AnalyzeCycles;
use Trellis\Metrics\AnalyzeDuplication;
use Trellis\Metrics\AnalyzeGraph;
use Trellis\Metrics\Duplication;
use Trellis\Metrics\DuplicationWork;
use Trellis\Safeguards\Inspect;
use Trellis\Syntax\SyntaxInventory;

/**
 * Port of src/analysis/native.ts — wrapped native analyzers and the audited
 * native registry (SPEC §16, plan `pl-43c5` step 3 — trellis-cb51).
 *
 * Each wrapper calls **one existing analyzer unchanged** — same algorithm,
 * same thresholds, same source-set boundaries, same finding order (AC1) — and
 * returns the complete native product plus its step-2 typed contract result:
 * provider identity, analysis identity, observed coverage, metrics, findings,
 * and — where they exist — the typed internal products (`products.graph`,
 * `products.clones`) downstream analyzers consume in process. ASTs and
 * internal caches never serialize as evidence (AC2); use
 * {@see Result::toContractResult()} for the report-shaped minimum.
 *
 * The declared seam (AC2): `trellis.import-cycles` declares
 * `trellis.dependency-graph` as its prerequisite, and the cycle wrapper
 * consumes the graph wrapper's *run* — product, selection, and coverage — so
 * the dependency is typed, not re-derived.
 *
 * Safeguard separation (AC3, §3.2/§5.5): the safeguard inspection is
 * registered (addressable by id) but declares **no metrics** — it produces a
 * configuration-evidence panel that can never enter the scored measurement
 * set ({@see Registry::requiredForScoring()} cannot derive it), and its run
 * carries no measured analysis result: the §16.2 analysis identity selects
 * *source* files, which a configuration inspection over non-source surfaces
 * honestly cannot claim.
 *
 * The registry is built from explicit registrations below — no arbitrary
 * class loading. Audit orchestration ({@see \Trellis\Audit\Audit}) consumes
 * these runs.
 *
 * PHP: upstream's `NATIVE_REGISTRY` constant is {@see self::nativeRegistry()}
 * (validated once, memoized — PHP constants cannot hold objects).
 *
 * @phpstan-import-type DependencyGraph from AnalyzeGraph
 * @phpstan-type MeasuredAnalysis array{metrics: list<array<string, mixed>>, findings: list<array<string, mixed>>}
 * @phpstan-type DependencyGraphAnalysis array{graph: DependencyGraph, metrics: list<array<string, mixed>>, findings: list<array<string, mixed>>}
 * @phpstan-type SafeguardInspection array{results: list<array{id: string, evidence: string, locations: list<array<string, mixed>>, notes?: string}>, findings: list<array<string, mixed>>}
 */
final class Native
{
    /** Supported native analyzer ids, sorted (the registry's addressable surface). */
    public const NATIVE_ANALYZER_IDS = [
        'trellis.complexity',
        'trellis.dependency-graph',
        'trellis.duplication',
        'trellis.import-cycles',
        'trellis.safeguards',
    ];

    /** The duplication engine's provider options (engine + work-accounting revision). */
    public const DUPLICATION_NATIVE_OPTIONS = ['engine' => 'suffix-array-lcp', 'work-accounting' => 'v2'];

    /** The complexity analyzer's metric ids (mirrors `analyzeComplexity` output, sorted). */
    private const COMPLEXITY_METRICS = [
        'complexity.cc.max.production',
        'complexity.cc.max.test',
        'complexity.cc.p50.production',
        'complexity.cc.p50.test',
        'complexity.cc.p90.production',
        'complexity.cc.p90.test',
        'complexity.functions.production',
        'complexity.functions.test',
        'complexity.nesting.max.production',
        'complexity.nesting.max.test',
        'erosion.eroded-count.production',
        'erosion.eroded-count.test',
        'erosion.eroded-share.production',
        'erosion.eroded-share.test',
        'erosion.mass.production',
        'erosion.mass.test',
    ];

    /** The duplication analyzer's metric ids (mirrors `analyzeDuplication` output, sorted). */
    private const DUPLICATION_METRICS = [
        'duplication.density.production',
        'duplication.density.test',
        'duplication.duplicated-lines.production',
        'duplication.duplicated-lines.test',
        'duplication.groups.production',
        'duplication.groups.test',
    ];

    /** The dependency-graph analyzer's metric ids (mirrors its output, sorted). */
    private const GRAPH_METRICS = [
        'graph.edges.external',
        'graph.edges.local',
        'graph.edges.unresolved',
        'graph.files',
    ];

    /** The import-cycle analyzer's metric ids (mirrors its output, sorted). */
    private const CYCLE_METRICS = [
        'import-cycle.density',
        'import-cycle.groups',
        'import-cycle.modules',
    ];

    private static ?NativeRegistry $registry = null;

    /**
     * The audited native registry: every supported analyzer, validated at
     * first use (upstream `NATIVE_REGISTRY`).
     */
    public static function nativeRegistry(): NativeRegistry
    {
        return self::$registry ??= Registry::buildNativeRegistry([
            [
                'identity' => Provenance::nativeAnalyzerIdentity('trellis.complexity', 'shared-parse'),
                'capabilities' => ['complexity'],
                'metrics' => self::COMPLEXITY_METRICS,
                'requires' => [],
            ],
            [
                'identity' => Provenance::nativeAnalyzerIdentity(
                    'trellis.duplication',
                    'shared-parse',
                    self::DUPLICATION_NATIVE_OPTIONS,
                ),
                'capabilities' => ['duplication'],
                'metrics' => self::DUPLICATION_METRICS,
                'requires' => [],
            ],
            [
                'identity' => Provenance::nativeAnalyzerIdentity('trellis.dependency-graph', 'shared-parse'),
                'capabilities' => ['dependency-graph'],
                'metrics' => self::GRAPH_METRICS,
                'requires' => [],
            ],
            [
                'identity' => Provenance::nativeAnalyzerIdentity('trellis.import-cycles', 'graph'),
                'capabilities' => ['import-cycles'],
                'metrics' => self::CYCLE_METRICS,
                'requires' => ['trellis.dependency-graph'],
            ],
            [
                'identity' => Provenance::nativeAnalyzerIdentity('trellis.safeguards', 'configuration-inspection'),
                'capabilities' => ['safeguards'],
                'metrics' => [],
                'requires' => [],
            ],
        ]);
    }

    /**
     * The native analyses the current scoring catalog requires (AC3): owners
     * of catalog metric ids plus transitive prerequisites. The safeguard
     * inspection is never among them.
     *
     * @return list<string>
     */
    public static function nativeScoringRequiredIds(): array
    {
        return Registry::requiredForScoring(self::nativeRegistry());
    }

    /**
     * Wrap {@see Analyze::analyzeComplexity()} unchanged: complexity &
     * structural erosion over the shared parse, measured production/test sets,
     * in their original order.
     *
     * @return NativeAnalysisRun<MeasuredAnalysis>
     */
    public static function runComplexityAnalysis(SyntaxInventory $syntax): NativeAnalysisRun
    {
        $product = Analyze::analyzeComplexity($syntax);
        $scope = Provenance::nativeScope($syntax, Provenance::MEASURED_SOURCE_SETS);

        return new NativeAnalysisRun($product, [
            'provider' => Provenance::nativeAnalyzerIdentity('trellis.complexity', 'shared-parse'),
            ...self::scopeFields($scope),
            'analysis' => Provenance::nativeAnalysisIdentity($scope, $syntax->parserVersion, $syntax->phpVersion),
            'metrics' => $product['metrics'],
            'findings' => $product['findings'],
        ]);
    }

    /**
     * Wrap {@see AnalyzeDuplication::analyzeDuplication()} unchanged:
     * normalized-token clone detection per measured source set under the
     * supplied (or default) resource budget, with groups in their original
     * order. The budget is recorded as trellis-owned declarative options in
     * the analysis identity.
     *
     * @param array{budget?: array{maxTokens: int, maxMatchWork: int}} $options
     * @return NativeAnalysisRun<MeasuredAnalysis>
     */
    public static function runDuplicationAnalysis(SyntaxInventory $syntax, array $options = []): NativeAnalysisRun
    {
        $product = AnalyzeDuplication::analyzeDuplication($syntax, $options);
        $scope = Provenance::nativeScope($syntax, Provenance::MEASURED_SOURCE_SETS);
        $budget = $options['budget'] ?? Duplication::DEFAULT_DUPLICATION_BUDGET;
        $limits = DuplicationWork::DUPLICATION_LIMITS;
        $groups = [
            ...self::scopeGroups($product['scopes']['production']),
            ...self::scopeGroups($product['scopes']['test']),
        ];

        return new NativeAnalysisRun($product, [
            'provider' => Provenance::nativeAnalyzerIdentity(
                'trellis.duplication',
                'shared-parse',
                self::DUPLICATION_NATIVE_OPTIONS,
            ),
            ...self::scopeFields($scope),
            'analysis' => Provenance::nativeAnalysisIdentity($scope, $syntax->parserVersion, $syntax->phpVersion, [
                'max-tokens' => $budget['maxTokens'],
                'max-match-work' => $budget['maxMatchWork'],
                'work-accounting' => 'v2',
                'max-streams' => $limits['maxStreams'],
                'max-working-cells' => $limits['maxWorkingCells'],
                'max-groups' => $limits['maxGroups'],
                'max-occurrences' => $limits['maxOccurrences'],
            ]),
            'metrics' => $product['metrics'],
            'findings' => $product['findings'],
            'cloneEvidence' => self::cloneGroupEvidence($groups),
            'products' => ['clones' => ['groups' => $groups]],
        ]);
    }

    /**
     * Wrap {@see AnalyzeGraph::analyzeDependencyGraph()} unchanged: symbol
     * reference resolution over the shared parse, every classified file (all
     * source sets) in its original order. The graph is exposed as the typed
     * internal product (AC2) for the cycle wrapper and downstream consumers.
     *
     * @return NativeAnalysisRun<DependencyGraphAnalysis>
     */
    public static function runDependencyGraphAnalysis(SourceInventory $source, SyntaxInventory $syntax): NativeAnalysisRun
    {
        $product = AnalyzeGraph::analyzeDependencyGraph($source, $syntax);
        $scope = Provenance::nativeScope($syntax, Provenance::ALL_SOURCE_SETS);

        return new NativeAnalysisRun($product, [
            'provider' => Provenance::nativeAnalyzerIdentity('trellis.dependency-graph', 'shared-parse'),
            ...self::scopeFields($scope),
            'analysis' => Provenance::nativeAnalysisIdentity($scope, $syntax->parserVersion, $syntax->phpVersion),
            'metrics' => $product['metrics'],
            'findings' => $product['findings'],
            'products' => [
                'graph' => ['nodes' => $product['graph']['nodes'], 'edges' => $product['graph']['edges']],
            ],
        ]);
    }

    /**
     * Wrap {@see AnalyzeCycles::analyzeCycles()} unchanged: complete cyclic
     * groups over the resolved dependency graph, in their original order.
     * Consumes the graph wrapper's run (the declared prerequisite) and records
     * exactly the inputs that run carried — the same selection, coverage, and
     * degradation state the graph observed.
     *
     * @param NativeAnalysisRun<DependencyGraphAnalysis> $graph
     * @return NativeAnalysisRun<MeasuredAnalysis>
     */
    public static function runImportCycleAnalysis(NativeAnalysisRun $graph): NativeAnalysisRun
    {
        $product = AnalyzeCycles::analyzeCycles($graph->product);
        $result = [
            'provider' => Provenance::nativeAnalyzerIdentity('trellis.import-cycles', 'graph'),
            'state' => $graph->result['state'],
            'analysis' => $graph->result['analysis'],
            'observedCoverage' => $graph->result['observedCoverage'],
        ];
        if (array_key_exists('reason', $graph->result)) {
            $result['reason'] = $graph->result['reason'];
        }
        $result['metrics'] = $product['metrics'];
        $result['findings'] = $product['findings'];

        return new NativeAnalysisRun($product, $result);
    }

    /**
     * Wrap {@see Inspect::inspectSafeguards()} unchanged: the non-scoring
     * configuration panel (§5.5) — results in fixed id order plus
     * broken-reference findings. Carries no measured analysis result (see the
     * class docblock, AC3).
     *
     * @return NativeInspectionRun<SafeguardInspection>
     */
    public static function runSafeguardInspection(string $root): NativeInspectionRun
    {
        return new NativeInspectionRun(Inspect::inspectSafeguards($root));
    }

    /**
     * Fold a scope's outcome into the shared result fields (state, coverage,
     * reason) — upstream's spread order `state, observedCoverage, reason?`.
     *
     * @return array<string, mixed>
     */
    private static function scopeFields(NativeScope $scope): array
    {
        $outcome = $scope->outcome;
        $fields = ['state' => $outcome['state'], 'observedCoverage' => $outcome['observedCoverage']];
        if (array_key_exists('reason', $outcome)) {
            $fields['reason'] = $outcome['reason'];
        }

        return $fields;
    }

    /**
     * One duplication scope's clone groups (`DuplicationScope.groups`, a list
     * of CloneGroups — the scope itself is an untyped map in the duplication
     * product). A scope without a group list is a duplication contract
     * violation, never silently read as "no clones".
     *
     * @param array<string, mixed> $scope
     * @return list<array<mixed>>
     */
    private static function scopeGroups(array $scope): array
    {
        $groups = $scope['groups'] ?? null;
        if (!is_array($groups)) {
            throw new LogicException('a duplication scope must carry its clone-group list');
        }
        $list = [];
        foreach ($groups as $group) {
            if (!is_array($group) || !is_array($group['members'] ?? null)) {
                throw new LogicException('a duplication clone group must carry its member list');
            }
            $list[] = $group;
        }

        return $list;
    }

    /**
     * Map the native detector's clone groups to contract group evidence (the
     * serialized view).
     *
     * @param list<array<mixed>> $groups
     * @return list<array<string, mixed>>
     */
    private static function cloneGroupEvidence(array $groups): array
    {
        return array_map(static function (array $group): array {
            $members = array_map(
                static fn(array $member): array => ['path' => $member['path'], 'range' => $member['range']],
                $group['members'],
            );
            usort($members, CloneEvidence::compareCloneLocations(...));

            return ['kind' => 'group', 'matchMode' => 'normalized', 'members' => $members];
        }, $groups);
    }
}
