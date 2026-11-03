<?php

declare(strict_types=1);

/*
 * Port of src/audit/run.test.ts — the audit run service (SPEC §12, §13.1,
 * trellis-9a88): the composition the CLI and SDK both fold. These tests pin
 * the contract the surfaces rely on — stateless by default (no database, no
 * files), opt-in history with a stored baseline, explicit baseline
 * artifacts, declarative policy assessment, and actionable rejection of
 * contradictory options. Real temp workspaces seeded through the shared
 * render fixtures; real SQLite in temp dirs.
 */

use Trellis\Audit\AuditRunError;
use Trellis\Audit\Run;
use Trellis\Compare\ReportArtifactError;
use Trellis\Config\ConfigError;
use Trellis\Contract\Config;
use Trellis\Contract\Report;
use Trellis\Report\AuditJson;
use Trellis\Store\Store;
use Trellis\Tests\Audit\Fixtures\AuditFixtures as F;
use Trellis\Tests\Audit\Fixtures\Snapshot;
use Trellis\Tests\Compare\Fixtures\CompareFixtures;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->root = TempDir::create('trellis-run-');
    $this->dbDir = TempDir::create('trellis-run-db-');
    // A non-Git workspace with one branchy method — a guaranteed non-zero index.
    F::seedFixtureRepo($this->root, 'sloppy');
    $this->policyResult = fn(array $policy, string $kind): ?array => array_values(array_filter(
        $policy['results'],
        static fn(array $result): bool => $result['policy'] === $kind,
    ))[0] ?? null;
});

afterEach(function () {
    TempDir::remove($this->root);
    TempDir::remove($this->dbDir);
});

/**
 * A copy of `$report` whose evidence analyses are replaced (sorted by
 * provider id) and whose run metadata is pinned, re-validated.
 *
 * @param list<array<string, mixed>> $analyses
 * @return array<string, mixed>
 */
function auditWithAnalyses(array $report, array $analyses): array
{
    usort($analyses, static fn(array $a, array $b): int => strcmp($a['provider']['id'], $b['provider']['id']));
    $report['evidence']['analyses'] = $analyses;
    $report['run'] = ['auditedAt' => '2026-08-01T00:00:00.000Z'];

    return Report::evidenceAuditReport()->parse($report);
}

/** Seed a stored run into the history at `$dbPath`. */
function auditSeedStoredRun(string $dbPath, array $report): void
{
    $store = Store::openStore($dbPath);
    try {
        $store->insertAuditRun($report);
    } finally {
        $store->close();
    }
}

describe('runWorkspaceAudit', function () {
    test('audits a non-Git workspace with no credentials, tools, or writes (SPEC §8)', function () {
        $dbPath = "{$this->dbDir}/trellis.db";
        $previous = getenv('TRELLIS_DB');
        putenv("TRELLIS_DB={$dbPath}");
        try {
            $before = Snapshot::files($this->root);
            $result = Run::runWorkspaceAudit($this->root);
            expect($result['report']['schemaVersion'])->not->toBeNull()
                ->and($result['report']['score']['index'])->toBeGreaterThan(0)
                ->and($result['policy']['failed'])->toBeFalse()
                ->and(array_key_exists('baseline', $result))->toBeFalse()
                ->and(array_key_exists('historyRunId', $result))->toBeFalse()
                // Stateless: no database was opened and the workspace gained no files.
                ->and(file_exists($dbPath))->toBeFalse()
                ->and(file_exists("{$this->root}/.trellis"))->toBeFalse()
                ->and(file_exists("{$this->root}/.trellis-php"))->toBeFalse()
                ->and(Snapshot::files($this->root))->toBe($before);
        } finally {
            putenv($previous === false ? 'TRELLIS_DB' : "TRELLIS_DB={$previous}");
        }
    });

    test('db without history is an operational error', function () {
        expect(fn() => Run::runWorkspaceAudit($this->root, ['db' => "{$this->dbDir}/x.db"]))
            ->toThrow(AuditRunError::class, 'meaningful only with history');
        expect(file_exists("{$this->dbDir}/x.db"))->toBeFalse();
    });

    test('config and configPath are mutually exclusive', function () {
        $opts = [
            'config' => [
                'source' => ['exclude' => [], 'classify' => []],
                'providers' => [],
                'policy' => ['budgets' => [], 'failOnNew' => [], 'requireEvidence' => []],
            ],
            'configPath' => "{$this->root}/trellis.yaml",
        ];
        expect(fn() => Run::runWorkspaceAudit($this->root, $opts))->toThrow(AuditRunError::class, 'at most one of config');
    });

    test('an explicit --config file gates the run (declarative policy, SPEC §6.5)', function () {
        $configPath = "{$this->dbDir}/trellis.yaml";
        file_put_contents($configPath, "policy:\n  maxIndex: 0\n");
        $result = Run::runWorkspaceAudit($this->root, ['configPath' => $configPath]);
        expect($result['policy']['failed'])->toBeTrue();
        $failed = array_values(array_filter($result['policy']['results'], static fn(array $r): bool => $r['status'] === 'fail'))[0];
        expect($failed['policy'])->toBe('max-index')
            ->and($failed['reasons'][0]['code'])->toBe('index-exceeds-max');
    });

    test('an explicit --config file wins over the root trellis.yaml', function () {
        TempDir::write($this->root, ['trellis.yaml' => "policy:\n  maxIndex: 0\n"]);
        $configPath = "{$this->dbDir}/trellis.yaml";
        file_put_contents($configPath, "policy:\n  maxIndex: 100\n");
        expect(Run::runWorkspaceAudit($this->root, ['configPath' => $configPath])['policy']['failed'])->toBeFalse()
            ->and(Run::runWorkspaceAudit($this->root)['policy']['failed'])->toBeTrue();
    });

    test('an invalid --config file is an operational error naming the key', function () {
        $configPath = "{$this->dbDir}/trellis.yaml";
        file_put_contents($configPath, "policy:\n  maxIndex: 400\n");
        expect(fn() => Run::runWorkspaceAudit($this->root, ['configPath' => $configPath]))
            ->toThrow(ConfigError::class, 'policy.maxIndex');
    });

    test('a missing --config file is an operational error', function () {
        expect(fn() => Run::runWorkspaceAudit($this->root, ['configPath' => "{$this->dbDir}/absent.yaml"]))
            ->toThrow(ConfigError::class, 'cannot read config file');
    });

    test('a raw config array is parsed and defaulted like the same trellis.yaml (PHP addition)', function () {
        $configPath = "{$this->dbDir}/trellis.yaml";
        file_put_contents($configPath, "policy:\n  maxIndex: 0\n  requireEvidence:\n    - jscpd\n");
        $pinned = ['now' => F::fixtureNow()];
        $raw = Run::runWorkspaceAudit($this->root, [...$pinned, 'config' => ['policy' => ['maxIndex' => 0, 'requireEvidence' => ['jscpd']]]]);
        $file = Run::runWorkspaceAudit($this->root, [...$pinned, 'configPath' => $configPath]);
        expect($raw['policy'])->toEqual($file['policy'])
            ->and(array_column($raw['policy']['results'], 'policy'))->toBe(['max-index', 'evidence-requirement'])
            ->and($raw['policy']['failed'])->toBeTrue()
            ->and(Report::measurementPayload($raw['report']))->toEqual(Report::measurementPayload($file['report']));
        // An empty raw config is the default configuration; a parsed one re-parses to itself.
        $parsed = Config::auditConfig()->parse(['policy' => ['maxIndex' => 100]]);
        expect(Run::runWorkspaceAudit($this->root, ['config' => []])['policy'])->toEqual(Run::runWorkspaceAudit($this->root)['policy'])
            ->and(Run::runWorkspaceAudit($this->root, ['config' => $parsed])['policy']['failed'])->toBeFalse();
    });

    test('an invalid raw config array is an operational error naming the key', function () {
        expect(fn() => Run::runWorkspaceAudit($this->root, ['config' => ['policy' => ['maxIndex' => 400]]]))
            ->toThrow(ConfigError::class, 'invalid config option: policy.maxIndex')
            ->and(fn() => Run::runWorkspaceAudit($this->root, ['config' => ['policy' => ['requireEvidence' => ['trellis.duplication']]]]))
            ->toThrow(ConfigError::class, 'policy.requireEvidence');
    });

    test('an explicit baseline artifact drives the regression policy (SPEC §9)', function () {
        // Baseline the workspace clean, then re-seed it sloppy: a guaranteed regression.
        TempDir::remove($this->root);
        $this->root = TempDir::create('trellis-run-');
        F::seedFixtureRepo($this->root, 'clean');
        $first = Run::runWorkspaceAudit($this->root);
        expect($first['report']['score']['index'])->toBe(0);
        $baselinePath = "{$this->dbDir}/baseline.json";
        file_put_contents($baselinePath, AuditJson::renderAuditJson($first['report']));
        F::seedFixtureRepo($this->root, 'sloppy');
        $configPath = "{$this->dbDir}/trellis.yaml";
        file_put_contents($configPath, "policy:\n  regression: {}\n");
        $result = Run::runWorkspaceAudit($this->root, ['configPath' => $configPath, 'baselinePath' => $baselinePath]);
        expect($result['baseline']['score']['index'])->toBe($first['report']['score']['index'])
            ->and($result['policy']['failed'])->toBeTrue();
        $regression = ($this->policyResult)($result['policy'], 'score-regression');
        expect($regression['status'])->toBe('fail')
            ->and($regression['reasons'][0]['code'])->toBe('regression-exceeds-absolute');
    });

    test('an unloadable baseline artifact is an operational error, never a policy failure', function () {
        expect(fn() => Run::runWorkspaceAudit($this->root, ['baselinePath' => "{$this->dbDir}/absent.json"]))
            ->toThrow(ReportArtifactError::class);
    });

    test('history persists the run and supplies the next run\'s baseline (SPEC §10)', function () {
        $dbPath = "{$this->dbDir}/trellis.db";
        $first = Run::runWorkspaceAudit($this->root, ['history' => true, 'db' => $dbPath]);
        expect($first['historyRunId'])->toBeInt()
            // A first run has nothing to regress against.
            ->and(array_key_exists('baseline', $first))->toBeFalse()
            ->and(file_exists($dbPath))->toBeTrue();

        $second = Run::runWorkspaceAudit($this->root, ['history' => true, 'db' => $dbPath]);
        expect($second['baseline']['score']['index'])->toBe($first['report']['score']['index'])
            ->and($second['historyRunId'])->toBeInt()
            ->and($second['historyRunId'])->not->toBe($first['historyRunId']);

        $store = Store::openStore($dbPath);
        try {
            expect($store->auditRepos())->toHaveCount(1);
        } finally {
            $store->close();
        }
    });

    test('an advisory provider change between stored runs never fragments the baseline', function () {
        $dbPath = "{$this->dbDir}/trellis.db";
        $first = Run::runWorkspaceAudit($this->root); // stateless: just the report
        // A prior stored run carrying advisory jscpd evidence alongside the
        // same native scored analyses — the shape a delivered adapter records.
        $advisory = auditWithAnalyses($first['report'], [
            ...$first['report']['evidence']['analyses'],
            CompareFixtures::jscpdAnalysis(),
        ]);
        auditSeedStoredRun($dbPath, $advisory);

        $second = Run::runWorkspaceAudit($this->root, ['history' => true, 'db' => $dbPath]);
        // The advisory difference never fragments the scored basis: the stored
        // run is still the baseline (AC2), re-read from its stored provenance.
        expect($second['baseline'])->toEqual($advisory)
            ->and($second['historyRunId'])->toBeInt();
    });

    test('a changed scored measurement starts a distinct series — no stored baseline', function () {
        $dbPath = "{$this->dbDir}/trellis.db";
        $first = Run::runWorkspaceAudit($this->root);
        // A prior stored run whose scored native analysis recorded a different
        // pinned tool: same core versions, a different scored measurement.
        $analyses = $first['report']['evidence']['analyses'];
        $altered = false;
        foreach ($analyses as $index => $analysis) {
            if (!$altered && $analysis['scoring'] === 'scored' && $analysis['provider']['kind'] === 'native') {
                $analyses[$index]['provider']['toolVersion'] = '9.9.9-altered';
                $altered = true;
            }
        }
        expect($altered)->toBeTrue();
        auditSeedStoredRun($dbPath, auditWithAnalyses($first['report'], $analyses));

        $second = Run::runWorkspaceAudit($this->root, ['history' => true, 'db' => $dbPath]);
        // Incompatible scored bases never become one trend: no baseline is
        // resolved across the changed measurement, so baseline-dependent
        // policies skip rather than compare a false regression.
        expect(array_key_exists('baseline', $second))->toBeFalse()
            ->and($second['historyRunId'])->toBeInt();
    });

    test('a changed PHP grammar starts a distinct series — no stored baseline', function () {
        // PHP-only: the targeted grammar is part of the native analysis identity
        // (conventions §6.2), so a run parsed for another PHP version never
        // becomes this run's baseline.
        $dbPath = "{$this->dbDir}/trellis.db";
        $first = Run::runWorkspaceAudit($this->root);
        $analyses = array_map(static function (array $analysis): array {
            $analysis['analysis']['options']['php-version'] = '7.4';

            return $analysis;
        }, $first['report']['evidence']['analyses']);
        auditSeedStoredRun($dbPath, auditWithAnalyses($first['report'], $analyses));
        $second = Run::runWorkspaceAudit($this->root, ['history' => true, 'db' => $dbPath]);
        expect(array_key_exists('baseline', $second))->toBeFalse();
    });

    test('an explicit baseline wins over the stored history baseline', function () {
        $dbPath = "{$this->dbDir}/trellis.db";
        Run::runWorkspaceAudit($this->root, ['history' => true, 'db' => $dbPath]);
        $other = TempDir::create('trellis-run-other-');
        try {
            F::seedFixtureRepo($other, 'clean');
            $clean = Run::runWorkspaceAudit($other);
            $baselinePath = "{$this->dbDir}/clean.json";
            file_put_contents($baselinePath, AuditJson::renderAuditJson($clean['report']));
            $result = Run::runWorkspaceAudit($this->root, ['history' => true, 'db' => $dbPath, 'baselinePath' => $baselinePath]);
            expect($result['baseline']['score']['index'])->toBe($clean['report']['score']['index']);
        } finally {
            TempDir::remove($other);
        }
    });

    test('baseline-dependent policies skip (never fail) on a first run without a baseline', function () {
        $configPath = "{$this->dbDir}/trellis.yaml";
        file_put_contents($configPath, "policy:\n  regression: {}\n  failOnNew:\n    - import-cycle\n");
        $result = Run::runWorkspaceAudit($this->root, ['configPath' => $configPath]);
        expect($result['policy']['failed'])->toBeFalse();
        $skipped = array_values(array_filter($result['policy']['results'], static fn(array $r): bool => $r['status'] === 'skipped'));
        expect($skipped)->toHaveCount(2);
        foreach ($skipped as $result) {
            expect($result['reasons'][0]['code'])->toBe('baseline-absent');
        }
    });

    test('passes the pinned clock and progress sink through to the core', function () {
        $events = [];
        $result = Run::runWorkspaceAudit($this->root, [
            'now' => F::fixtureNow(),
            'onProgress' => function (array $event) use (&$events): void {
                $events[] = $event;
            },
        ]);
        expect($result['report']['run']['auditedAt'])->toBe(F::FIXTURE_NOW)
            ->and($events)->toHaveCount(16)
            ->and(array_keys($result))->toBe(['report', 'policy']);
    });
});
