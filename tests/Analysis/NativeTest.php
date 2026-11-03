<?php

declare(strict_types=1);

/*
 * Port of src/analysis/native.test.ts — the wrapped native analyzers and the
 * audited native registry (SPEC §16, trellis-cb51): each wrapper returns the
 * unchanged analyzer product (AC1), a contract-valid result with typed
 * internal products (AC2), and the safeguard inspection stays outside the
 * scored set (AC3).
 *
 * PHP fixtures: upstream's CLONE_FN module (105 tokens, CC 10) is
 * AuditFixtures::cloneClass(); "two files that import each other" are two
 * clone classes whose peer() methods call each other (runtime edges).
 */

use Trellis\Analysis\Native;
use Trellis\Analysis\NativeAnalysisRun;
use Trellis\Analysis\Provenance;
use Trellis\Analysis\Result;
use Trellis\Contract\AnalysisResult;
use Trellis\Contract\CloneEvidence;
use Trellis\Discovery\Inventory as Discovery;
use Trellis\Metrics\Analyze;
use Trellis\Metrics\AnalyzeCycles;
use Trellis\Metrics\AnalyzeDuplication;
use Trellis\Metrics\AnalyzeGraph;
use Trellis\Safeguards\Inspect;
use Trellis\Syntax\Inventory as SyntaxBuilder;
use Trellis\Syntax\Parse;
use Trellis\Tests\Audit\Fixtures\AuditFixtures as F;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->repo = TempDir::create('trellis-native-registry-');
    $this->put = fn(string $path, string $content) => TempDir::write($this->repo, [$path => $content]);
    $this->passes = function (): array {
        $source = Discovery::discoverSourceInventory($this->repo);

        return [$source, SyntaxBuilder::buildSyntaxInventory($source)];
    };
    $this->seedPeers = function (): void {
        TempDir::write($this->repo, [
            'composer.json' => F::composerJson('fixture/app'),
            'src/CloneA.php' => F::cloneClass('CloneA', 'CloneB'),
            'src/CloneB.php' => F::cloneClass('CloneB', 'CloneA'),
        ]);
    };
    $this->seedOne = function (): void {
        TempDir::write($this->repo, [
            'composer.json' => F::composerJson('fixture/app'),
            'src/CloneA.php' => F::cloneClass('CloneA'),
        ]);
    };
});

afterEach(function () {
    TempDir::remove($this->repo);
});

/** The wrapped result must validate as a contract view (products stripped). */
function analysisParsesContract(array $view): void
{
    expect(AnalysisResult::analysisResult()->parse($view))->toEqual($view);
}

/**
 * Metric ids emitted by `$metrics`, sorted.
 *
 * @param list<array<string, mixed>> $metrics
 * @return list<string>
 */
function analysisEmittedMetricIds(array $metrics): array
{
    $ids = array_map(static fn(array $metric): string => $metric['id'], $metrics);
    sort($ids, SORT_STRING);

    return $ids;
}

/**
 * The registry's declared ids for one analyzer, sorted.
 *
 * @return list<string>
 */
function analysisDeclaredMetrics(string $id): array
{
    $ids = Native::nativeRegistry()->get($id)['metrics'] ?? [];
    sort($ids, SORT_STRING);

    return $ids;
}

describe('native registry', function () {
    test('registers the supported native analyzers addressable by id', function () {
        $ids = array_map(static fn(array $a): string => $a['identity']['id'], Native::nativeRegistry()->analyzers);
        expect($ids)->toBe(Native::NATIVE_ANALYZER_IDS)
            ->and(Native::nativeRegistry()->has('trellis.safeguards'))->toBeTrue();
    });

    test('declares the graph-to-cycle prerequisite and orders it first', function () {
        expect(Native::nativeRegistry()->get('trellis.import-cycles')['requires'])->toBe(['trellis.dependency-graph']);
        $ordered = array_map(static fn(array $a): string => $a['identity']['id'], Native::nativeRegistry()->ordered());
        expect($ordered)->toBe([
            'trellis.complexity',
            'trellis.dependency-graph',
            'trellis.duplication',
            'trellis.import-cycles',
            'trellis.safeguards',
        ]);
    });

    test("derives the scoring catalog's required analyses without the safeguard inspection", function () {
        expect(Native::nativeScoringRequiredIds())->toBe([
            'trellis.complexity',
            'trellis.dependency-graph',
            'trellis.duplication',
            'trellis.import-cycles',
        ])->and(Native::nativeRegistry()->get('trellis.safeguards')['metrics'])->toBe([]);
    });

    test('memoizes one validated registry', function () {
        expect(Native::nativeRegistry())->toBe(Native::nativeRegistry());
    });
});

describe('runComplexityAnalysis', function () {
    test("returns the existing analyzer's complete product unchanged", function () {
        ($this->seedOne)();
        [, $syntax] = ($this->passes)();
        $run = Native::runComplexityAnalysis($syntax);
        expect($run->product)->toEqual(Analyze::analyzeComplexity($syntax))
            ->and($run->result['metrics'])->toBe($run->product['metrics'])
            ->and($run->result['findings'])->toBe($run->product['findings']);
        analysisParsesContract(Result::toContractResult($run->result));
    });

    test('declares exactly the metric ids the analyzer emits', function () {
        ($this->seedOne)();
        [, $syntax] = ($this->passes)();
        expect(analysisDeclaredMetrics('trellis.complexity'))
            ->toBe(analysisEmittedMetricIds(Native::runComplexityAnalysis($syntax)->product['metrics']));
    });

    test('marks a scope with parse diagnostics incomplete with a coverage gap', function () {
        ($this->seedOne)();
        ($this->put)('src/Broken.php', "<?php\nfunction broken( {\n");
        [, $syntax] = ($this->passes)();
        $run = Native::runComplexityAnalysis($syntax);
        expect($run->result['state'])->toBe('incomplete')
            ->and($run->result['reason'])->toBe('1 selected file(s) produced parse diagnostics; metric values are partial');
        $diagnostics = $run->result['observedCoverage']['diagnostics'];
        expect($diagnostics)->toHaveCount(1)
            ->and($diagnostics[0]['path'])->toBe('src/Broken.php')
            ->and($diagnostics[0]['message'])->toContain('Syntax error');
        analysisParsesContract(Result::toContractResult($run->result));
    });

    test('records the shared parser identity and the targeted PHP grammar (conventions §6.2)', function () {
        ($this->seedOne)();
        [, $syntax] = ($this->passes)();
        $analysis = Native::runComplexityAnalysis($syntax)->result['analysis'];
        expect($analysis['parser'])->toBe(['engine' => 'trellis.php-parser', 'version' => Parse::parserVersion()])
            ->and($analysis['options'])->toBe(['php-version' => Parse::targetPhpVersion()])
            ->and($analysis['selection'])->toBe([
                'sourceSets' => ['production', 'test'],
                'files' => [[
                    'path' => 'src/CloneA.php',
                    'fingerprint' => hash('sha256', (string) file_get_contents("{$this->repo}/src/CloneA.php")),
                ]],
            ]);
    });
});

describe('runDuplicationAnalysis', function () {
    test("returns the existing analyzer's complete product unchanged", function () {
        ($this->seedPeers)();
        [, $syntax] = ($this->passes)();
        $run = Native::runDuplicationAnalysis($syntax);
        expect($run->product)->toEqual(AnalyzeDuplication::analyzeDuplication($syntax))
            ->and($run->result['metrics'])->toBe($run->product['metrics'])
            ->and($run->result['findings'])->toBe($run->product['findings']);
        analysisParsesContract(Result::toContractResult($run->result));
    });

    test('exposes clone groups as typed internal product and contract evidence', function () {
        TempDir::write($this->repo, [
            'composer.json' => F::composerJson('fixture/app'),
            'src/CloneA.php' => F::cloneClass('CloneA'),
            'src/CloneB.php' => F::cloneClass('CloneB'),
        ]);
        [, $syntax] = ($this->passes)();
        $run = Native::runDuplicationAnalysis($syntax);
        $groups = [...$run->product['scopes']['production']['groups'], ...$run->product['scopes']['test']['groups']];
        expect($groups)->not->toBe([])
            ->and($run->result['products']['clones'])->toBe(['groups' => $groups]);
        $expected = array_map(static function (array $group): array {
            $members = array_map(static fn(array $m): array => ['path' => $m['path'], 'range' => $m['range']], $group['members']);
            usort($members, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']) ?: $a['range']['start']['line'] - $b['range']['start']['line']);

            return ['kind' => 'group', 'matchMode' => 'normalized', 'members' => $members];
        }, $groups);
        expect($run->result['cloneEvidence'])->toBe($expected);
        foreach ($run->result['cloneEvidence'] as $evidence) {
            CloneEvidence::cloneEvidence()->parse($evidence);
        }
    });

    test('records the resource budget as declarative analysis options', function () {
        ($this->seedOne)();
        [, $syntax] = ($this->passes)();
        $budget = ['maxTokens' => 5000, 'maxMatchWork' => 6000];
        $run = Native::runDuplicationAnalysis($syntax, ['budget' => $budget]);
        expect($run->product)->toEqual(AnalyzeDuplication::analyzeDuplication($syntax, ['budget' => $budget]))
            ->and($run->result['analysis']['options'])->toBe([
                'max-tokens' => 5000,
                'max-match-work' => 6000,
                'work-accounting' => 'v2',
                'max-streams' => 100_000,
                'max-working-cells' => 32_000_000,
                'max-groups' => 200_000,
                'max-occurrences' => 1_000_000,
                'php-version' => $syntax->phpVersion,
            ]);
        analysisParsesContract(Result::toContractResult($run->result));
    });

    test('declares exactly the metric ids the analyzer emits', function () {
        ($this->seedOne)();
        [, $syntax] = ($this->passes)();
        expect(analysisDeclaredMetrics('trellis.duplication'))
            ->toBe(analysisEmittedMetricIds(Native::runDuplicationAnalysis($syntax)->product['metrics']));
    });
});

describe('runDependencyGraphAnalysis', function () {
    test("returns the existing analyzer's complete product unchanged", function () {
        ($this->seedPeers)();
        [$source, $syntax] = ($this->passes)();
        $run = Native::runDependencyGraphAnalysis($source, $syntax);
        expect($run->product)->toEqual(AnalyzeGraph::analyzeDependencyGraph($source, $syntax))
            ->and($run->result['metrics'])->toBe($run->product['metrics']);
        analysisParsesContract(Result::toContractResult($run->result));
    });

    test('makes the graph available as the typed internal product', function () {
        TempDir::write($this->repo, [
            'composer.json' => F::composerJson('fixture/app'),
            'src/CloneA.php' => F::cloneClass('CloneA', 'CloneB'),
        ]);
        [$source, $syntax] = ($this->passes)();
        $run = Native::runDependencyGraphAnalysis($source, $syntax);
        expect($run->result['products']['graph'])->toBe([
            'nodes' => $run->product['graph']['nodes'],
            'edges' => $run->product['graph']['edges'],
        ]);
        // The serialized evidence never carries ASTs or internal caches (AC2).
        $contract = json_encode(Result::toContractResult($run->result), JSON_THROW_ON_ERROR);
        $products = json_encode($run->result['products'], JSON_THROW_ON_ERROR);
        expect($contract)->not->toContain('sourceFile')->not->toContain('statements')
            ->and($products)->not->toContain('sourceFile')->not->toContain('statements');
    });

    test('selects every classified source set, not only the measured ones', function () {
        ($this->seedOne)();
        ($this->put)('src/Value.stub.php', "<?php\n\nnamespace Fixture;\n\ninterface Value\n{\n}\n");
        [$source, $syntax] = ($this->passes)();
        $run = Native::runDependencyGraphAnalysis($source, $syntax);
        expect($run->result['analysis']['selection']['sourceSets'])->toBe([
            'declaration-only', 'generated', 'production', 'test', 'vendored',
        ])->and($run->result['observedCoverage']['analyzedFiles'])->toBe(['src/CloneA.php', 'src/Value.stub.php'])
            ->and($run->result['observedCoverage']['bySourceSet'])->toBe(['production' => 1, 'declaration-only' => 1]);
    });

    test('declares exactly the metric ids the analyzer emits', function () {
        ($this->seedOne)();
        [$source, $syntax] = ($this->passes)();
        expect(analysisDeclaredMetrics('trellis.dependency-graph'))
            ->toBe(analysisEmittedMetricIds(Native::runDependencyGraphAnalysis($source, $syntax)->product['metrics']));
    });
});

describe('runImportCycleAnalysis', function () {
    test("returns the existing analyzer's complete product unchanged", function () {
        ($this->seedPeers)();
        [$source, $syntax] = ($this->passes)();
        $graph = Native::runDependencyGraphAnalysis($source, $syntax);
        $run = Native::runImportCycleAnalysis($graph);
        expect($run->product)->toEqual(AnalyzeCycles::analyzeCycles($graph->product))
            ->and(count($run->product['groups']))->toBeGreaterThan(0)
            ->and($run->result['metrics'])->toBe($run->product['metrics'])
            ->and($run->result['findings'])->toBe($run->product['findings']);
        analysisParsesContract(Result::toContractResult($run->result));
    });

    test("consumes the declared graph run's identity and coverage", function () {
        ($this->seedPeers)();
        [$source, $syntax] = ($this->passes)();
        $graph = Native::runDependencyGraphAnalysis($source, $syntax);
        $run = Native::runImportCycleAnalysis($graph);
        expect($run->result['state'])->toBe($graph->result['state'])
            ->and($run->result['analysis'])->toBe($graph->result['analysis'])
            ->and($run->result['observedCoverage'])->toBe($graph->result['observedCoverage']);
    });

    test('carries exactly the graph run it was handed, never a re-derived one', function () {
        // PHP arrays have no reference identity (upstream checks `toBe` on the
        // shared object); a doctored graph run proves the wrapper copies the
        // run's provenance instead of re-deriving it from the workspace.
        ($this->seedPeers)();
        [$source, $syntax] = ($this->passes)();
        $graph = Native::runDependencyGraphAnalysis($source, $syntax);
        $doctored = $graph->result;
        $doctored['state'] = 'incomplete';
        $doctored['reason'] = 'doctored graph gap';
        $doctored['analysis']['options'] = ['php-version' => '0.0'];
        $run = Native::runImportCycleAnalysis(new NativeAnalysisRun($graph->product, $doctored));
        expect($run->result['state'])->toBe('incomplete')
            ->and($run->result['reason'])->toBe('doctored graph gap')
            ->and($run->result['analysis']['options'])->toBe(['php-version' => '0.0'])
            ->and($run->result['provider'])->toBe(Provenance::nativeAnalyzerIdentity('trellis.import-cycles', 'graph'));
    });

    test('declares exactly the metric ids the analyzer emits', function () {
        ($this->seedPeers)();
        [$source, $syntax] = ($this->passes)();
        $graph = Native::runDependencyGraphAnalysis($source, $syntax);
        expect(analysisDeclaredMetrics('trellis.import-cycles'))
            ->toBe(analysisEmittedMetricIds(Native::runImportCycleAnalysis($graph)->product['metrics']));
    });
});

describe('runSafeguardInspection', function () {
    test("returns the existing inspection's complete product unchanged", function () {
        ($this->put)('composer.json', F::composerJson('fixture/app'));
        $run = Native::runSafeguardInspection($this->repo);
        expect($run->product)->toEqual(Inspect::inspectSafeguards($this->repo))
            ->and($run->product['results'])->toHaveCount(14);
    });
});

describe('contentFingerprint', function () {
    test('is the lowercase sha-256 of the exact text', function () {
        expect(Provenance::contentFingerprint(''))->toBe('e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855')
            ->and(Provenance::contentFingerprint("<?php\n"))->toBe(hash('sha256', "<?php\n"));
    });
});
