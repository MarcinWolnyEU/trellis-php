<?php

declare(strict_types=1);

/*
 * Port of src/report/audit-json.test.ts — the JSON renderer: the full
 * structured report for every render fixture (the reports the real core
 * produced: AuditFixtures::auditFixture, via CoreReports), byte-stable,
 * anchored on the measurement payload, and re-validated at the boundary.
 */

use Trellis\Contract\Report;
use Trellis\Contract\Schema\SchemaError;
use Trellis\Report\AuditJson;
use Trellis\Support\Json;
use Trellis\Tests\Audit\Fixtures\AuditFixtures;
use Trellis\Tests\Report\Fixtures\CoreReports;

describe('renderAuditJson', function () {
    test('carries the full structured report for every fixture kind', function () {
        foreach (AuditFixtures::FIXTURE_KINDS as $kind) {
            $expected = CoreReports::report($kind);
            $parsed = Report::auditReport()->parse(Json::decode(AuditJson::renderAuditJson($expected)));
            expect($parsed)->toEqual($expected)
                ->and(count($parsed['findings']))->toBe(count($expected['findings']))
                ->and(array_keys($parsed['metrics']))->toBe(array_keys($expected['metrics']))
                ->and(count($parsed['safeguards']))->toBe(count($expected['safeguards']));
        }
    });

    test('serializes byte-identically for repeated renders of the same report', function () {
        $sloppy = CoreReports::report('sloppy');
        expect(AuditJson::renderAuditJson($sloppy))->toBe(AuditJson::renderAuditJson($sloppy));
    });

    test('anchors determinism on the measurement payload, not run metadata', function () {
        $sloppy = CoreReports::report('sloppy');
        $later = [...$sloppy, 'run' => ['auditedAt' => '2026-06-01T00:00:00.000Z', 'durationMs' => 999]];
        $first = Json::decode(AuditJson::renderAuditJson($sloppy));
        $second = Json::decode(AuditJson::renderAuditJson($later));
        expect(Report::measurementPayload($second))->toEqual(Report::measurementPayload($first))
            ->and($second)->not->toEqual($first);
    });

    test('refuses to publish a report that violates the §6.4 honesty invariants', function () {
        $incomplete = CoreReports::report('incomplete');
        // Flipping completeness to "complete" breaks the metric-state rollup invariant.
        $tampered = [
            ...$incomplete,
            'completeness' => 'complete',
            'score' => [...$incomplete['score'], 'partial' => false],
        ];
        expect(fn() => AuditJson::renderAuditJson($tampered))->toThrow(SchemaError::class);
    });

    test("keeps the score's direction and scoring version in the machine document", function () {
        foreach (AuditFixtures::FIXTURE_KINDS as $kind) {
            $report = CoreReports::report($kind);
            $parsed = Json::decode(AuditJson::renderAuditJson($report));
            expect($parsed['score']['direction'])->toBe('lower-is-better')
                ->and($parsed['scoringVersion'])->toBe($report['scoringVersion']);
        }
    });

    test('emits 2-space indentation, schema key order and {} for empty maps', function () {
        $json = AuditJson::renderAuditJson(CoreReports::report('clean'));
        expect($json)->toStartWith("{\n  \"schemaVersion\": \"1.2.0\",\n  \"analyzerVersion\": ")
            ->and($json)->toContain('"options": {}')
            ->and($json)->not->toContain('"options": []')
            ->and($json)->not->toEndWith("\n");
        $keys = array_keys(Json::decode($json));
        expect($keys)->toBe([
            'schemaVersion', 'analyzerVersion', 'scoringVersion', 'repo', 'sourceCoverage', 'completeness',
            'metrics', 'score', 'findings', 'safeguards', 'run', 'evidence',
        ]);
    });

    test('normalizes input key order to the schema order', function () {
        $report = CoreReports::report('clean');
        $shuffled = array_reverse($report, true);
        expect(AuditJson::renderAuditJson($shuffled))->toBe(AuditJson::renderAuditJson($report));
    });
});
