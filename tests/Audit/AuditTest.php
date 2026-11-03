<?php

declare(strict_types=1);

/*
 * Port of src/audit/audit.test.ts — the deterministic audit core (SPEC §4,
 * §8, §3.5, trellis-ef85) over real temp PHP workspaces: a schema-valid
 * report, payload determinism, zero footprint, dirty/non-Git worktrees,
 * unsupported and excluded surface, honest partial analysis, finding order,
 * safeguard separation, a function-free workspace, and bounded progress.
 *
 * PHP seeds come from AuditFixtures (composer.json + one class per
 * src/*.php file; module imports are static calls).
 */

use Trellis\Audit\Audit;
use Trellis\Audit\Progress;
use Trellis\Config\ConfigError;
use Trellis\Contract\Config;
use Trellis\Contract\Finding;
use Trellis\Contract\Report;
use Trellis\Contract\Version;
use Trellis\Safeguards\Inspect;
use Trellis\Support\Json;
use Trellis\Tests\Audit\Fixtures\AuditFixtures as F;
use Trellis\Tests\Audit\Fixtures\Snapshot;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->repo = TempDir::create('trellis-audit-core-');
    $this->put = fn(string $path, string $content) => TempDir::write($this->repo, [$path => $content]);
    $this->seedClean = fn() => F::seedCleanBase($this->repo, 'fixture/clean');
});

afterEach(function () {
    TempDir::remove($this->repo);
});

/** Every finding on the report satisfies the §6.2 contract. */
function auditExpectFindingsValid(array $report): void
{
    foreach ($report['findings'] as $finding) {
        Finding::finding()->parse($finding);
    }
}

/** @param list<array<string, mixed>> $findings */
function auditOfKind(array $findings, string $kind): array
{
    return array_values(array_filter($findings, static fn(array $f): bool => $f['kind'] === $kind));
}

describe('auditWorkspace over a clean workspace', function () {
    test('assembles a complete, schema-valid §6.4 report', function () {
        ($this->seedClean)();
        $report = Audit::auditWorkspace($this->repo, ['now' => new DateTimeImmutable('2026-01-01T00:00:00.000Z')]);
        expect(Report::auditReport()->parse($report))->toEqual($report)
            ->and($report['schemaVersion'])->toBe(Version::SCHEMA_VERSION)
            ->and($report['analyzerVersion'])->toBe(Version::ANALYZER_VERSION)
            ->and($report['scoringVersion'])->toBe(Version::SCORING_VERSION)
            ->and($report['repo'])->toBe(['root' => $this->repo, 'identity' => 'fixture/clean'])
            ->and($report['completeness'])->toBe('complete')
            ->and($report['score']['direction'])->toBe('lower-is-better')
            ->and($report['score']['partial'])->toBeFalse()
            ->and($report['score']['index'])->toBe(0)
            ->and($report['run']['auditedAt'])->toBe('2026-01-01T00:00:00.000Z')
            ->and($report['run']['durationMs'])->toBeGreaterThanOrEqual(0)
            // Coverage: classified scopes carry files + measured sloc (§3.1).
            ->and($report['sourceCoverage']['production']['files'])->toBe(2)
            ->and($report['sourceCoverage']['production']['sloc'])->toBeGreaterThan(0)
            ->and($report['sourceCoverage']['test']['files'])->toBe(1)
            ->and(array_key_exists('unsupported', $report['sourceCoverage']))->toBeFalse();
        // Every formula-required metric is present; the metrics map is sorted.
        $ids = array_keys($report['metrics']);
        $sorted = $ids;
        sort($sorted, SORT_STRING);
        expect($ids)->toBe($sorted);
        foreach ([
            'erosion.eroded-count.production',
            'erosion.eroded-share.production',
            'duplication.density.production',
            'duplication.groups.production',
            'import-cycle.density',
            'import-cycle.groups',
        ] as $id) {
            expect(array_key_exists($id, $report['metrics']))->toBeTrue();
        }
        // Safeguards are the full fixed panel, separate from the score (§5.5).
        expect(array_column($report['safeguards'], 'id'))->toBe(Inspect::SAFEGUARD_IDS);
        auditExpectFindingsValid($report);
    });

    test('yields byte-equal measurement payloads for identical inputs', function () {
        ($this->seedClean)();
        $first = Audit::auditWorkspace($this->repo, ['now' => new DateTimeImmutable('2026-01-01T00:00:00.000Z')]);
        $second = Audit::auditWorkspace($this->repo, ['now' => new DateTimeImmutable('2026-06-01T00:00:00.000Z')]);
        expect(Json::encode(Report::measurementPayload($first)))->toBe(Json::encode(Report::measurementPayload($second)))
            // Run metadata may differ — it is excluded from the payload (§3.5).
            ->and($first['run']['auditedAt'])->not->toBe($second['run']['auditedAt']);
    });

    test('writes nothing to the audited workspace', function () {
        ($this->seedClean)();
        $before = Snapshot::files($this->repo);
        $tree = Snapshot::tree($this->repo);
        Audit::auditWorkspace($this->repo);
        expect(Snapshot::tree($this->repo))->toBe($tree)
            ->and(Snapshot::files($this->repo))->toBe($before);
    });

    test('pins run.auditedAt to UTC with millisecond precision from any clock', function () {
        ($this->seedClean)();
        $report = Audit::auditWorkspace($this->repo, [
            'now' => new DateTimeImmutable('2026-03-04 05:06:07.891', new DateTimeZone('Europe/Warsaw')),
        ]);
        expect($report['run']['auditedAt'])->toBe('2026-03-04T04:06:07.891Z');
    });
});

describe('auditWorkspace determinism over a changing worktree', function () {
    test('analyzes dirty worktrees as they exist, with no Git requirement', function () {
        ($this->seedClean)();
        $before = Audit::auditWorkspace($this->repo);
        expect(auditOfKind($before['findings'], 'complexity.hotspot'))->toBe([]);
        // An uncommitted, non-Git change is visible to the next run immediately.
        ($this->put)('src/Tangled.php', F::tangledClass('Tangled'));
        $after = Audit::auditWorkspace($this->repo);
        $hotspots = auditOfKind($after['findings'], 'complexity.hotspot');
        expect(array_column($hotspots, 'path'))->toBe(['src/Tangled.php'])
            ->and($after['metrics']['erosion.eroded-count.production']['state'])->toBe('complete')
            ->and($after['metrics']['erosion.eroded-count.production']['value'])->toBe(1)
            ->and($after['score']['index'])->toBeGreaterThan($before['score']['index']);
    });
});

describe('auditWorkspace over unsupported and excluded source', function () {
    test('reports non-PHP languages as unsupported coverage, never cleanliness', function () {
        ($this->seedClean)();
        $baseline = Audit::auditWorkspace($this->repo);
        ($this->put)('lib/tool.py', "def tool():\n    return 1\n");
        ($this->put)('lib/tool.go', "package main\n\nfunc tool() int {\n\treturn 1\n}\n");
        $report = Audit::auditWorkspace($this->repo);
        expect($report['sourceCoverage']['unsupported'])->toBe(['files' => 2, 'note' => 'non-PHP sources, not analyzed'])
            ->and($report['completeness'])->toBe('complete')
            // Unsupported surface never changes the measurement (§3.3).
            ->and($report['score'])->toBe($baseline['score'])
            ->and($report['metrics'])->toBe($baseline['metrics']);
    });

    test('counts TypeScript as unsupported surface in the PHP port', function () {
        ($this->seedClean)();
        ($this->put)('assets/app.ts', "export const app = 1;\n");
        $report = Audit::auditWorkspace($this->repo);
        expect($report['sourceCoverage']['unsupported']['files'])->toBe(1)
            ->and($report['sourceCoverage']['production']['files'])->toBe(2);
    });

    test('honors source.exclude from the declarative audit configuration', function () {
        ($this->seedClean)();
        ($this->put)('src/Skipped/Noisy.php', F::tangledClass('Noisy', 'noisy'));
        ($this->put)('trellis.yaml', "source:\n  exclude: [\"src/Skipped/**\"]\n");
        $report = Audit::auditWorkspace($this->repo);
        expect($report['sourceCoverage']['excluded']['files'])->toBe(1)
            ->and(auditOfKind($report['findings'], 'complexity.hotspot'))->toBe([])
            ->and($report['completeness'])->toBe('complete');
    });

    test('honors a preloaded configuration over the file on disk', function () {
        ($this->seedClean)();
        ($this->put)('scripts/tools/Reindex.php', "<?php\n\nconst REINDEX = 1;\n");
        ($this->put)('trellis.yaml', "source:\n  classify:\n    \"scripts/**\": generated\n");
        $config = Config::auditConfig()->parse(['source' => ['classify' => ['scripts/**' => 'test']]]);
        $report = Audit::auditWorkspace($this->repo, ['config' => $config]);
        expect($report['sourceCoverage']['test']['files'])->toBe(2)
            ->and($report['sourceCoverage']['production']['files'])->toBe(2)
            ->and(array_key_exists('generated', $report['sourceCoverage']))->toBeFalse();
    });

    test('rejects an invalid trellis.yaml as an operational error', function () {
        ($this->seedClean)();
        ($this->put)('trellis.yaml', "policy:\n  maxIndex: high\n");
        expect(fn() => Audit::auditWorkspace($this->repo))->toThrow(ConfigError::class, 'invalid trellis.yaml');
    });
});

describe('auditWorkspace under partial analysis', function () {
    test('degrades parse failures to incomplete metrics while remaining findings stay useful', function () {
        F::seedFixtureRepo($this->repo, 'incomplete');
        $report = Audit::auditWorkspace($this->repo);
        expect(Report::auditReport()->parse($report))->toEqual($report)
            ->and($report['completeness'])->toBe('incomplete')
            ->and($report['score']['partial'])->toBeTrue()
            // The affected metrics say what could not be analyzed (§3.3).
            ->and($report['metrics']['complexity.functions.production']['state'])->toBe('incomplete')
            ->and($report['metrics']['complexity.functions.production']['reason'])
            ->toMatch('/1 production file\(s\) produced parse diagnostics/');
        // Unrelated analyzers still produced their findings.
        expect(auditOfKind($report['findings'], 'import-cycle'))->not->toBe([]);
        auditExpectFindingsValid($report);
    });

    test('reports unresolved references with located findings instead of failing', function () {
        // PHP peer of `import … from "./missing.ts"`: a literal include of a
        // missing file (no composer.json, so class references would be external).
        ($this->put)('src/A.php', "<?php\n\nrequire __DIR__ . '/Missing.php';\n\nconst A = 1;\n");
        $report = Audit::auditWorkspace($this->repo);
        expect($report['completeness'])->toBe('incomplete')
            ->and($report['metrics']['graph.edges.unresolved']['state'])->toBe('incomplete')
            ->and($report['metrics']['graph.edges.unresolved']['value'])->toBe(1)
            // An incomplete graph never yields an apparently clean cycle result.
            ->and($report['metrics']['import-cycle.groups']['state'])->toBe('incomplete');
        $findings = auditOfKind($report['findings'], 'graph.unresolved-import');
        expect($findings)->toHaveCount(1)
            ->and($findings[0]['path'])->toBe('src/A.php')
            ->and($findings[0]['range']['start']['line'])->toBe(3);
    });

    test('reports an unresolved PSR-4 class reference as a local gap, not an external', function () {
        F::seedCleanBase($this->repo, 'fixture/clean');
        ($this->put)('src/Lost.php', F::callerClass('Lost', 'lost', 'Missing', 'gone'));
        $report = Audit::auditWorkspace($this->repo);
        expect($report['metrics']['graph.edges.unresolved']['value'])->toBe(1)
            ->and($report['completeness'])->toBe('incomplete')
            ->and(array_column(auditOfKind($report['findings'], 'graph.unresolved-import'), 'path'))->toBe(['src/Lost.php']);
    });

    test('turns duplication budget exhaustion into incomplete metrics, not a clean result', function () {
        ($this->put)('src/CloneA.php', F::cloneClass('CloneA'));
        ($this->put)('src/CloneB.php', F::cloneClass('CloneB'));
        $report = Audit::auditWorkspace($this->repo, ['duplicationBudget' => ['maxTokens' => 1, 'maxMatchWork' => 1]]);
        expect($report['completeness'])->toBe('incomplete')
            ->and($report['score']['partial'])->toBeTrue()
            ->and($report['metrics']['duplication.density.production']['state'])->toBe('incomplete')
            // PHP reads php-parser's flat token list (conventions §6.4): no AST
            // walk is charged before the first token, so with both ceilings at
            // 1 the token ceiling trips first (upstream: match-work, charged by
            // its AST descent).
            ->and($report['metrics']['duplication.density.production']['reason'])
            ->toMatch('/token budget of 1 exceeded \(at least 2 observed tokens in production, phase input\)/');
        $work = Audit::auditWorkspace($this->repo, ['duplicationBudget' => ['maxTokens' => 2_000_000, 'maxMatchWork' => 1]]);
        expect($work['score']['partial'])->toBeTrue()
            ->and($work['metrics']['duplication.density.production']['state'])->toBe('incomplete')
            ->and($work['metrics']['duplication.density.production']['reason'])
            ->toMatch('/match-work budget of 1 exceeded in input/');
    });
});

describe('auditWorkspace findings and score', function () {
    test('orders findings by kind with clone groups, hotspots, and cycles located', function () {
        ($this->put)('src/CloneA.php', F::cloneClass('CloneA'));
        ($this->put)('src/CloneB.php', F::cloneClass('CloneB', 'CloneA'));
        ($this->put)('src/Tangled.php', F::tangledClass('Tangled'));
        $report = Audit::auditWorkspace($this->repo);
        expect(Report::auditReport()->parse($report))->toEqual($report);
        $kinds = array_column($report['findings'], 'kind');
        $sorted = $kinds;
        sort($sorted, SORT_STRING);
        expect($kinds)->toBe($sorted)
            ->and($kinds)->toContain('duplication.clone-group')
            ->and($kinds)->toContain('complexity.hotspot');
        // Every contribution point traces to a metric on the report (§7).
        $points = 0;
        foreach ($report['score']['contributions'] as $contribution) {
            foreach ($contribution['metricIds'] as $metricId) {
                expect(array_key_exists($metricId, $report['metrics']))->toBeTrue();
            }
            $points += $contribution['points'];
        }
        expect($points)->toBe($report['score']['index']);
        auditExpectFindingsValid($report);
    });

    test('never lets safeguard infrastructure offset the index', function () {
        ($this->put)('composer.json', json_encode(['name' => 'fixture/bare']));
        ($this->put)('src/Tangled.php', F::tangledClass('Tangled'));
        $bare = Audit::auditWorkspace($this->repo);
        // Pretty-printed: the safeguard scan's documented subset is one script per line.
        ($this->put)('composer.json', json_encode([
            'name' => 'fixture/tooled',
            'scripts' => [
                'lint' => 'vendor/bin/php-cs-fixer check',
                'typecheck' => 'vendor/bin/phpstan analyse',
                'test' => 'vendor/bin/pest',
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $tooled = Audit::auditWorkspace($this->repo);
        expect($tooled['score'])->toBe($bare['score']);
        $evidence = array_column($tooled['safeguards'], 'evidence', 'id');
        expect($evidence['lint-script'])->not->toBe('absent')
            ->and($evidence['typecheck-script'])->not->toBe('absent');
    });
});

describe('auditWorkspace over an empty workspace', function () {
    test('reports a function-free workspace honestly with not-applicable ratios', function () {
        ($this->put)('src/Value.stub.php', "<?php\n\nnamespace Fixture;\n\ninterface Value\n{\n    public function value(): int;\n}\n");
        $report = Audit::auditWorkspace($this->repo);
        expect(Report::auditReport()->parse($report))->toEqual($report)
            ->and($report['completeness'])->toBe('complete')
            ->and($report['score']['partial'])->toBeFalse()
            ->and($report['score']['index'])->toBe(0)
            ->and($report['sourceCoverage']['production']['files'])->toBe(0)
            ->and($report['sourceCoverage']['declaration-only']['files'])->toBe(1)
            ->and($report['metrics']['complexity.functions.production']['state'])->toBe('complete')
            ->and($report['metrics']['complexity.functions.production']['value'])->toBe(0)
            ->and($report['metrics']['complexity.cc.p50.production']['state'])->toBe('not-applicable')
            ->and($report['metrics']['duplication.density.production']['state'])->toBe('not-applicable')
            // The declaration-only file is still a graph node, so the cycle density is a real 0.
            ->and($report['metrics']['import-cycle.density']['state'])->toBe('complete')
            ->and($report['metrics']['import-cycle.density']['value'])->toBe(0);
    });

    test('audits a directory with no PHP at all', function () {
        ($this->put)('README.md', "no php here\n");
        $report = Audit::auditWorkspace($this->repo);
        expect($report['completeness'])->toBe('complete')
            ->and($report['score']['index'])->toBe(0)
            ->and($report['metrics']['graph.files']['value'])->toBe(0);
    });
});

describe('auditWorkspace progress events', function () {
    test('emits the bounded pipeline sequence regardless of repository size', function () {
        ($this->seedClean)();
        $small = [];
        Audit::auditWorkspace($this->repo, ['onProgress' => function (array $event) use (&$small): void {
            $small[] = $event;
        }]);
        expect(array_column($small, 'type'))->toBe([
            'phase',
            'phase',
            'source-discovered',
            'phase',
            'syntax-built',
            'phase',
            'analyzer',
            'analyzer',
            'analyzer',
            'analyzer',
            'measured',
            'phase',
            'safeguards-inspected',
            'phase',
            'scored',
            'phase',
        ]);
        $phases = array_column(array_filter($small, static fn(array $e): bool => $e['type'] === 'phase'), 'phase');
        expect(array_values($phases))->toBe(Progress::PHASES);
        $analyzers = array_values(array_filter($small, static fn(array $e): bool => $e['type'] === 'analyzer'));
        expect(array_column($analyzers, 'id'))->toBe(Progress::ANALYZER_IDS);
        foreach ($analyzers as $event) {
            expect($event['total'])->toBe(count(Progress::ANALYZER_IDS));
        }
        // A much larger workspace emits the same number of events (bounded).
        for ($i = 0; $i < 25; $i++) {
            ($this->put)("src/More/File{$i}.php", "<?php\n\nnamespace Fixture\\More;\n\nconst VALUE{$i} = {$i};\n");
        }
        $large = [];
        Audit::auditWorkspace($this->repo, ['onProgress' => function (array $event) use (&$large): void {
            $large[] = $event;
        }]);
        expect(count($large))->toBe(count($small));
    });

    test('produces an identical report with and without a progress sink', function () {
        ($this->seedClean)();
        $now = new DateTimeImmutable('2026-01-01T00:00:00.000Z');
        $silent = Audit::auditWorkspace($this->repo, ['now' => $now]);
        $observed = Audit::auditWorkspace($this->repo, ['now' => $now, 'onProgress' => static function (): void {}]);
        expect(Json::encode(Report::measurementPayload($observed)))->toBe(Json::encode(Report::measurementPayload($silent)));
    });
});
