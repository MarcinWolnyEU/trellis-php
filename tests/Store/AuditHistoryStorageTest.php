<?php

declare(strict_types=1);

/*
 * Port of src/store/audit-history-storage.test.ts — audit-history
 * storage-boundary tests (plan `pl-43c5` step 8, trellis-ab01): history over
 * **shared storage**: raw foreign rows (corrupt or undecodable JSON) never
 * silently imply external-measurement compatibility, distinct repository
 * identities keep separate histories, and a real pre-existing database file
 * — written exactly the way the pre-step-8 code wrote it — keeps loading and
 * trending in place with no rewrite. Real temp-file SQLite, no mocks.
 */

use Trellis\Contract\Version;
use Trellis\Report\AuditJson;
use Trellis\Store\AuditStore;
use Trellis\Store\Store;
use Trellis\Tests\Compare\Fixtures\CompareFixtures as F;
use Trellis\Tests\Store\Fixtures\StoreFixtures as S;
use Trellis\Tests\Support\TempDir;

describe('audit history over shared storage', function () {
    beforeEach(function () {
        $this->dir = TempDir::create('trellis-audit-shared-');
        $this->store = Store::openStore("{$this->dir}/trellis.db");
    });

    afterEach(function () {
        $this->store->close();
        TempDir::remove($this->dir);
    });

    /*
     * Insert a raw `audit_runs` row the way a foreign writer might: no
     * validation, and version columns that look perfectly compatible — the
     * stored JSON, not the columns, must decide compatibility.
     */
    $insertRawRun = static function (string $dir, string $reportJson, string $auditedAt, int $index): void {
        S::insertRawRun("{$dir}/trellis.db", [
            'repo_root' => $dir,
            'repo_identity' => AuditStore::repoIdentity($dir),
            'schema_version' => '1.1.0',
            'analyzer_version' => Version::ANALYZER_VERSION,
            'scoring_version' => '0.2.0-provisional',
            'sloppiness_index' => $index,
            'partial' => 0,
            'completeness' => 'complete',
            'report_json' => $reportJson,
            'audited_at' => $auditedAt,
        ]);
    };

    test('foreign or corrupt newest rows never silently become compatible', function () use ($insertRawRun) {
        $good = F::rooted(F::evidenceReport([F::nativeComplexityAnalysis()], ['index' => 30]), $this->dir, '2026-07-01T00:00:00.000Z');
        $this->store->insertAuditRun($good);
        // A newer row whose JSON is not even parseable…
        $insertRawRun($this->dir, '}{ not json', '2026-07-02T00:00:00.000Z', 2);
        // …and a newest row whose JSON parses but is not a §6.4 report.
        $insertRawRun($this->dir, '{"schemaVersion":"1.1.0","analyzerVersion":"0.0.0"}', '2026-07-03T00:00:00.000Z', 3);

        $identity = AuditStore::repoIdentity($this->dir);
        $reference = F::rooted(F::evidenceReport([F::nativeComplexityAnalysis()], ['index' => 20]), $this->dir, '2026-07-04T00:00:00.000Z');

        // Unknown provenance reads as absent: the series keeps only the
        // decodable, scored-basis-compatible run…
        expect(array_column($this->store->compatibleAuditRuns($identity, $reference), 'sloppinessIndex'))->toBe([30]);
        // …and the baseline walk skips both foreign rows back to the good one.
        $prior = $this->store->latestCompatibleRun($identity, $reference);
        expect($prior['sloppinessIndex'])->toBe(30);
        expect($prior['auditedAt'])->toBe('2026-07-01T00:00:00.000Z');
    });

    test('distinct repository identities keep separate histories', function () {
        $roots = ["{$this->dir}/a/repo", "{$this->dir}/b/repo"];
        foreach ($roots as $root) {
            mkdir($root, 0777, true);
        }
        $first = F::rooted(F::evidenceReport([F::nativeComplexityAnalysis()], ['index' => 10]), $roots[0], '2026-07-01T00:00:00.000Z');
        $second = F::rooted(F::evidenceReport([F::nativeComplexityAnalysis()], ['index' => 20]), $roots[1], '2026-07-01T00:00:00.000Z');
        $this->store->insertAuditRun($first);
        $this->store->insertAuditRun($second);

        // Same basename, different checkouts: the identities (label#hash)
        // differ, so each series sees exactly its own repo's runs.
        $identities = $this->store->auditRepos();
        expect($identities)->toHaveCount(2);
        expect(array_unique($identities))->toHaveCount(2);
        foreach ([$first, $second] as $report) {
            $identity = AuditStore::repoIdentity($report['repo']['root']);
            expect(array_column($this->store->compatibleAuditRuns($identity, $report), 'sloppinessIndex'))
                ->toBe([$report['score']['index']]);
        }
    });
});

describe('a pre-existing history database', function () {
    beforeEach(function () {
        $this->dir = TempDir::create('trellis-audit-preexisting-');
    });

    afterEach(function () {
        TempDir::remove($this->dir);
    });

    test('rows persisted before the provider plan keep loading and trending in place', function () {
        $dbPath = "{$this->dir}/trellis.db";
        $root = "{$this->dir}/workspace";
        mkdir($root, 0777, true);
        // Simulate the on-disk state exactly as the pre-step-8 code left it:
        // rows written through the same canonical report JSON bytes.
        $db = new PDO('sqlite:' . $dbPath);
        $db->exec((string) file_get_contents(dirname(__DIR__, 2) . '/src/Store/migrations/0002-audit-runs.sql'));
        $db->exec('PRAGMA user_version = 2');
        $identity = AuditStore::repoIdentity($root);
        // Rows of the 0002 era carry the manifest-name label; migration 0003 relabels them to the root basename.
        $legacyIdentity = 'acme/history-fixture' . substr($identity, (int) strpos($identity, '#'));
        $insertAudit = static function (array $report) use ($db, $legacyIdentity): void {
            S::insertRow($db, [
                'repo_root' => $report['repo']['root'],
                'repo_identity' => $legacyIdentity,
                'schema_version' => $report['schemaVersion'],
                'analyzer_version' => $report['analyzerVersion'],
                'scoring_version' => $report['scoringVersion'],
                'sloppiness_index' => $report['score']['index'],
                'partial' => $report['score']['partial'] ? 1 : 0,
                'completeness' => $report['completeness'],
                'report_json' => AuditJson::renderAuditJson($report),
                'audited_at' => $report['run']['auditedAt'] ?? '',
            ]);
        };
        $insertAudit(F::rooted(F::preProviderReport(null, ['index' => 40]), $root, '2026-07-01T00:00:00.000Z'));
        $insertAudit(F::rooted(
            F::evidenceReport([F::nativeComplexityAnalysis()], ['index' => 30, 'schemaVersion' => '1.1.0']),
            $root,
            '2026-07-02T00:00:00.000Z',
        ));
        $insertAudit = null;
        $db = null;

        // Reopen with the current code: migration 0003 relabels the identity only (trellis-php hardening) — the
        // rows load and trend under the scored-basis selection as they were stored.
        $store = Store::openStore($dbPath);
        try {
            $probe = new PDO('sqlite:' . $dbPath, null, null, PHP_VERSION_ID >= 80400
                ? [Pdo\Sqlite::ATTR_OPEN_FLAGS => Pdo\Sqlite::OPEN_READONLY]
                : [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
            $version = (int) $probe->query('PRAGMA user_version')->fetchColumn();
            $probe = null;
            expect($version)->toBe(3);
            expect($store->auditRuns($identity))->toHaveCount(2)
                ->and($store->auditRuns($legacyIdentity))->toBe([]);
            $current = F::rooted(
                F::evidenceReport([F::jscpdAnalysis(), F::nativeComplexityAnalysis()], ['index' => 25, 'schemaVersion' => '1.1.0']),
                $root,
                '2026-07-03T00:00:00.000Z',
            );
            expect(array_column($store->compatibleAuditRuns($identity, $current), 'sloppinessIndex'))->toBe([40, 30]);
        } finally {
            $store->close();
        }
    });
});
