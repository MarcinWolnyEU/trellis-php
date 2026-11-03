<?php

declare(strict_types=1);

/*
 * Port of src/cli/exit-codes.test.ts — the CLI exit-code contract (SPEC §9,
 * §12): `0` clean, `2` when a policy trips (the report is still emitted to
 * stdout; reasons go to stderr), `1` on an operational error (the command
 * could not run). On the deterministic `audit`/`fleet` surfaces the policy is
 * declarative (`trellis.yaml`, SPEC §6.5) — no policy configured means
 * nothing to trip. The separate `drift` command uses `--fail-on` for its
 * separate drift policy.
 *
 * Every case spawns `php bin/trellis` as a real process, so the statuses are
 * the ones a shell or CI runner observes. PHP addition: the core operational
 * error classes all map onto exit 1.
 */

use Trellis\Cli\ExitCodes;
use Trellis\Tests\Audit\Fixtures\AuditFixtures as F;
use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    // A workspace with hotspots — a guaranteed non-zero index.
    $this->dir = TempDir::create('trellis-cli-exit-');
    F::seedFixtureRepo($this->dir, 'sloppy');
    $this->dbDir = TempDir::create('trellis-cli-exit-db-');
    $this->env = ['TRELLIS_DB' => "{$this->dbDir}/trellis.db"];
});

afterEach(function () {
    TempDir::remove($this->dir);
    TempDir::remove($this->dbDir);
});

describe('trellis exit-code contract (SPEC §9)', function () {
    test('audit with no configured policy is clean (exit 0)', function () {
        $run = Cli::spawn(['audit', $this->dir, '--json', '--quiet'], $this->env);
        expect($run['code'])->toBe(0)
            ->and(json_decode($run['stdout'], true)['score']['index'])->toBeGreaterThan(0);
    });

    test('a tripped declarative policy exits 2 and still emits the report', function () {
        file_put_contents("{$this->dir}/trellis.yaml", "policy:\n  maxIndex: 0\n");
        $run = Cli::spawn(['audit', $this->dir, '--json', '--quiet'], $this->env);
        expect($run['code'])->toBe(2)
            ->and(json_decode($run['stdout'], true)['score']['index'])->toBeGreaterThan(0)
            ->and($run['stderr'])->toContain('policy max-index failed');
    });

    test('a passing declarative policy stays clean (exit 0)', function () {
        file_put_contents("{$this->dir}/trellis.yaml", "policy:\n  maxIndex: 100\n");
        expect(Cli::spawn(['audit', $this->dir, '--quiet'], $this->env)['code'])->toBe(0);
    });

    test('an unreadable workspace is an operational error (exit 1), distinct from a policy trip', function () {
        $run = Cli::spawn(['audit', "{$this->dbDir}/absent", '--quiet'], $this->env);
        expect($run['code'])->toBe(1)
            ->and($run['stdout'])->toBe('')
            ->and(strlen($run['stderr']))->toBeGreaterThan(0);
    });

    test('policy failure and operational failure are always distinguishable (2 vs 1)', function () {
        // Policy trip: report on stdout, reasons on stderr, exit 2.
        file_put_contents("{$this->dir}/trellis.yaml", "policy:\n  maxIndex: 0\n");
        $tripped = Cli::spawn(['audit', $this->dir, '--json', '--quiet'], $this->env);
        expect($tripped['code'])->toBe(2)
            ->and(strlen($tripped['stdout']))->toBeGreaterThan(0);
        // Operational: nothing on stdout, exit 1.
        $broken = Cli::spawn(['audit', $this->dir, '--json', '--quiet', '--config', "{$this->dbDir}/gone.yaml"], $this->env);
        expect($broken['code'])->toBe(1)
            ->and($broken['stdout'])->toBe('');
    });

    test('drift defaults to failing when drift is detected (exit 2)', function () {
        $run = Cli::spawn(['drift', $this->dir]);
        expect($run['code'])->toBe(2)
            ->and($run['stderr'])->toContain('canonical drift detected');
    });

    test('drift --fail-on none exits 0 despite drift', function () {
        expect(Cli::spawn(['drift', $this->dir, '--fail-on', 'none'])['code'])->toBe(0);
    });

    test('a fleet with an unauditable target trips exit 2 with the report still emitted', function () {
        $targets = "{$this->dbDir}/targets.yaml";
        file_put_contents($targets, "targets:\n  - id: fixture\n    path: {$this->dir}\n  - id: gone\n    path: {$this->dbDir}/missing\n");
        $fail = Cli::spawn(['fleet', '--targets', $targets], ['TRELLIS_DB' => '']);
        expect($fail['code'])->toBe(2)
            ->and($fail['stdout'])->toContain('trellis fleet')
            ->and($fail['stderr'])->toContain('gone');
    });

    test("a fleet whose target trips its declarative policy exits 2, distinct from an operational error", function () {
        file_put_contents("{$this->dir}/trellis.yaml", "policy:\n  maxIndex: 0\n");
        $targets = "{$this->dbDir}/targets.yaml";
        file_put_contents($targets, "targets:\n  - id: fixture\n    path: {$this->dir}\n");
        $tripped = Cli::spawn(['fleet', '--targets', $targets], ['TRELLIS_DB' => '']);
        expect($tripped['code'])->toBe(2)
            ->and($tripped['stdout'])->toContain('trellis fleet')
            ->and($tripped['stderr'])->toContain('fixture: policy failed');
        // Operational: the fleet declaration itself is broken — nothing on stdout, exit 1.
        $broken = Cli::spawn(['fleet', '--targets', "{$this->dbDir}/absent.yaml"], ['TRELLIS_DB' => '']);
        expect($broken['code'])->toBe(1)
            ->and($broken['stdout'])->toBe('');
    });

    test('compare: an incomparable pair exits 2, an unreadable artifact exits 1 (PHP addition)', function () {
        $a = "{$this->dbDir}/a.json";
        $b = "{$this->dbDir}/b.json";
        $report = Cli::spawn(['audit', $this->dir, '--json', '--quiet'], $this->env)['stdout'];
        file_put_contents($a, $report);
        $tampered = json_decode($report, true);
        $tampered['scoringVersion'] = '0.0.0-tampered';
        file_put_contents($b, json_encode($tampered));
        expect(Cli::spawn(['compare', $a, $a])['code'])->toBe(0)
            ->and(Cli::spawn(['compare', $a, $b])['code'])->toBe(2)
            ->and(Cli::spawn(['compare', $a, "{$this->dbDir}/absent.json"])['code'])->toBe(1);
    });

    test('a broken history database is an operational error (exit 1, PHP addition)', function () {
        $db = "{$this->dbDir}/not-a.db";
        file_put_contents($db, str_repeat('not a sqlite database ', 64));
        $audit = Cli::spawn(['audit', $this->dir, '--quiet', '--history', '--db', $db], ['TRELLIS_DB' => '']);
        $report = Cli::spawn(['report', '--db', $db], ['TRELLIS_DB' => '']);
        expect($audit['code'])->toBe(1)
            ->and($audit['stdout'])->toBe('')
            ->and($report['code'])->toBe(1)
            ->and($report['stdout'])->toBe('')
            ->and($report['stderr'])->toStartWith('trellis: ');
    });

    test('maps every core operational error class onto exit 1 (PHP addition)', function () {
        expect(ExitCodes::OK)->toBe(0)
            ->and(ExitCodes::ERROR)->toBe(1)
            ->and(ExitCodes::FAIL)->toBe(2);
        foreach (ExitCodes::OPERATIONAL_ERRORS as $class) {
            expect(class_exists($class))->toBeTrue();
        }
        expect(ExitCodes::isOperational(new Trellis\Config\ConfigError('x')))->toBeTrue()
            ->and(ExitCodes::isOperational(new PDOException('x')))->toBeTrue()
            ->and(ExitCodes::isOperational(new Trellis\Contract\Schema\SchemaError([])))->toBeTrue()
            ->and(ExitCodes::isOperational(new LogicException('x')))->toBeFalse();
    });
});
