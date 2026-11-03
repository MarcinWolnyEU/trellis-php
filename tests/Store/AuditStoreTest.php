<?php

declare(strict_types=1);

/*
 * Port of src/store/audit-store.test.ts — audit run storage, compatible run
 * selection and disabled persistence over real temp-file SQLite (no mocks).
 */

use Trellis\Audit\Audit;
use Trellis\Contract\Version;
use Trellis\Report\AuditJson;
use Trellis\Store\AuditStore;
use Trellis\Store\Migrate;
use Trellis\Store\Store;
use Trellis\Tests\Audit\Fixtures\AuditFixtures;
use Trellis\Tests\Audit\Fixtures\Snapshot;
use Trellis\Tests\Store\Fixtures\StoreFixtures as S;
use Trellis\Tests\Support\TempDir;

describe('migration 0002', function () {
    test('creates the audit history table in a fresh database', function () {
        $db = new PDO('sqlite::memory:');
        Migrate::migrate($db);
        $names = $db->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        expect($names)->toContain('audit_runs');
    });
});

describe('audit run storage', function () {
    beforeEach(function () {
        $this->dir = TempDir::create('trellis-audit-store-');
        $this->store = Store::openStore("{$this->dir}/trellis.db");
    });

    afterEach(function () {
        $this->store->close();
        TempDir::remove($this->dir);
    });

    test('insertAuditRun round-trips a §6.4 report with a sloppiness-tagged row', function () {
        $report = S::makeAuditReport(['root' => $this->dir, 'index' => 27]);
        $runId = $this->store->insertAuditRun($report);
        expect($runId)->toBeGreaterThan(0);

        $identity = AuditStore::repoIdentity($this->dir);
        $latest = $this->store->latestAuditRun($identity);
        expect($latest)->not->toBeNull();
        expect($latest['kind'])->toBe('sloppiness');
        expect($latest['id'])->toBe($runId);
        expect($latest['repoRoot'])->toBe($report['repo']['root']);
        expect($latest['repoIdentity'])->toBe($identity);
        expect($latest['sloppinessIndex'])->toBe(27);
        expect($latest['partial'])->toBeFalse();
        expect($latest['completeness'])->toBe('complete');
        expect($latest['schemaVersion'])->toBe(Version::SCHEMA_VERSION);
        expect($latest['auditedAt'])->toBe('2026-06-06T00:00:00.000Z');
        expect($latest['reportJson'])->toBe(AuditJson::renderAuditJson($report));
        expect(AuditStore::storedAuditReport($latest))->toEqual($report);
        expect(array_keys($latest))->toBe([
            'kind', 'id', 'repoRoot', 'repoIdentity', 'schemaVersion', 'analyzerVersion', 'scoringVersion',
            'sloppinessIndex', 'partial', 'completeness', 'reportJson', 'auditedAt',
        ]);
    });

    test('a fractional index round-trips exactly', function () {
        // Not in upstream's suite: the REAL column keeps the shortest
        // round-trip value, never PHP's 14-digit float-to-string precision.
        $this->store->insertAuditRun(S::makeAuditReport(['root' => $this->dir, 'index' => 27.123456789012345]));
        $latest = $this->store->latestAuditRun(AuditStore::repoIdentity($this->dir));
        expect($latest['sloppinessIndex'])->toBe(27.123456789012345);
    });

    test('rejects an invalid report before anything is written', function () {
        $report = S::makeAuditReport(['root' => $this->dir]);
        $report['completeness'] = 'incomplete';
        expect(fn() => $this->store->insertAuditRun($report))->toThrow(Trellis\Contract\Schema\SchemaError::class);
        expect($this->store->auditRepos())->toBe([]);
    });

    test('two audits with an equal payload at a pinned auditedAt persist identical JSON', function () {
        $report = S::makeAuditReport(['root' => $this->dir]);
        $first = $this->store->insertAuditRun($report);
        $second = $this->store->insertAuditRun($report);
        expect($second)->not->toBe($first);

        $runs = $this->store->auditRuns(AuditStore::repoIdentity($this->dir));
        expect($runs)->toHaveCount(2);
        expect($runs[0]['reportJson'])->toBe($runs[1]['reportJson']);
    });

    test('auditRuns orders oldest-first and honors a since floor', function () {
        $this->store->insertAuditRun(S::makeAuditReport(['root' => $this->dir, 'auditedAt' => '2026-01-01T00:00:00.000Z', 'index' => 30]));
        $this->store->insertAuditRun(S::makeAuditReport(['root' => $this->dir, 'auditedAt' => '2026-03-01T00:00:00.000Z', 'index' => 20]));
        $this->store->insertAuditRun(S::makeAuditReport(['root' => $this->dir, 'auditedAt' => '2026-05-01T00:00:00.000Z', 'index' => 10]));

        $identity = AuditStore::repoIdentity($this->dir);
        expect(array_column($this->store->auditRuns($identity), 'sloppinessIndex'))->toBe([30, 20, 10]);
        expect(array_column($this->store->auditRuns($identity, '2026-02-01T00:00:00.000Z'), 'sloppinessIndex'))->toBe([20, 10]);
    });

    test('auditRepos lists distinct identities with recorded audit runs, sorted', function () {
        expect($this->store->auditRepos())->toBe([]);
        $this->store->insertAuditRun(S::makeAuditReport(['root' => "{$this->dir}/b-repo"]));
        $this->store->insertAuditRun(S::makeAuditReport(['root' => "{$this->dir}/a-repo"]));
        $this->store->insertAuditRun(S::makeAuditReport(['root' => "{$this->dir}/b-repo"]));
        // Sorted by the full identity string (label#hash), not by path.
        $expected = [
            AuditStore::repoIdentity("{$this->dir}/a-repo"),
            AuditStore::repoIdentity("{$this->dir}/b-repo"),
        ];
        sort($expected, SORT_STRING);
        expect($this->store->auditRepos())->toBe($expected);
    });

    test('reopening an existing DB preserves recorded audit runs', function () {
        $this->store->insertAuditRun(S::makeAuditReport(['root' => $this->dir, 'index' => 42]));
        $this->store->close();

        $reopened = Store::openStore("{$this->dir}/trellis.db");
        $latest = $reopened->latestAuditRun(AuditStore::repoIdentity($this->dir));
        expect($latest['sloppinessIndex'])->toBe(42);
        $this->store = $reopened; // hand back to afterEach for cleanup
    });
});

describe('compatible run selection', function () {
    beforeEach(function () {
        $this->dir = TempDir::create('trellis-compat-');
        $this->store = Store::openStore("{$this->dir}/trellis.db");
    });

    afterEach(function () {
        $this->store->close();
        TempDir::remove($this->dir);
    });

    /*
     * Simulate a foreign `audit_runs` row carrying a schema version this
     * trellis can neither write nor read (a second raw connection to the
     * same database — insertAuditRun validates, and trellis writes only
     * versions it can read, §16.6): the read path must skip it, never
     * silently trend it.
     */
    $insertForeignSchemaRun = static function (string $dir, string $auditedAt, int $index): void {
        S::insertRawRun("{$dir}/trellis.db", [
            'repo_root' => '/tmp/fixture',
            'repo_identity' => AuditStore::repoIdentity($dir),
            'schema_version' => '0.0.0-legacy-schema',
            'analyzer_version' => Version::ANALYZER_VERSION,
            'scoring_version' => Version::SCORING_VERSION,
            'sloppiness_index' => $index,
            'partial' => 0,
            'completeness' => 'complete',
            'report_json' => '{}',
            'audited_at' => $auditedAt,
        ]);
    };

    test('a pull request renaming the package keeps its baseline (trellis-php hardening)', function () {
        $before = S::makeAuditReport(['root' => $this->dir, 'index' => 10]);
        $before['repo']['identity'] = 'acme/app';
        $this->store->insertAuditRun($before);
        $renamed = S::makeAuditReport(['root' => $this->dir, 'index' => 90]);
        $renamed['repo']['identity'] = 'acme/brand-new-name';

        $identity = AuditStore::repoIdentity($this->dir);
        expect($this->store->latestCompatibleRun($identity, $renamed)['sloppinessIndex'] ?? null)->toBe(10);
        $this->store->insertAuditRun($renamed);
        expect(array_column($this->store->auditRuns($identity), 'sloppinessIndex'))->toBe([10, 90])
            ->and($this->store->auditRepos())->toBe([$identity]);
    });

    test('latestCompatibleRun skips newer runs with incompatible scored bases', function () {
        $current = S::makeAuditReport(['root' => $this->dir]);
        $identity = AuditStore::repoIdentity($this->dir);

        $this->store->insertAuditRun(S::makeAuditReport(['root' => $this->dir, 'auditedAt' => '2026-01-01T00:00:00.000Z', 'index' => 30]));
        // Newer, but scored with a different formula — never a baseline candidate.
        $this->store->insertAuditRun(S::makeAuditReport([
            'root' => $this->dir,
            'auditedAt' => '2026-02-01T00:00:00.000Z',
            'index' => 1,
            'scoringVersion' => '9.9.9-experimental',
        ]));
        // Newer still, but from a different analyzer release.
        $this->store->insertAuditRun(S::makeAuditReport([
            'root' => $this->dir,
            'auditedAt' => '2026-03-01T00:00:00.000Z',
            'index' => 2,
            'analyzerVersion' => '0.0.0-ancient',
        ]));

        $prior = $this->store->latestCompatibleRun($identity, $current);
        expect($prior['sloppinessIndex'])->toBe(30);
        expect($prior['auditedAt'])->toBe('2026-01-01T00:00:00.000Z');
    });

    test('compatible trends contain only scored-basis-compatible runs, oldest first', function () use ($insertForeignSchemaRun) {
        $current = S::makeAuditReport(['root' => $this->dir]);
        $identity = AuditStore::repoIdentity($this->dir);

        $this->store->insertAuditRun(S::makeAuditReport(['root' => $this->dir, 'auditedAt' => '2026-01-01T00:00:00.000Z', 'index' => 30]));
        // Newer still, but carrying a schema version this trellis can neither
        // write nor read — a foreign row simulated with a direct insert, never
        // silently joined into a trend.
        $insertForeignSchemaRun($this->dir, '2026-03-01T00:00:00.000Z', 99);
        $this->store->insertAuditRun(S::makeAuditReport(['root' => $this->dir, 'auditedAt' => '2026-04-01T00:00:00.000Z', 'index' => 10]));

        expect(array_column($this->store->compatibleAuditRuns($identity, $current), 'sloppinessIndex'))->toBe([30, 10]);

        $trend = $this->store->sloppinessTrend($identity, $current);
        expect(array_column($trend, 'index'))->toBe([30, 10]);
        expect(array_column($trend, 'auditedAt'))->toBe(['2026-01-01T00:00:00.000Z', '2026-04-01T00:00:00.000Z']);
        foreach ($trend as $point) {
            expect($point['partial'])->toBeFalse()
                ->and($point['completeness'])->toBe('complete');
        }
        expect(array_keys($trend[0]))->toBe(['auditedAt', 'index', 'partial', 'completeness']);

        // The since floor applies to the compatible series too.
        expect(array_column($this->store->sloppinessTrend($identity, $current, '2026-02-15T00:00:00.000Z'), 'index'))->toBe([10]);
    });
});

describe('disabled persistence', function () {
    beforeEach(function () {
        $this->dir = TempDir::create('trellis-nopersist-');
    });

    afterEach(function () {
        TempDir::remove($this->dir);
    });

    test('a fresh store records nothing until an insert is explicitly requested', function () {
        $store = Store::openStore("{$this->dir}/trellis.db");
        try {
            expect($store->auditRepos())->toBe([]);
            expect($store->latestAuditRun(AuditStore::repoIdentity($this->dir)))->toBeNull();
            expect($store->sloppinessTrend(AuditStore::repoIdentity($this->dir), S::makeAuditReport()))->toBe([]);
        } finally {
            $store->close();
        }
    });

    test('the audit core runs with no store at all, and its report persists only on demand', function () {
        // Seed a minimal clean workspace (same shape as the audit-core fixtures).
        TempDir::write($this->dir, [
            'composer.json' => AuditFixtures::composerJson('fixture/nopersist'),
            'src/Alpha.php' => AuditFixtures::phpClass(
                'Alpha',
                "    public static function alpha(int \$input): int\n    {\n        if (\$input > 0) {\n"
                    . "            return \$input * 2;\n        }\n\n        return 0;\n    }\n",
            ),
        ]);
        $before = Snapshot::files($this->dir);

        // No store is opened anywhere: the audit is stateless and zero-footprint.
        $report = Audit::auditWorkspace($this->dir, ['now' => new DateTimeImmutable('2026-06-06T00:00:00.000Z')]);
        expect($report['repo']['identity'])->toBe('fixture/nopersist')
            ->and(Snapshot::files($this->dir))->toBe($before);

        // Persisting is an explicit, separate step against a store the caller opened.
        $store = Store::openStore("{$this->dir}/.trellis-history.db");
        try {
            expect($store->auditRepos())->toBe([]);
            $store->insertAuditRun($report);
            $stored = $store->latestAuditRun(AuditStore::repoIdentity($this->dir));
            expect($stored)->not->toBeNull();
            expect(AuditStore::storedAuditReport($stored))->toEqual($report);
        } finally {
            $store->close();
        }
    });
});
