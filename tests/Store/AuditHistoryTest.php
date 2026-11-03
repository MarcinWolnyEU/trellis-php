<?php

declare(strict_types=1);

/*
 * Port of src/store/audit-history.test.ts — audit-history provenance and
 * compatible-series tests (plan `pl-43c5` step 8, trellis-ab01): stored
 * reports round-trip provider provenance and evidence without loss;
 * trend/baseline selection reuses the step-6 scored-basis verdicts
 * (advisory-only provider changes never fragment a series; changed scored
 * measurements or scoring bases start distinct ones; pre-provider rows keep
 * trending under their original interpretation). Real temp-file SQLite, no
 * mocks.
 */

use Trellis\Contract\Version;
use Trellis\Store\AuditStore;
use Trellis\Store\CompatibleRuns;
use Trellis\Store\Store;
use Trellis\Tests\Compare\Fixtures\CompareFixtures as F;
use Trellis\Tests\Support\TempDir;

/** The repository identity a rooted report persists under. */
function auditHistoryIdentityOf(array $report): string
{
    return AuditStore::repoIdentity($report['repo']['root']);
}

/** A second, unavailable external provider entry (the §16.2 gap-state matrix). */
function auditHistoryUnavailableDeadCode(): array
{
    return [
        'provider' => [
            'kind' => 'external',
            'id' => 'dead-code-detector',
            'toolVersion' => '1.0.0',
            'adapterVersion' => '0.1.0',
            'mode' => 'entry-files',
            'options' => [],
        ],
        'state' => 'unavailable',
        'scoring' => 'advisory',
        'metricIds' => [],
        'reason' => 'the pinned tool is not installed',
    ];
}

/** The §6.4 report a stored run's `report_json` decodes to. */
function auditHistoryDecoded(array $run): array
{
    return CompatibleRuns::decodedStoredReport($run)
        ?? throw new RuntimeException("stored run {$run['id']} must decode to a §6.4 report");
}

/** The evidence area of an evidence-carrying report. */
function auditHistoryEvidenceOf(array $report): array
{
    if ($report['schemaVersion'] !== Version::SCHEMA_VERSION) {
        throw new RuntimeException('expected an evidence-carrying (schema 1.2.0) report');
    }

    return $report['evidence'];
}

describe('audit history provenance and compatible series', function () {
    beforeEach(function () {
        $this->dir = TempDir::create('trellis-audit-history-');
        $this->store = Store::openStore("{$this->dir}/trellis.db");
    });

    afterEach(function () {
        $this->store->close();
        TempDir::remove($this->dir);
    });

    test('insertAuditRun round-trips provider provenance and evidence without loss', function () {
        $report = F::rooted(
            F::evidenceReport([F::nativeComplexityAnalysis(), F::jscpdAnalysis(), auditHistoryUnavailableDeadCode()]),
            $this->dir,
            '2026-07-01T00:00:00.000Z',
        );
        $this->store->insertAuditRun($report);

        $latest = $this->store->latestAuditRun(auditHistoryIdentityOf($report));
        expect($latest)->not->toBeNull();
        // The full evidence area — provider identity, analysis identity,
        // observed coverage, namespaced metrics/findings, gap states —
        // survives the render → persist → read round-trip without loss.
        $decoded = auditHistoryDecoded($latest);
        expect(auditHistoryEvidenceOf($decoded))->toEqual(auditHistoryEvidenceOf($report));
        expect(CompatibleRuns::decodedStoredReport($latest))->toEqual($report);
    });

    test('an advisory-only provider change never fragments the native score series', function () {
        $native = F::rooted(F::evidenceReport([F::nativeComplexityAnalysis()], ['index' => 30]), $this->dir, '2026-07-01T00:00:00.000Z');
        $added = F::rooted(
            F::evidenceReport([F::jscpdAnalysis(), F::nativeComplexityAnalysis()], ['index' => 25]),
            $this->dir,
            '2026-07-02T00:00:00.000Z',
        );
        $upgraded = F::rooted(
            F::evidenceReport([F::jscpdAnalysis(['toolVersion' => '5.3.0']), F::nativeComplexityAnalysis()], ['index' => 20]),
            $this->dir,
            '2026-07-03T00:00:00.000Z',
        );
        $removed = F::rooted(F::evidenceReport([F::nativeComplexityAnalysis()], ['index' => 15]), $this->dir, '2026-07-04T00:00:00.000Z');
        // The next audit drops the advisory provider again — it is the
        // reference, not a stored row (the read happens before the write).
        foreach ([$native, $added, $upgraded] as $report) {
            $this->store->insertAuditRun($report);
        }

        $identity = auditHistoryIdentityOf($native);
        // The series anchored at the latest run keeps every point: adding,
        // upgrading, or removing an advisory provider is not a scored-basis
        // change (§16.6), so the native score history never fragments.
        expect(array_column($this->store->compatibleAuditRuns($identity, $removed), 'sloppinessIndex'))->toBe([30, 25, 20]);
        expect(array_column($this->store->sloppinessTrend($identity, $removed), 'index'))->toBe([30, 25, 20]);
        // The baseline for the next audit is still the latest compatible run —
        // the advisory jscpd upgrade on it never fragments the selection.
        $prior = $this->store->latestCompatibleRun($identity, $removed);
        expect($prior['sloppinessIndex'])->toBe(20);
        expect($prior['auditedAt'])->toBe('2026-07-03T00:00:00.000Z');
    });

    test('a changed scored measurement starts a distinct series, and selection walks back', function () {
        $before = F::rooted(F::evidenceReport([F::nativeComplexityAnalysis()], ['index' => 30]), $this->dir, '2026-07-01T00:00:00.000Z');
        // Same core versions, but the scored analysis's recorded producer
        // semantics changed (a different pinned tool): the version triple
        // alone never establishes comparable measurements.
        $altered = F::rooted(
            F::evidenceReport([F::nativeComplexityAnalysis(['toolVersion' => '9.9.9'])], ['index' => 5]),
            $this->dir,
            '2026-07-02T00:00:00.000Z',
        );
        $after = F::rooted(F::evidenceReport([F::nativeComplexityAnalysis()], ['index' => 20]), $this->dir, '2026-07-03T00:00:00.000Z');
        // `after` is the next audit — the reference, not a stored row.
        foreach ([$before, $altered] as $report) {
            $this->store->insertAuditRun($report);
        }

        $identity = auditHistoryIdentityOf($before);
        // Anchored at the next audit, the altered run is excluded — never a
        // silent false trend across the changed scored measurement — and the
        // baseline walk skips it back to the latest compatible run, rather than
        // accepting the latest row blindly.
        expect(array_column($this->store->compatibleAuditRuns($identity, $after), 'sloppinessIndex'))->toBe([30]);
        $prior = $this->store->latestCompatibleRun($identity, $after);
        expect($prior['sloppinessIndex'])->toBe(30);
        expect($prior['auditedAt'])->toBe('2026-07-01T00:00:00.000Z');
        // A run stored on the altered basis anchors its own distinct series.
        expect(array_column($this->store->compatibleAuditRuns($identity, $altered), 'sloppinessIndex'))->toBe([5]);
    });

    test('a changed scoring basis (declared scored analyses) never becomes one trend', function () {
        $one = F::rooted(
            F::evidenceReport(
                [
                    F::nativeComplexityAnalysis(),
                    F::nativeComplexityAnalysis(['id' => 'trellis.erosion', 'metricIds' => ['erosion.todo-count']]),
                ],
                ['index' => 40],
            ),
            $this->dir,
            '2026-07-01T00:00:00.000Z',
        );
        $two = F::rooted(F::evidenceReport([F::nativeComplexityAnalysis()], ['index' => 10]), $this->dir, '2026-07-02T00:00:00.000Z');
        $this->store->insertAuditRun($one);
        $this->store->insertAuditRun($two);

        $identity = auditHistoryIdentityOf($one);
        // Different scored analysis sets (and scored metric catalogs): the
        // score's inputs are not the same set, so neither anchors a series
        // containing the other.
        expect(array_column($this->store->compatibleAuditRuns($identity, $one), 'sloppinessIndex'))->toBe([40]);
        expect(array_column($this->store->compatibleAuditRuns($identity, $two), 'sloppinessIndex'))->toBe([10]);
        expect($this->store->latestCompatibleRun($identity, $two)['sloppinessIndex'])->toBe(10);
    });

    test('pre-provider rows keep loading and trending with their original interpretation', function () {
        $early = F::rooted(F::preProviderReport(null, ['index' => 40]), $this->dir, '2026-07-01T00:00:00.000Z');
        $later = F::rooted(F::preProviderReport(null, ['index' => 35]), $this->dir, '2026-07-02T00:00:00.000Z');
        $current = F::rooted(
            F::evidenceReport([F::jscpdAnalysis(), F::nativeComplexityAnalysis()], ['index' => 25, 'schemaVersion' => '1.1.0']),
            $this->dir,
            '2026-07-03T00:00:00.000Z',
        );
        foreach ([$early, $later, $current] as $report) {
            $this->store->insertAuditRun($report);
        }

        $identity = auditHistoryIdentityOf($early);
        // The pre-provider rows read as schema 1.0.0, never relabeled as
        // carrying provider provenance…
        expect(array_map(
            static fn(array $run): string => auditHistoryDecoded($run)['schemaVersion'],
            $this->store->auditRuns($identity),
        ))->toBe(['1.0.0', '1.0.0', '1.1.0']);
        // …and the series anchored at the current run spans them: the scored
        // measurement body is unchanged across the additive schema span and the
        // advisory jscpd evidence, so the native score history continues.
        expect(array_column($this->store->compatibleAuditRuns($identity, $current), 'sloppinessIndex'))->toBe([40, 35, 25]);
    });

    test('a gap-state advisory analysis never fragments a series (partial analyses trend)', function () {
        $complete = F::rooted(F::evidenceReport([F::nativeComplexityAnalysis()], ['index' => 20]), $this->dir, '2026-07-01T00:00:00.000Z');
        $partial = F::rooted(
            F::evidenceReport([F::jscpdAnalysis(['state' => 'incomplete']), F::nativeComplexityAnalysis()], ['index' => 18]),
            $this->dir,
            '2026-07-02T00:00:00.000Z',
        );
        $this->store->insertAuditRun($complete);
        $this->store->insertAuditRun($partial);

        $identity = auditHistoryIdentityOf($complete);
        // An advisory analysis that ran partially degrades the evidence, not
        // the scored basis: the run still trends (§16.2), and its stored report
        // carries the gap — the native headline stays complete.
        $trend = $this->store->sloppinessTrend($identity, $partial);
        expect(array_column($trend, 'index'))->toBe([20, 18]);
        expect($trend[1]['partial'])->toBeFalse();
        expect($trend[1]['completeness'])->toBe('complete');
        $priorRow = $this->store->latestCompatibleRun($identity, $partial);
        expect($priorRow)->not->toBeNull();
        $jscpd = array_values(array_filter(
            auditHistoryEvidenceOf(auditHistoryDecoded($priorRow))['analyses'],
            static fn(array $entry): bool => $entry['provider']['id'] === 'jscpd',
        ));
        expect($jscpd[0]['state'])->toBe('incomplete');
    });
});
