<?php

declare(strict_types=1);

/*
 * Port of src/cli/audit.test.ts — `trellis audit` on the deterministic core
 * (SPEC §12, trellis-9a88). The default run is stateless — no database, no
 * report files — and prints the sloppiness report in the caller's format;
 * `--out` writes an artifact, `--history` opts into persistence,
 * `--baseline`/`--config` drive the declarative policy (exit 2, report still
 * emitted). Every fixture is a real temp workspace seeded through the shared
 * render fixtures; progress goes to stderr so stdout stays machine-clean.
 *
 * Runs the CLI in-process (Trellis\Cli\Main::run over buffered streams); the
 * process-level exit statuses are proven by ExitCodesTest.
 */

use Trellis\Store\Store;
use Trellis\Tests\Audit\Fixtures\AuditFixtures as F;
use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Safeguards\Support\Links;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    // A workspace with hotspots — no credentials or project tools needed.
    $this->dir = TempDir::create('trellis-cli-audit-');
    F::seedFixtureRepo($this->dir, 'sloppy');
    // A central DB location outside the audited repo, so tests never touch ~/.trellis-php.
    $this->dbDir = TempDir::create('trellis-cli-db-');
    $this->dbPath = "{$this->dbDir}/trellis.db";
    $this->env = ['TRELLIS_DB' => $this->dbPath];
});

afterEach(function () {
    TempDir::remove($this->dir);
    TempDir::remove($this->dbDir);
});

describe('trellis audit (deterministic core)', function () {
    test('prints the terminal sloppiness report with direction and scoring version', function () {
        $run = Cli::run(['audit', $this->dir, '--quiet'], $this->env);
        expect($run['code'])->toBe(0)
            ->and($run['stdout'])->toContain('sloppiness index')
            ->and($run['stdout'])->toContain('/100 · lower is better · scoring')
            ->and($run['stdout'])->toContain('completeness:')
            ->and($run['stdout'])->toContain('source coverage');
    });

    test('--json emits a parseable §6.4 report', function () {
        $run = Cli::run(['audit', $this->dir, '--json', '--quiet'], $this->env);
        expect($run['code'])->toBe(0);
        $report = json_decode($run['stdout'], true, 512, JSON_THROW_ON_ERROR);
        expect($report)->toHaveKeys(['schemaVersion', 'analyzerVersion', 'scoringVersion'])
            ->and($report['score']['index'])->toBeGreaterThan(0)
            ->and($report['score']['direction'])->toBe('lower-is-better')
            ->and(count($report['metrics']))->toBeGreaterThan(0)
            ->and($report['findings'])->toBeArray();
    });

    test('--md emits a markdown summary', function () {
        $run = Cli::run(['audit', $this->dir, '--md', '--quiet'], $this->env);
        expect($run['code'])->toBe(0)
            ->and($run['stdout'])->toContain('# trellis audit')
            ->and($run['stdout'])->toContain('lower is better');
    });

    test('the default run is stateless: no database, no report files (SPEC §8, §10)', function () {
        $before = Trellis\Tests\Audit\Fixtures\Snapshot::tree($this->dir);
        $run = Cli::run(['audit', $this->dir, '--quiet'], $this->env, $this->dir);
        expect($run['code'])->toBe(0)
            ->and(file_exists($this->dbPath))->toBeFalse()
            ->and(file_exists("{$this->dir}/.trellis"))->toBeFalse()
            ->and(file_exists("{$this->dir}/.trellis-php"))->toBeFalse()
            ->and(Trellis\Tests\Audit\Fixtures\Snapshot::tree($this->dir))->toBe($before);
    });

    test('writes a JSON artifact without stdout when --out is supplied', function () {
        $out = "{$this->dbDir}/report.json";
        // No --quiet: the write notice lands on stderr (progress stays silent off-TTY).
        $run = Cli::run(['audit', $this->dir, '--out', $out], $this->env);
        expect($run['code'])->toBe(0)
            ->and(file_exists($out))->toBeTrue()
            ->and(json_decode((string) file_get_contents($out), true)['score']['index'])->toBeGreaterThan(0)
            ->and($run['stdout'])->toBe('')
            ->and($run['stderr'])->toContain('report written to');
    });

    test('--md overrides a .json extension for the --out artifact', function () {
        $out = "{$this->dbDir}/report.json";
        $run = Cli::run(['audit', $this->dir, '--quiet', '--md', '--out', $out], $this->env);
        expect($run['code'])->toBe(0)
            ->and(str_starts_with((string) file_get_contents($out), '#'))->toBeTrue()
            ->and($run['stdout'])->toBe('');
    });

    test('writes --json --out relative to cwd with policy failure', function (bool $failed) {
        if ($failed) {
            file_put_contents("{$this->dir}/trellis.yaml", "policy:\n  maxIndex: 0\n");
        }
        $run = Cli::run(['audit', '.', '--json', '--out', 'report.json'], $this->env, $this->dir);
        expect($run['code'])->toBe($failed ? 2 : 0)
            ->and($run['stdout'])->toBe('');
        $report = json_decode((string) file_get_contents("{$this->dir}/report.json"), true);
        expect($report)->toHaveKey('schemaVersion')
            ->and($report['score']['index'])->toBeGreaterThan(0)
            ->and($run['stderr'])->toContain('report written to report.json');
        if ($failed) {
            expect($run['stderr'])->toContain('policy max-index failed');
        }
    })->with([false, true]);

    test('a bad --out target fails fast before the audit runs (exit 1)', function () {
        $missing = "{$this->dbDir}/no-such-dir/report.json";
        $run = Cli::run(['audit', $this->dir, '--out', $missing], $this->env);
        expect($run['code'])->toBe(1)
            ->and($run['stderr'])->toContain('could not write report to')
            ->and($run['stdout'])->toBe('');
    });

    test('--out refuses a file link committed to the workspace and writes nothing (trellis-php hardening)', function () {
        file_put_contents("{$this->dbDir}/victim.txt", "keep\n");
        Links::orSkip("{$this->dbDir}/victim.txt", "{$this->dir}/trellis-report.json");
        $run = Cli::run(['audit', '.', '--json', '--out', 'trellis-report.json'], $this->env, $this->dir);
        expect($run['code'])->toBe(1)
            ->and($run['stderr'])->toContain('it is a symbolic link')
            ->and($run['stdout'])->toBe('')
            ->and(file_get_contents("{$this->dbDir}/victim.txt"))->toBe("keep\n");
    });

    test('--out refuses a directory link that leads out of the workspace (trellis-php hardening)', function () {
        mkdir("{$this->dbDir}/elsewhere");
        $junction = Links::dirOrSkip("{$this->dbDir}/elsewhere", "{$this->dir}/reports");
        try {
            $run = Cli::run(['audit', '.', '--json', '--out', 'reports/report.json'], $this->env, $this->dir);
            expect($run['code'])->toBe(1)
                ->and($run['stderr'])->toContain('its directory resolves outside the audited workspace')
                ->and(file_exists("{$this->dbDir}/elsewhere/report.json"))->toBeFalse();
        } finally {
            if ($junction) {
                rmdir("{$this->dir}/reports");
            }
        }
    });

    test('--history persists the run and resolves the stored baseline next time', function () {
        $first = Cli::run(['audit', $this->dir, '--quiet', '--history', '--db', $this->dbPath], ['TRELLIS_DB' => '']);
        expect($first['code'])->toBe(0)
            ->and(file_exists($this->dbPath))->toBeTrue();
        $second = Cli::run(['audit', $this->dir, '--quiet', '--history', '--db', $this->dbPath], ['TRELLIS_DB' => '']);
        expect($second['code'])->toBe(0);
        $store = Store::openStore($this->dbPath);
        try {
            $repos = $store->auditRepos();
            expect($repos)->toHaveCount(1)
                ->and($store->auditRuns($repos[0]))->toHaveCount(2);
        } finally {
            $store->close();
        }
    });

    test('--db without --history is an operational error (exit 1)', function () {
        $run = Cli::run(['audit', $this->dir, '--db', $this->dbPath], ['TRELLIS_DB' => '']);
        expect($run['code'])->toBe(1)
            ->and($run['stdout'])->toBe('')
            ->and($run['stderr'])->toContain('--history')
            ->and(file_exists($this->dbPath))->toBeFalse();
    });

    test('a tripped maxIndex policy exits 2 with the report on stdout and reasons on stderr', function () {
        file_put_contents("{$this->dir}/trellis.yaml", "policy:\n  maxIndex: 0\n");
        $run = Cli::run(['audit', $this->dir, '--json', '--quiet'], $this->env);
        expect($run['code'])->toBe(2)
            // The report is still emitted — the policy trips after the run.
            ->and(json_decode($run['stdout'], true)['score']['index'])->toBeGreaterThan(0)
            ->and($run['stderr'])->toContain('policy max-index failed')
            ->and($run['stderr'])->toContain('exceeds the configured maximum');
    });

    test('--baseline with a zero-tolerance regression policy trips on a sloppier run', function () {
        // Baseline the workspace clean, then re-seed it sloppy.
        TempDir::remove($this->dir);
        $this->dir = TempDir::create('trellis-cli-audit-');
        F::seedFixtureRepo($this->dir, 'clean');
        $baselineRun = Cli::run(['audit', $this->dir, '--json', '--quiet'], $this->env);
        expect($baselineRun['code'])->toBe(0);
        $baselinePath = "{$this->dbDir}/baseline.json";
        file_put_contents($baselinePath, $baselineRun['stdout']);
        F::seedFixtureRepo($this->dir, 'sloppy');
        $configPath = "{$this->dbDir}/trellis.yaml";
        file_put_contents($configPath, "policy:\n  regression: {}\n");
        $run = Cli::run(
            ['audit', $this->dir, '--json', '--quiet', '--baseline', $baselinePath, '--config', $configPath],
            $this->env,
        );
        expect($run['code'])->toBe(2)
            ->and(json_decode($run['stdout'], true)['score']['index'])->toBeGreaterThan(0)
            ->and($run['stderr'])->toContain('policy score-regression failed');
    });

    test('an unloadable --baseline artifact is operational (exit 1), never a policy failure', function () {
        $run = Cli::run(['audit', $this->dir, '--quiet', '--baseline', "{$this->dbDir}/absent.json"], $this->env);
        expect($run['code'])->toBe(1)
            ->and($run['stdout'])->toBe('')
            ->and($run['stderr'])->toContain('cannot read report artifact');
    });

    test('an invalid --config file is an operational error naming the key (exit 1)', function () {
        $configPath = "{$this->dbDir}/trellis.yaml";
        file_put_contents($configPath, "policy:\n  maxIndex: 400\n");
        $run = Cli::run(['audit', $this->dir, '--quiet', '--config', $configPath], $this->env);
        expect($run['code'])->toBe(1)
            ->and($run['stdout'])->toBe('')
            ->and($run['stderr'])->toContain('policy.maxIndex');
    });

    test('--verbose progress goes to stderr, leaving stdout JSON parseable', function () {
        $run = Cli::run(['audit', $this->dir, '--json', '--verbose'], $this->env);
        expect($run['code'])->toBe(0)
            ->and(json_decode($run['stdout'], true, 512, JSON_THROW_ON_ERROR))->toBeArray()
            ->and($run['stderr'])->toContain('trellis:')
            ->and($run['stderr'])->toContain('measuring');
    });

    test('--quiet emits no progress on stderr', function () {
        $run = Cli::run(['audit', $this->dir, '--quiet'], $this->env, null, true);
        expect($run['code'])->toBe(0)
            ->and($run['stderr'])->toBe('');
    });

    test('a --json operational error renders the JSON error envelope on stderr (PHP addition)', function () {
        $run = Cli::run(['audit', "{$this->dbDir}/absent", '--json', '--quiet'], $this->env);
        expect($run['code'])->toBe(1)
            ->and($run['stdout'])->toBe('')
            ->and(json_decode($run['stderr'], true)['error']['message'])->toContain('absent');
    });

    test('the --json report is the canonical artifact the compare loader reads back (PHP addition)', function () {
        $run = Cli::run(['audit', $this->dir, '--json', '--quiet'], $this->env);
        $path = "{$this->dbDir}/artifact.json";
        file_put_contents($path, $run['stdout']);
        $loaded = Trellis\Compare\Load::loadReportArtifact($path);
        expect(Trellis\Report\AuditJson::renderAuditJson($loaded) . "\n")->toBe($run['stdout']);
    });
});
