<?php

declare(strict_types=1);

/*
 * Version-aware report-contract tests (SPEC §16.6): the evidence-carrying
 * reports — per-analysis provenance/status, overall evidence completeness
 * independent from score completeness — and the pre-provider schema-1.0.0
 * artifacts that must keep their original interpretation.
 */

use Trellis\Contract\Report;
use Trellis\Contract\Version;
use Trellis\Support\Json;
use Trellis\Tests\Contract\Fixtures\SampleReports;

describe('auditReport schema (version-aware, §16.6)', function () {
    test('round-trips a full valid evidence-carrying report', function () {
        $report = SampleReports::evidenceReport();
        $parsed = Report::auditReport()->parse($report);
        expect($parsed)->toEqual($report)
            ->and($parsed['schemaVersion'])->toBe(Version::SCHEMA_VERSION);
    });

    test('rejects a pre-provider report relabeled with an evidence area', function () {
        expect(Report::auditReport()->accepts([...SampleReports::evidenceReport(), 'schemaVersion' => Version::PRE_PROVIDER_SCHEMA_VERSION]))
            ->toBeFalse();
        // And a pre-provider report keeps its original interpretation: the
        // headline still folds the metric-state rollup.
        $legacy = SampleReports::withIncompleteMetric(SampleReports::baseReport());
        expect(Report::auditReport()->accepts([...$legacy, 'completeness' => 'incomplete']))->toBeFalse();
    });

    test('rejects unknown schema versions actionably, naming the supported ones', function () {
        foreach (['0.9.0', '1.3.0', '2.0.0'] as $version) {
            $result = Report::auditReport()->safeParse([...SampleReports::evidenceReport(), 'schemaVersion' => $version]);
            expect($result->success)->toBeFalse();
            $message = implode('; ', array_column($result->issues(), 'message'));
            expect($message)->toContain('1.0.0')
                ->and($message)->toContain('1.1.0')
                ->and($result->issues()[0]['path'])->toBe(['schemaVersion']);
        }
    });

    test('carriedAnalyses reads version-aware: pre-provider reports carry none, never provider provenance', function () {
        expect(Report::carriedAnalyses(SampleReports::baseReport()))->toBe([]);
        $report = Report::auditReport()->parse(SampleReports::evidenceReport());
        expect(array_map(static fn(array $analysis): string => $analysis['provider']['id'], Report::carriedAnalyses($report)))
            ->toBe(['trellis.duplication']);
    });

    test('requires identity on current-schema hotspots and rejects it on schema 1.1.0', function () {
        $current = SampleReports::evidenceReport();
        $withoutIdentity = [...$current, 'findings' => SampleReports::baseReport()['findings']];
        $missing = Report::auditReport()->safeParse($withoutIdentity);
        expect($missing->success)->toBeFalse()
            ->and($missing->issues()[0]['message'])->toBe('schema 1.2.0 hotspots require identity')
            ->and(Report::auditReport()->accepts([...$withoutIdentity, 'schemaVersion' => Version::PRE_IDENTITY_SCHEMA_VERSION]))->toBeTrue()
            ->and(Report::auditReport()->accepts([...$current, 'schemaVersion' => Version::PRE_IDENTITY_SCHEMA_VERSION]))->toBeFalse();
    });
});

describe('measurementPayload (versioned reports)', function () {
    test('excludes run metadata from equality inputs on both versions', function () {
        $first = Report::auditReport()->parse([
            ...SampleReports::evidenceReport(),
            'run' => ['auditedAt' => '2026-09-16T10:00:00.000Z', 'durationMs' => 812.5],
        ]);
        $second = Report::auditReport()->parse([
            ...SampleReports::evidenceReport(),
            'run' => ['auditedAt' => '2026-09-17T22:41:03.000Z', 'durationMs' => 1203],
        ]);
        expect(Report::measurementPayload($first))->toBe(Report::measurementPayload($second))
            ->and(Json::encode(Report::measurementPayload($first)))->toBe(Json::encode(Report::measurementPayload($second)));
        // The evidence area is part of the deterministic payload.
        $payload = Report::measurementPayload($first);
        expect($payload['evidence']['analyses'])->toHaveCount(1)
            ->and($payload)->not->toHaveKey('run');
    });

    test('dumps empty option maps of the evidence area as JSON objects', function () {
        $report = Report::auditReport()->parse(SampleReports::evidenceReport());
        $json = Json::encode(Report::auditReport()->dump($report));
        expect($json)->toContain('"mode":"shared-parse","options":{}')
            ->and($json)->toContain('"parser":{"engine":"trellis.php-parser","version":"5.9.0"},"options":{}');
    });
});
