<?php

declare(strict_types=1);

/*
 * Port of src/cli/fleet.test.ts — `trellis fleet`: every target audits
 * through the core, a missing path is isolated (exit 2, report still
 * emitted), a target's tripped declarative policy exits 2 with the reason on
 * stderr, `--json` emits the aggregate, `--history` persists one run per
 * scored target, the default run is stateless, and a malformed targets.yaml
 * is operational (exit 1).
 */

use Trellis\Store\Store;
use Trellis\Tests\Audit\Fixtures\AuditFixtures as F;
use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    // One real fixture repo, plus a declared-but-missing target.
    $this->repoDir = TempDir::create('trellis-fleet-repo-');
    F::seedFixtureRepo($this->repoDir, 'clean');
    $this->workDir = TempDir::create('trellis-fleet-work-');
    $this->dbPath = "{$this->workDir}/trellis.db";
    $this->targetsFile = "{$this->workDir}/targets.yaml";
    file_put_contents(
        $this->targetsFile,
        "targets:\n  - id: fixture\n    path: {$this->repoDir}\n  - id: gone\n    path: {$this->workDir}/does-not-exist\n",
    );
});

afterEach(function () {
    TempDir::remove($this->repoDir);
    TempDir::remove($this->workDir);
});

describe('trellis fleet', function () {
    test('audits every target and isolates a missing path (exit 2, report still emitted)', function () {
        $run = Cli::run(['fleet', '--targets', $this->targetsFile], ['TRELLIS_DB' => '']);
        expect($run['code'])->toBe(2)
            ->and($run['stdout'])->toContain('trellis fleet')
            ->and($run['stdout'])->toContain('lower is better')
            ->and($run['stdout'])->toContain('fixture')
            ->and($run['stdout'])->toContain('1 ok · 1 error · 0 policy failed')
            ->and($run['stdout'])->toContain('error: path not found')
            ->and($run['stderr'])->toContain('gone');
    });

    test('a fleet of healthy targets is clean (exit 0)', function () {
        file_put_contents($this->targetsFile, "targets:\n  - id: fixture\n    path: {$this->repoDir}\n");
        $run = Cli::run(['fleet', '--targets', $this->targetsFile], ['TRELLIS_DB' => '']);
        expect($run['code'])->toBe(0)
            ->and($run['stdout'])->toContain('1 ok · 0 error · 0 policy failed');
    });

    test("a target's tripped declarative policy exits 2 with the reason on stderr", function () {
        // A sloppy repo has a non-zero index, so maxIndex: 0 trips.
        $sloppyDir = TempDir::create('trellis-fleet-sloppy-');
        try {
            F::seedFixtureRepo($sloppyDir, 'sloppy');
            file_put_contents("{$sloppyDir}/trellis.yaml", "policy:\n  maxIndex: 0\n");
            file_put_contents($this->targetsFile, "targets:\n  - id: fixture\n    path: {$sloppyDir}\n");
            $run = Cli::run(['fleet', '--targets', $this->targetsFile], ['TRELLIS_DB' => '']);
        } finally {
            TempDir::remove($sloppyDir);
        }
        expect($run['code'])->toBe(2)
            // The target audited fine — its declarative policy tripped.
            ->and($run['stdout'])->toContain('1 ok · 0 error · 1 policy failed')
            ->and($run['stderr'])->toContain('fixture: policy failed')
            ->and($run['stderr'])->toContain('exceeds the configured maximum');
    });

    test('--json emits the aggregate report with per-target entries', function () {
        $run = Cli::run(['fleet', '--targets', $this->targetsFile, '--json'], ['TRELLIS_DB' => '']);
        expect($run['code'])->toBe(2); // the missing target still trips the exit rollup
        $report = json_decode($run['stdout'], true, 512, JSON_THROW_ON_ERROR);
        expect($report['summary'])->toBe(['ok' => 1, 'error' => 1, 'policyFailed' => 0]);
        $fixture = array_values(array_filter($report['entries'], static fn(array $e): bool => $e['id'] === 'fixture'))[0];
        expect($fixture['ok'])->toBeTrue()
            // The entry preserves the full §6.4 report and the non-scoring drift counts.
            ->and($fixture['report']['score']['direction'])->toBe('lower-is-better')
            ->and($fixture['drift']['missing'])->toBeGreaterThan(0)
            ->and($fixture['previousIndex'])->toBeNull();
    });

    test('--history persists one audit run per scored target', function () {
        $run = Cli::run(['fleet', '--targets', $this->targetsFile, '--history', '--db', $this->dbPath], ['TRELLIS_DB' => '']);
        expect($run['code'])->toBe(2);
        $store = Store::openStore($this->dbPath);
        try {
            // The scored target persists under its workspace identity; the missing one does not.
            expect($store->auditRepos())->toHaveCount(1);
        } finally {
            $store->close();
        }
    });

    test('is stateless by default — no database is created', function () {
        Cli::run(['fleet', '--targets', $this->targetsFile], ['TRELLIS_DB' => $this->dbPath]);
        expect(file_exists($this->dbPath))->toBeFalse();
    });

    test('errors clearly on a malformed targets.yaml', function () {
        file_put_contents($this->targetsFile, "targets:\n  - id: a\n"); // missing required `path`
        $run = Cli::run(['fleet', '--targets', $this->targetsFile], ['TRELLIS_DB' => '']);
        expect($run['code'])->toBe(1)
            ->and($run['stdout'])->toBe('')
            ->and($run['stderr'])->toContain('targets.yaml');
    });

    test('--db without --history is an operational error (exit 1, PHP addition)', function () {
        $run = Cli::run(['fleet', '--targets', $this->targetsFile, '--db', $this->dbPath], ['TRELLIS_DB' => '']);
        expect($run['code'])->toBe(1)
            ->and($run['stdout'])->toBe('')
            ->and($run['stderr'])->toContain('db is meaningful only with history')
            ->and(file_exists($this->dbPath))->toBeFalse();
    });

    test('--md emits the markdown table and the default declaration is ./targets.yaml (PHP addition)', function () {
        file_put_contents($this->targetsFile, "targets:\n  - id: fixture\n    path: {$this->repoDir}\n");
        $run = Cli::run(['fleet', '--md'], ['TRELLIS_DB' => ''], $this->workDir);
        expect($run['code'])->toBe(0)
            ->and($run['stdout'])->toContain('# Fleet audit')
            ->and($run['stdout'])->toContain('| `fixture` | 0/100 | complete |');
    });
});
