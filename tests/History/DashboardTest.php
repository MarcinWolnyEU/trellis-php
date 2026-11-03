<?php

declare(strict_types=1);

/*
 * Port of src/history/dashboard.test.ts — the `trellis report` dashboard
 * projection over the central store: latest-run snapshot with the compatible
 * index delta, scored-basis-compatible per-repo series, scope filters, and
 * foreign rows that never imply a series.
 */

use Trellis\Contract\Version;
use Trellis\History\Dashboard;
use Trellis\History\Run;
use Trellis\Store\AuditStore;
use Trellis\Store\Store;
use Trellis\Tests\Compare\Fixtures\CompareFixtures as F;
use Trellis\Tests\Contract\Fixtures\ReportFixtures;
use Trellis\Tests\Store\Fixtures\StoreFixtures as S;
use Trellis\Tests\Support\TempDir;

/** An evidence area over the given analyses. */
function dashboardTestEvidence(array ...$analyses): array
{
    return ['completeness' => 'complete', 'analyses' => $analyses];
}

describe('buildHistory', function () {
    beforeEach(function () {
        $this->store = Store::openStore(':memory:');
        $this->identity = AuditStore::repoIdentity('/tmp/fixture');
    });

    afterEach(function () {
        $this->store->close();
    });

    test('an empty store yields empty sections', function () {
        $report = Dashboard::buildHistory($this->store);
        expect($report['audits']['snapshot'])->toBe([]);
        expect($report['audits']['repos'])->toBe([]);
        expect($report['scope'])->toBe(['repo' => null, 'since' => null]);
    });

    test('snapshots the latest audit run per repo with the compatible index delta', function () {
        $this->store->insertAuditRun(S::makeAuditReport(['index' => 10, 'auditedAt' => '2026-06-01T00:00:00.000Z']));
        $this->store->insertAuditRun(S::makeAuditReport(['index' => 14, 'auditedAt' => '2026-06-06T00:00:00.000Z']));
        $report = Dashboard::buildHistory($this->store);
        expect($report['audits']['snapshot'])->toHaveCount(1);
        $entry = $report['audits']['snapshot'][0];
        expect($entry)->toBe([
            'repo' => $this->identity,
            'index' => 14,
            'partial' => false,
            'completeness' => 'complete',
            'scoringVersion' => Version::SCORING_VERSION,
            'auditedAt' => '2026-06-06T00:00:00.000Z',
            'runs' => 2,
            // Positive delta = worse (lower is better).
            'indexDelta' => 4,
        ]);
    });

    test('a first run has a null index delta', function () {
        $this->store->insertAuditRun(S::makeAuditReport(['index' => 7]));
        expect(Dashboard::buildHistory($this->store)['audits']['snapshot'][0]['indexDelta'])->toBeNull();
    });

    test('the per-repo series selects only §3.5-compatible runs', function () {
        $this->store->insertAuditRun(S::makeAuditReport([
            'index' => 30,
            'scoringVersion' => '0.0.1-old',
            'auditedAt' => '2026-06-01T00:00:00.000Z',
        ]));
        $this->store->insertAuditRun(S::makeAuditReport(['index' => 10, 'auditedAt' => '2026-06-02T00:00:00.000Z']));
        $this->store->insertAuditRun(S::makeAuditReport(['index' => 12, 'auditedAt' => '2026-06-03T00:00:00.000Z']));
        $report = Dashboard::buildHistory($this->store);
        // The old-scoring-version run is a different scale — excluded, never trended.
        expect(array_column($report['audits']['repos'][0]['runs'], 'index'))->toBe([10, 12]);
        expect(array_keys($report['audits']['repos'][0]['runs'][0]))
            ->toBe(['auditedAt', 'index', 'partial', 'completeness', 'scoringVersion']);
        // The delta spans the two compatible runs only.
        expect($report['audits']['snapshot'][0]['indexDelta'])->toBe(2);
    });

    test('the since window floors the series and run count but not the snapshot', function () {
        $this->store->insertAuditRun(S::makeAuditReport(['index' => 10, 'auditedAt' => '2026-06-01T00:00:00.000Z']));
        $this->store->insertAuditRun(S::makeAuditReport(['index' => 14, 'auditedAt' => '2026-06-06T00:00:00.000Z']));
        $report = Dashboard::buildHistory($this->store, ['since' => '2026-06-05T00:00:00.000Z']);
        expect($report['scope']['since'])->toBe('2026-06-05T00:00:00.000Z');
        expect($report['audits']['snapshot'][0]['runs'])->toBe(1);
        expect(array_column($report['audits']['repos'][0]['runs'], 'index'))->toBe([14]);
    });

    test('the repo filter narrows both sections', function () {
        $this->store->insertAuditRun(S::makeAuditReport(['root' => '/tmp/a', 'identity' => 'a']));
        $this->store->insertAuditRun(S::makeAuditReport(['root' => '/tmp/b', 'identity' => 'b']));
        $identity = AuditStore::repoIdentity('/tmp/a');
        $report = Dashboard::buildHistory($this->store, ['repo' => $identity]);
        expect(array_column($report['audits']['snapshot'], 'repo'))->toBe([$identity]);
        expect(array_column($report['audits']['repos'], 'repo'))->toBe([$identity]);
        expect($report['scope'])->toBe(['repo' => $identity, 'since' => null]);
    });

    test('an advisory-only provider change never fragments the per-repo series', function () {
        $native = ReportFixtures::fixtureNativeAnalysis(['complexity.average-cc']);
        $this->store->insertAuditRun(S::makeAuditReport([
            'index' => 30,
            'auditedAt' => '2026-07-01T00:00:00.000Z',
            'evidence' => dashboardTestEvidence($native),
        ]));
        // An advisory external provider is added, then upgraded, then dropped.
        $this->store->insertAuditRun(S::makeAuditReport([
            'index' => 25,
            'auditedAt' => '2026-07-02T00:00:00.000Z',
            'evidence' => dashboardTestEvidence(F::jscpdAnalysis(), $native),
        ]));
        $this->store->insertAuditRun(S::makeAuditReport([
            'index' => 20,
            'auditedAt' => '2026-07-03T00:00:00.000Z',
            'evidence' => dashboardTestEvidence(F::jscpdAnalysis(['toolVersion' => '5.3.0']), $native),
        ]));
        $this->store->insertAuditRun(S::makeAuditReport([
            'index' => 18,
            'auditedAt' => '2026-07-04T00:00:00.000Z',
            'evidence' => dashboardTestEvidence($native),
        ]));

        $report = Dashboard::buildHistory($this->store);
        // The native score series spans every run (§16.6): advisory provider
        // changes never fragment it, and the delta spans the last two points.
        expect(array_column($report['audits']['repos'][0]['runs'], 'index'))->toBe([30, 25, 20, 18]);
        expect($report['audits']['snapshot'][0]['indexDelta'])->toBe(-2);
    });

    test('a changed scored basis starts a distinct, clearly marked series', function () {
        $altered = dashboardTestEvidence(F::nativeComplexityAnalysis([
            'toolVersion' => '9.9.9',
            'metricIds' => ['complexity.average-cc'],
        ]));
        $this->store->insertAuditRun(S::makeAuditReport(['index' => 30, 'auditedAt' => '2026-07-01T00:00:00.000Z']));
        // The scored analysis's pinned tool changed: same core versions, a
        // different scored measurement.
        $this->store->insertAuditRun(S::makeAuditReport([
            'index' => 5,
            'auditedAt' => '2026-07-02T00:00:00.000Z',
            'evidence' => $altered,
        ]));

        // While the altered basis is the latest run, its series restarts: the
        // old run never silently joins it, and the delta reads as a first run.
        $report = Dashboard::buildHistory($this->store);
        expect(array_column($report['audits']['repos'][0]['runs'], 'index'))->toBe([5]);
        expect($report['audits']['snapshot'][0]['indexDelta'])->toBeNull();

        // A later run back on the original basis anchors its own series: the
        // altered run is excluded — a distinct series, never a false trend.
        $this->store->insertAuditRun(S::makeAuditReport(['index' => 20, 'auditedAt' => '2026-07-03T00:00:00.000Z']));
        $report = Dashboard::buildHistory($this->store);
        expect(array_column($report['audits']['repos'][0]['runs'], 'index'))->toBe([30, 20]);
        expect($report['audits']['snapshot'][0]['indexDelta'])->toBe(-10);
    });

    test('a latest foreign row headlines the snapshot but never implies a series', function () {
        $dir = TempDir::create('trellis-history-foreign-');
        $fileStore = Store::openStore("{$dir}/trellis.db");
        try {
            $fileStore->insertAuditRun(S::makeAuditReport(['root' => $dir, 'index' => 12, 'auditedAt' => '2026-07-01T00:00:00.000Z']));
            // A foreign writer's newest row: columns that look fine, JSON that is
            // not a report this trellis can interpret.
            S::insertRawRun("{$dir}/trellis.db", [
                'repo_root' => $dir,
                'repo_identity' => AuditStore::repoIdentity($dir),
                'schema_version' => Version::SCHEMA_VERSION,
                'analyzer_version' => Version::ANALYZER_VERSION,
                'scoring_version' => Version::SCORING_VERSION,
                'sloppiness_index' => 99,
                'partial' => 0,
                'completeness' => 'complete',
                'report_json' => '{"schemaVersion":"1.1.0"}',
                'audited_at' => '2026-07-02T00:00:00.000Z',
            ]);

            $report = Dashboard::buildHistory($fileStore);
            $identity = AuditStore::repoIdentity($dir);
            // The snapshot headlines the latest row's recorded columns…
            expect($report['audits']['snapshot'][0]['repo'])->toBe($identity);
            expect($report['audits']['snapshot'][0]['index'])->toBe(99);
            // …but its unknown provenance implies neither a comparable series
            // nor an index delta (AC: unknown provenance is never compatibility).
            expect($report['audits']['repos'])->toBe([]);
            expect($report['audits']['snapshot'][0]['indexDelta'])->toBeNull();
        } finally {
            $fileStore->close();
            TempDir::remove($dir);
        }
    });
});

describe('buildReport', function () {
    test('opens the store, projects the dashboard and closes it again', function () {
        // Not in upstream's suite (run.ts has no test): the service wiring.
        $dir = TempDir::create('trellis-history-run-');
        try {
            $store = Store::openStore("{$dir}/trellis.db");
            $store->insertAuditRun(S::makeAuditReport(['root' => $dir, 'index' => 9]));
            $store->close();

            $report = Run::buildReport(['db' => "{$dir}/trellis.db", 'repo' => '', 'since' => '']);
            expect($report['scope'])->toBe(['repo' => null, 'since' => null]);
            expect(array_column($report['audits']['snapshot'], 'index'))->toBe([9]);
        } finally {
            TempDir::remove($dir); // succeeds only when the handle was released
        }
    });
});
