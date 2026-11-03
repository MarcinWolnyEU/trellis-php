<?php

declare(strict_types=1);

/*
 * Port of src/audit/orchestration.test.ts — audit orchestration through the
 * native capability registry (trellis-1e66, plan pl-43c5 step 4). The measure
 * phase routes through the registered analyzer runs (src/Analysis/); these
 * tests prove native behaviour is preserved: the measurement payload equals
 * the registered pipeline rebuilt by hand, the shared parse and the produced
 * graph are consumed exactly once, progress derives from the selected
 * execution list, incomplete results keep their downstream handling with no
 * provider selected, and the core, the run service, a real CLI process
 * (`php bin/trellis audit --json`), the SDK (`Client::audit`) and the fleet
 * path (`Client::fleet` over a targets file) stay one path over dirty,
 * non-Git workspaces (upstream proves core, service and CLI; the SDK and
 * fleet legs are PHP additions).
 */

use Trellis\Analysis\Native;
use Trellis\Audit\Assemble;
use Trellis\Audit\Audit;
use Trellis\Audit\Progress;
use Trellis\Audit\Run;
use Trellis\Client\Client;
use Trellis\Contract\Report;
use Trellis\Contract\Version;
use Trellis\Discovery\Inventory as Discovery;
use Trellis\Scoring\Sloppiness;
use Trellis\Support\Json;
use Trellis\Syntax\Inventory as SyntaxBuilder;
use Trellis\Tests\Audit\Fixtures\AuditFixtures as F;
use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->repo = TempDir::create('trellis-orchestration-');
    $this->pinned = new DateTimeImmutable('2026-01-01T00:00:00.000Z');
    /*
     * A workspace exercising every measured analyzer: a clone group, a
     * reference cycle, an unresolved PSR-4 reference, and an erosion hotspot.
     * Not a Git repository — the audit never reads one.
     */
    $this->seedSloppy = function (): void {
        TempDir::write($this->repo, [
            'composer.json' => F::composerJson('fixture/orchestration'),
            'src/CloneA.php' => F::cloneClass('CloneA'),
            'src/CloneB.php' => F::cloneClass('CloneB'),
            'src/A.php' => F::callerClass('A', 'a', 'B', 'b'),
            'src/B.php' => F::callerClass('B', 'b', 'A', 'a'),
            'src/Lost.php' => F::callerClass('Lost', 'lost', 'Missing', 'gone'),
            'src/Tangled.php' => F::tangledClass('Tangled'),
        ]);
    };
    $this->passes = function (): array {
        $source = Discovery::discoverSourceInventory($this->repo);

        return [$source, SyntaxBuilder::buildSyntaxInventory($source)];
    };
});

afterEach(function () {
    TempDir::remove($this->repo);
});

/** @return list<string> */
function auditRunIds(array $runs): array
{
    return array_map(static fn($run): string => $run->result['provider']['id'], $runs);
}

describe('audit orchestration through the registry', function () {
    test("matches the hand-composed registered pipeline's measurement payload exactly", function () {
        ($this->seedSloppy)();
        // The pipeline rebuilt by hand: the registered native wrappers over one
        // discover+parse, folded into evidence contributions by the same
        // registry-derived mapping the audit uses, then scored and assembled
        // with the run clock pinned.
        [$source, $syntax] = ($this->passes)();
        $complexity = Native::runComplexityAnalysis($syntax);
        $duplication = Native::runDuplicationAnalysis($syntax);
        $graph = Native::runDependencyGraphAnalysis($source, $syntax);
        $cycles = Native::runImportCycleAnalysis($graph);
        $safeguards = Native::runSafeguardInspection($source->root)->product;
        $analyses = Audit::measuredAnalysisEvidence([$complexity, $duplication, $graph, $cycles]);
        $metrics = Assemble::collectMetrics($analyses);
        $baseline = Assemble::assembleReport(
            ['source' => $source, 'syntax' => $syntax, 'analyses' => $analyses, 'safeguards' => $safeguards],
            Sloppiness::scoreSloppiness($metrics),
            ['auditedAt' => '2026-01-01T00:00:00.000Z'],
        );
        $refactored = Audit::auditWorkspace($this->repo, ['now' => $this->pinned]);
        // Byte equality: metrics, findings (and their order), coverage, score,
        // and the evidence area.
        expect(Json::encode(Report::measurementPayload($refactored)))->toBe(Json::encode(Report::measurementPayload($baseline)))
            ->and($refactored['run']['auditedAt'])->toBe('2026-01-01T00:00:00.000Z');
        // The fixture exercises all four measured analyzers' evidence (the
        // tangled method's eleven normalized-identical branches form a second
        // clone group alongside the cloned file pair).
        $kinds = array_column($refactored['findings'], 'kind');
        sort($kinds, SORT_STRING);
        expect($kinds)->toBe([
            'complexity.hotspot',
            'duplication.clone-group',
            'duplication.clone-group',
            'graph.unresolved-import',
            'import-cycle',
        ]);
    });

    test('measures from one shared parse and feeds the cycle analyzer the produced graph', function () {
        ($this->seedSloppy)();
        [$source, $syntax] = ($this->passes)();
        $runs = Audit::measureAnalyses($source, $syntax);
        // Selection and order come from the registry, not a hardcoded list.
        $selected = array_map(static fn(array $a): string => $a['identity']['id'], Audit::selectedMeasuredAnalyzers());
        $expected = ['trellis.complexity', 'trellis.dependency-graph', 'trellis.duplication', 'trellis.import-cycles'];
        expect($selected)->toBe($expected)
            ->and(auditRunIds($runs))->toBe($expected);
        // Every selected run analyzed the same shared parse (the passes are the
        // inputs; measurement cannot re-discover or re-parse).
        foreach ($runs as $run) {
            expect($run->result['analysis']['parser'])->toBe(['engine' => 'trellis.php-parser', 'version' => $syntax->parserVersion])
                ->and($run->result['analysis']['options']['php-version'])->toBe($syntax->phpVersion);
        }
        // The cycle analyzer carries the graph run's provenance (value-equal;
        // PHP arrays have no reference identity — the doctored-run test in
        // NativeTest proves it is copied from the run, not re-derived).
        [, $graph, , $cycles] = $runs;
        expect($cycles->result['analysis'])->toBe($graph->result['analysis'])
            ->and($cycles->result['observedCoverage'])->toBe($graph->result['observedCoverage'])
            ->and($cycles->result['state'])->toBe($graph->result['state']);
    });

    test('derives analyzer progress from the selected execution list, deterministically', function () {
        ($this->seedSloppy)();
        $events = [];
        Audit::auditWorkspace($this->repo, ['now' => $this->pinned, 'onProgress' => function (array $event) use (&$events): void {
            $events[] = $event;
        }]);
        $analyzers = array_values(array_filter($events, static fn(array $e): bool => $e['type'] === 'analyzer'));
        expect(array_column($analyzers, 'id'))->toBe(Progress::ANALYZER_IDS)
            ->and(array_column($analyzers, 'id'))->toBe(array_map(
                static fn(array $a): string => Progress::analyzerProgressId($a['identity']['id']),
                Audit::selectedMeasuredAnalyzers(),
            ))
            ->and(array_column($analyzers, 'index'))->toBe([0, 1, 2, 3]);
        foreach ($analyzers as $event) {
            expect($event['total'])->toBe(count(Audit::selectedMeasuredAnalyzers()));
        }
        // Deterministic: a second run emits the identical bounded sequence.
        $second = [];
        Audit::auditWorkspace($this->repo, ['onProgress' => function (array $event) use (&$second): void {
            $second[] = $event;
        }]);
        expect($second)->toBe($events);
        // Listening to progress never alters the evidence (payload equality).
        $silent = Audit::auditWorkspace($this->repo, ['now' => $this->pinned]);
        $observed = Audit::auditWorkspace($this->repo, ['now' => $this->pinned, 'onProgress' => static function (): void {}]);
        expect(Report::measurementPayload($silent))->toBe(Report::measurementPayload($observed));
    });

    test('keeps incomplete native results on their current path and selects no provider', function () {
        ($this->seedSloppy)();
        TempDir::write($this->repo, ['src/Broken.php' => "<?php\n\nnamespace Fixture;\n\nconst NOPE = ;\n"]);
        $report = Audit::auditWorkspace($this->repo);
        expect(Report::auditReport()->parse($report))->toEqual($report)
            // Incomplete native results keep the §3.3 rollup behaviour.
            ->and($report['completeness'])->toBe('incomplete')
            ->and($report['score']['partial'])->toBeTrue();
        [$source, $syntax] = ($this->passes)();
        foreach (Audit::measureAnalyses($source, $syntax) as $run) {
            // Only native analyzers were selected and started — no provider.
            expect($run->result['provider']['kind'])->toBe('native')
                ->and($run->result['state'])->toBe('incomplete')
                ->and($run->result['reason'])->toMatch('/parse diagnostics/');
        }
        // The report carries the additive evidence area (§6.6) — still no
        // provider selected or reported.
        $keys = array_keys($report);
        sort($keys, SORT_STRING);
        expect($keys)->toBe([
            'analyzerVersion',
            'completeness',
            'evidence',
            'findings',
            'metrics',
            'repo',
            'run',
            'safeguards',
            'schemaVersion',
            'score',
            'scoringVersion',
            'sourceCoverage',
        ])->and($report['schemaVersion'])->toBe(Version::SCHEMA_VERSION)
            ->and($report['evidence']['completeness'])->toBe('incomplete');
        foreach ($report['evidence']['analyses'] as $analysis) {
            expect($analysis['provider']['kind'])->toBe('native')
                ->and($analysis['scoring'])->toBe('scored');
        }
    });

    test('stays one code path across core, service, CLI, SDK and fleet over a dirty, non-Git workspace', function () {
        ($this->seedSloppy)();
        // Dirty: an uncommitted change lands between audits; non-Git: the
        // workspace is a bare temp directory with no repository anywhere.
        $before = Audit::auditWorkspace($this->repo, ['now' => $this->pinned]);
        TempDir::write($this->repo, ['src/Tangled2.php' => F::tangledClass('Tangled2', 'tangled2')]);
        $core = Audit::auditWorkspace($this->repo, ['now' => $this->pinned]);
        expect($core['score']['index'])->toBeGreaterThan($before['score']['index'])
            ->and(in_array('src/Tangled2.php', array_column($core['findings'], 'path'), true))->toBeTrue();
        // The run service the surfaces fold reports the same measurement.
        $service = Run::runWorkspaceAudit($this->repo, ['now' => $this->pinned]);
        expect(Report::measurementPayload($service['report']))->toBe(Report::measurementPayload($core));
        // And so does a real CLI invocation of the same dirty workspace …
        $scratch = TempDir::create('trellis-orchestration-surfaces-');
        try {
            $cli = Cli::spawn(['audit', $this->repo, '--json'], ['TRELLIS_DB' => "{$scratch}/unexpected.db"]);
            expect($cli['code'])->toBe(0)
                ->and(Report::measurementPayload(Report::auditReport()->parse(Json::decode($cli['stdout']))))
                ->toEqual(Report::measurementPayload($core));
            // … the SDK …
            expect(Report::measurementPayload(Client::audit($this->repo)['report']))->toEqual(Report::measurementPayload($core));
            // … and the fleet path over a targets file naming it.
            file_put_contents("{$scratch}/targets.yaml", "targets:\n  - id: dirty\n    path: " . json_encode($this->repo, JSON_UNESCAPED_SLASHES) . "\n");
            $fleet = Client::fleet("{$scratch}/targets.yaml");
            expect($fleet['entries'])->toHaveCount(1)
                ->and(Report::measurementPayload($fleet['entries'][0]['report']))->toEqual(Report::measurementPayload($core));
        } finally {
            TempDir::remove($scratch);
        }
    });
});

describe('measuredAnalysisEvidence', function () {
    test("derives each contribution's role and ownership from the registry", function () {
        ($this->seedSloppy)();
        [$source, $syntax] = ($this->passes)();
        $contributions = Audit::measuredAnalysisEvidence(Audit::measureAnalyses($source, $syntax));
        // Every measured analyzer the scoring catalog requires is a scored
        // input (owners of catalog metric ids plus the graph prerequisite);
        // the contributions carry the registry-declared metric ownership.
        $registry = Audit::selectedMeasuredAnalyzers();
        expect(array_map(static fn(array $c): string => $c['result']['provider']['id'], $contributions))
            ->toBe(array_map(static fn(array $a): string => $a['identity']['id'], $registry));
        foreach ($contributions as $index => $contribution) {
            expect($contribution['scoring'])->toBe('scored')
                ->and($contribution['metricIds'])->toBe($registry[$index]['metrics'])
                // The contract result is the report-shaped minimum: internal
                // products never serialize.
                ->and(array_key_exists('products', $contribution['result']))->toBeFalse();
        }
    });

    test('rejects a measured run naming no registered analyzer deterministically', function () {
        ($this->seedSloppy)();
        [$source, $syntax] = ($this->passes)();
        [$first] = Audit::measureAnalyses($source, $syntax);
        $result = $first->result;
        $result['provider']['id'] = 'trellis.unregistered';
        $unregistered = new \Trellis\Analysis\NativeAnalysisRun($first->product, $result);
        expect(fn() => Audit::measuredAnalysisEvidence([$unregistered]))->toThrow(LogicException::class, 'not registered');
    });
});

describe('analyzerProgressId', function () {
    test('maps registry analyzer ids onto the progress surface and rejects unknown ids', function () {
        expect(Progress::analyzerProgressId('trellis.complexity'))->toBe('complexity')
            ->and(Progress::analyzerProgressId('trellis.dependency-graph'))->toBe('dependency-graph')
            ->and(Progress::analyzerProgressId('trellis.duplication'))->toBe('duplication')
            ->and(Progress::analyzerProgressId('trellis.import-cycles'))->toBe('import-cycles')
            ->and(fn() => Progress::analyzerProgressId('trellis.brand-new'))->toThrow(LogicException::class, 'no progress id');
    });
});
