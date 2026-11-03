<?php

declare(strict_types=1);

/*
 * Port of src/fleet/orchestrate.test.ts — the fleet orchestrator over stubbed
 * seams (aggregation, failure isolation, policy counting, drift as a
 * separate capability, option plumbing, history deltas) and over the real
 * core on two fixture repositories (deep-equal to independent audits, drift
 * per target, opt-in history, stateless default).
 */

use Trellis\Audit\Audit;
use Trellis\Audit\AuditRunError;
use Trellis\Contract\Report;
use Trellis\Fleet\Orchestrate;
use Trellis\Fleet\Run;
use Trellis\Store\AuditStore;
use Trellis\Store\Store;
use Trellis\Tests\Audit\Fixtures\AuditFixtures as F;
use Trellis\Tests\Support\TempDir;

/** A fixed instant so every run's `auditedAt` is deterministic. */
function fleetNow(): DateTimeImmutable
{
    return new DateTimeImmutable('2026-06-06T00:00:00.000Z');
}

function fleetTarget(string $id, array $spec = []): array
{
    return ['spec' => ['id' => $id, 'path' => $id, ...$spec], 'absPath' => "/abs/{$id}"];
}

function fleetDecl(array $targets, array $defaults = []): array
{
    return ['defaults' => $defaults, 'targets' => $targets, 'baseDir' => '/base'];
}

function driftSummaryReport(int $drift, int $missing): array
{
    return [
        'repo' => 'x',
        'canonicalVersion' => '1.0.0',
        'files' => [],
        'summary' => ['match' => 0, 'allowed-delta' => 0, 'drift' => $drift, 'missing' => $missing, 'extra' => 0],
    ];
}

const FLEET_PASS_POLICY = ['failed' => false, 'results' => []];

describe('runFleet (stubbed seams)', function () {
    beforeEach(function () {
        $this->fixture = F::auditFixture('clean');
        $report = $this->fixture->report;
        $this->stubAudit = static fn(array $policy = FLEET_PASS_POLICY): Closure => static fn(string $root, array $opts): array => ['report' => $report, 'policy' => $policy];
        $this->deps = fn(array $over = []): array => [
            'now' => fleetNow(),
            'pathExists' => static fn(): bool => true,
            'audit' => ($this->stubAudit)(),
            'drift' => static fn(): array => driftSummaryReport(0, 0),
            ...$over,
        ];
    });

    afterEach(function () {
        ($this->fixture->cleanup)();
    });

    test('audits every target and aggregates the summary', function () {
        $report = Orchestrate::runFleet(fleetDecl([fleetTarget('a'), fleetTarget('b')]), ($this->deps)());
        expect(array_column($report['entries'], 'id'))->toBe(['a', 'b'])
            ->and(array_column($report['entries'], 'ok'))->toBe([true, true])
            ->and($report['summary'])->toBe(['ok' => 2, 'error' => 0, 'policyFailed' => 0])
            ->and($report['auditedAt'])->toBe('2026-06-06T00:00:00.000Z');
        // The entry preserves the whole report — findings and completeness intact.
        $entry = $report['entries'][0];
        expect($entry['report'])->toBe($this->fixture->report)
            ->and($entry['policy'])->toBe(FLEET_PASS_POLICY)
            ->and($entry['previousIndex'])->toBeNull()
            ->and($entry['indexDelta'])->toBeNull()
            // Upstream key order of FleetTargetOk.
            ->and(array_keys($entry))->toBe(['id', 'path', 'ok', 'report', 'policy', 'drift', 'driftError', 'previousIndex', 'indexDelta']);
    });

    test('isolates a per-target audit failure without aborting the fleet', function () {
        $report = $this->fixture->report;
        $audit = static function (string $root, array $opts) use ($report): array {
            if (($opts['configPath'] ?? null) === 'bad') {
                throw new RuntimeException('invalid trellis.yaml: policy.maxIndex');
            }

            return ['report' => $report, 'policy' => FLEET_PASS_POLICY];
        };
        $bad = ['spec' => ['id' => 'bad', 'path' => 'bad', 'config' => 'bad'], 'absPath' => '/abs/bad', 'absConfigPath' => 'bad'];
        $result = Orchestrate::runFleet(fleetDecl([fleetTarget('ok1'), $bad, fleetTarget('ok2')]), ($this->deps)(['audit' => $audit]));
        expect($result['summary'])->toBe(['ok' => 2, 'error' => 1, 'policyFailed' => 0]);
        $entry = array_values(array_filter($result['entries'], static fn(array $e): bool => $e['id'] === 'bad'))[0];
        expect($entry['ok'])->toBeFalse()
            ->and($entry['error'])->toMatch('/invalid trellis.yaml/');
    });

    test('reports a missing target path as a per-target error', function () {
        $pathExists = static fn(string $p): bool => $p !== '/abs/gone';
        $report = Orchestrate::runFleet(fleetDecl([fleetTarget('here'), fleetTarget('gone')]), ($this->deps)(['pathExists' => $pathExists]));
        expect($report['entries'][1])->toBe(['id' => 'gone', 'path' => '/abs/gone', 'ok' => false, 'error' => 'path not found or not a directory'])
            ->and($report['entries'][0]['ok'])->toBeTrue();
    });

    test('counts a tripped declarative policy in the summary without failing the audit', function () {
        $tripped = ['failed' => true, 'results' => [[
            'policy' => 'max-index',
            'status' => 'fail',
            'reasons' => [['code' => 'index-exceeds-max', 'message' => 'index 12 exceeds max 0']],
        ]]];
        $report = Orchestrate::runFleet(fleetDecl([fleetTarget('a')]), ($this->deps)(['audit' => ($this->stubAudit)($tripped)]));
        expect($report['summary'])->toBe(['ok' => 1, 'error' => 0, 'policyFailed' => 1])
            ->and($report['entries'][0]['policy']['failed'])->toBeTrue();
    });

    test('surfaces canonical-drift counts as a separate, non-scoring capability', function () {
        $report = Orchestrate::runFleet(fleetDecl([fleetTarget('a')]), ($this->deps)(['drift' => static fn(): array => driftSummaryReport(2, 1)]));
        $entry = $report['entries'][0];
        expect($entry['drift'])->toBe(['match' => 0, 'allowed-delta' => 0, 'drift' => 2, 'missing' => 1, 'extra' => 0])
            // Drift never touches the audit's score or policy.
            ->and($entry['report']['score']['index'])->toBe($this->fixture->report['score']['index'])
            ->and($entry['policy']['failed'])->toBeFalse();
    });

    test('a drift failure degrades to driftError on an otherwise healthy entry', function () {
        $drift = static fn(): array => throw new RuntimeException('canonical version 9.9.9 is not bundled (have 1.0.0)');
        $entry = Orchestrate::runFleet(fleetDecl([fleetTarget('a')]), ($this->deps)(['drift' => $drift]))['entries'][0];
        expect($entry['ok'])->toBeTrue()
            ->and($entry['drift'])->toBeNull()
            ->and($entry['driftError'])->toMatch('/not bundled/')
            ->and($entry['report'])->toBe($this->fixture->report);
    });

    test("passes the target's config path, history, db, and shared clock into the audit", function () {
        $seen = new ArrayObject();
        $report = $this->fixture->report;
        $audit = static function (string $root, array $opts) use ($seen, $report): array {
            $seen[] = $opts;

            return ['report' => $report, 'policy' => FLEET_PASS_POLICY];
        };
        Orchestrate::runFleet(
            fleetDecl([['spec' => ['id' => 'a', 'path' => 'a', 'config' => 'cfg.yaml'], 'absPath' => '/abs/a', 'absConfigPath' => '/base/cfg.yaml']]),
            ($this->deps)(['audit' => $audit, 'history' => true, 'db' => '/tmp/fleet.db']),
        );
        $opts = $seen[0];
        expect($opts['configPath'])->toBe('/base/cfg.yaml')
            ->and($opts['history'])->toBeTrue()
            ->and($opts['db'])->toBe('/tmp/fleet.db')
            ->and($opts['now']->format(DATE_ATOM))->toBe(fleetNow()->format(DATE_ATOM));
    });

    test('passes the drift options derived from the target and the fleet defaults (PHP addition)', function () {
        $seen = new ArrayObject();
        $drift = static function (string $repoPath, array $opts) use ($seen): array {
            $seen[] = [$repoPath, $opts];

            return driftSummaryReport(0, 0);
        };
        Orchestrate::runFleet(fleetDecl([fleetTarget('a')], ['canonicalVersion' => '1.0.0']), ($this->deps)(['drift' => $drift]));
        expect($seen[0])->toBe(['/abs/a', ['repoId' => 'a', 'canonicalVersion' => '1.0.0']]);
    });

    test('computes the index delta against the stored baseline when history is on', function () {
        $report = $this->fixture->report;
        $baseline = $report;
        $baseline['score']['index'] = 9;
        $audit = static fn(): array => ['report' => $report, 'policy' => FLEET_PASS_POLICY, 'baseline' => $baseline];
        $entry = Orchestrate::runFleet(fleetDecl([fleetTarget('a')]), ($this->deps)(['audit' => $audit, 'history' => true]))['entries'][0];
        expect($entry['previousIndex'])->toBe(9)
            ->and($entry['indexDelta'])->toBe($report['score']['index'] - 9);
    });
});

describe('runFleetTargets (real core, two-repository fixtures)', function () {
    beforeEach(function () {
        $this->dir = TempDir::create('trellis-fleet-core-');
        $this->cleanRoot = "{$this->dir}/clean";
        $this->sloppyRoot = "{$this->dir}/sloppy";
        F::seedFixtureRepo($this->cleanRoot, 'clean');
        F::seedFixtureRepo($this->sloppyRoot, 'sloppy');
        $this->dbPath = "{$this->dir}/trellis.db";
        $this->targetsFile = "{$this->dir}/targets.yaml";
        $this->writeTargets = function (string $extra = ''): void {
            file_put_contents(
                $this->targetsFile,
                "targets:\n  - id: clean\n    path: {$this->cleanRoot}\n  - id: sloppy\n    path: {$this->sloppyRoot}\n{$extra}",
            );
        };
    });

    afterEach(function () {
        TempDir::remove($this->dir);
    });

    test('fleet results match independent core audits and preserve findings/completeness', function () {
        ($this->writeTargets)();
        $report = Run::runFleetTargets($this->targetsFile, ['now' => fleetNow()]);
        expect($report['summary'])->toBe(['ok' => 2, 'error' => 0, 'policyFailed' => 0]);
        foreach (['clean' => $this->cleanRoot, 'sloppy' => $this->sloppyRoot] as $id => $root) {
            $entry = array_values(array_filter($report['entries'], static fn(array $e): bool => $e['id'] === $id))[0];
            expect($entry['ok'])->toBeTrue();
            // One code path: the fleet entry's measurement payload deep-equals an
            // independent audit of the same workspace at the same pinned instant.
            $independent = Audit::auditWorkspace($root, ['now' => fleetNow()]);
            expect(Report::measurementPayload($entry['report']))->toEqual(Report::measurementPayload($independent))
                ->and($entry['report']['findings'])->toEqual($independent['findings'])
                ->and($entry['report']['completeness'])->toBe($independent['completeness']);
        }
        expect(count($report['entries'][1]['report']['findings']))->toBeGreaterThan(0);
    });

    test('a failed target is isolated and the survivors still score', function () {
        ($this->writeTargets)("  - id: gone\n    path: {$this->dir}/missing\n");
        $report = Run::runFleetTargets($this->targetsFile, ['now' => fleetNow()]);
        expect($report['summary'])->toBe(['ok' => 2, 'error' => 1, 'policyFailed' => 0])
            ->and($report['entries'][2]['ok'])->toBeFalse()
            ->and($report['entries'][2]['error'])->toMatch('/path not found/');
    });

    test("a target's declarative policy failure surfaces in the aggregate summary", function () {
        file_put_contents("{$this->sloppyRoot}/trellis.yaml", "policy:\n  maxIndex: 0\n");
        ($this->writeTargets)();
        $report = Run::runFleetTargets($this->targetsFile, ['now' => fleetNow()]);
        expect($report['summary'])->toBe(['ok' => 2, 'error' => 0, 'policyFailed' => 1])
            ->and($report['entries'][1]['policy']['failed'])->toBeTrue()
            ->and($report['entries'][0]['policy']['failed'])->toBeFalse();
    });

    test('canonical drift runs per target and cannot change the structural score', function () {
        ($this->writeTargets)();
        $report = Run::runFleetTargets($this->targetsFile, ['now' => fleetNow()]);
        foreach ($report['entries'] as $entry) {
            expect($entry['ok'])->toBeTrue()
                // The fixture repos ship no canonical files — drift reports them missing…
                ->and($entry['drift']['missing'])->toBeGreaterThan(0);
            // …and the sloppiness index is exactly what a drift-free core audit produces.
            $independent = Audit::auditWorkspace($entry['path'], ['now' => fleetNow()]);
            expect($entry['report']['score']['index'])->toBe($independent['score']['index']);
        }
    });

    test('history persists one audit run per target and resolves the stored baseline', function () {
        ($this->writeTargets)();
        $first = Run::runFleetTargets($this->targetsFile, ['now' => fleetNow(), 'history' => true, 'db' => $this->dbPath]);
        foreach ($first['entries'] as $entry) {
            expect($entry['ok'])->toBeTrue()
                ->and($entry['previousIndex'])->toBeNull();
        }
        $second = Run::runFleetTargets($this->targetsFile, ['now' => fleetNow(), 'history' => true, 'db' => $this->dbPath]);
        foreach ($second['entries'] as $entry) {
            // Same workspace, same pinned instant ⇒ the index move is exactly zero.
            expect($entry['ok'])->toBeTrue()
                ->and($entry['previousIndex'])->toBe($entry['report']['score']['index'])
                ->and($entry['indexDelta'])->toBe(0);
        }
        $store = Store::openStore($this->dbPath);
        try {
            $identities = $store->auditRepos();
            expect($identities)->toHaveCount(2)
                ->and($identities)->toContain(AuditStore::repoIdentity($this->cleanRoot))
                ->and($identities)->toContain(AuditStore::repoIdentity($this->sloppyRoot));
        } finally {
            $store->close();
        }
    });

    test('is stateless by default — no database is created', function () {
        ($this->writeTargets)();
        $restore = Trellis\Tests\Cli\Support\Cli::withEnv(['TRELLIS_DB' => $this->dbPath]);
        try {
            Run::runFleetTargets($this->targetsFile, ['now' => fleetNow(), 'db' => null]);
        } finally {
            $restore();
        }
        expect(file_exists($this->dbPath))->toBeFalse();
    });

    test('rejects db without history with an actionable error', function () {
        ($this->writeTargets)();
        expect(fn() => Run::runFleetTargets($this->targetsFile, ['db' => $this->dbPath]))
            ->toThrow(AuditRunError::class, 'db is meaningful only with history');
    });
});
