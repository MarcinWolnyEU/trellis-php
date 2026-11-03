<?php

declare(strict_types=1);

use Trellis\Contract\Report;
use Trellis\Support\Json;
use Trellis\Tests\Contract\Fixtures\Arr;
use Trellis\Tests\Contract\Fixtures\SampleReports;

describe('auditReport schema', function () {
    test('round-trips a full valid report', function () {
        $report = SampleReports::baseReport();
        expect(Report::auditReport()->parse($report))->toBe($report);
    });

    test('keeps source coverage distinct from analysis completeness', function () {
        $report = SampleReports::withIncompleteMetric(SampleReports::baseReport());
        $parsed = Report::auditReport()->parse([
            ...$report,
            'completeness' => 'incomplete',
            'score' => [...$report['score'], 'partial' => true],
        ]);
        // Test-source volume is coverage; an incomplete metric degrades completeness.
        expect($parsed['sourceCoverage']['test']['files'])->toBe(96)
            ->and($parsed['completeness'])->toBe('incomplete')
            ->and($parsed['score']['partial'])->toBeTrue();
    });

    test('rejects missing version data', function () {
        foreach (['schemaVersion', 'analyzerVersion', 'scoringVersion'] as $key) {
            expect(Report::auditReport()->accepts(Arr::omit(SampleReports::baseReport(), $key)))->toBeFalse();
        }
    });

    test('rejects an out-of-range index and a wrong direction literal', function () {
        $report = SampleReports::baseReport();
        expect(Report::auditReport()->accepts([...$report, 'score' => [...$report['score'], 'index' => 101]]))->toBeFalse()
            ->and(Report::auditReport()->accepts([...$report, 'score' => [...$report['score'], 'index' => -1]]))->toBeFalse()
            ->and(Report::auditReport()->accepts([...$report, 'score' => [...$report['score'], 'direction' => 'higher-is-better']]))->toBeFalse();
    });

    test('rejects a complete completeness claim over an incomplete metric', function () {
        $report = SampleReports::withIncompleteMetric(SampleReports::baseReport());
        $result = Report::auditReport()->safeParse([...$report, 'score' => [...$report['score'], 'partial' => true]]);
        expect($result->success)->toBeFalse()
            ->and(array_column($result->issues(), 'message'))
            ->toContain('completeness "complete" does not match the metric-state rollup "incomplete"');
    });

    test('rejects an incomplete completeness claim over only complete metrics', function () {
        $report = SampleReports::baseReport();
        expect(Report::auditReport()->accepts([
            ...$report,
            'completeness' => 'incomplete',
            'score' => [...$report['score'], 'partial' => true],
        ]))->toBeFalse();
    });

    test('rejects an unflagged headline when a metric is incomplete', function () {
        $report = SampleReports::withIncompleteMetric(SampleReports::baseReport());
        expect(Report::auditReport()->accepts([...$report, 'completeness' => 'incomplete']))->toBeFalse();
    });

    test('rejects a metrics key that disagrees with the metric id', function () {
        $report = SampleReports::baseReport();
        $result = Report::auditReport()->safeParse([...$report, 'metrics' => ['other.id' => $report['metrics']['duplication.density']]]);
        expect($result->success)->toBeFalse()
            ->and($result->issues()[0]['path'])->toBe(['metrics', 'other.id', 'id']);
    });

    test('rejects a contribution that references an unknown metric', function () {
        $report = SampleReports::baseReport();
        $score = [
            ...$report['score'],
            'contributions' => [['dimension' => 'duplication', 'points' => 12, 'metricIds' => ['duplication.missing']]],
        ];
        expect(Report::auditReport()->accepts([...$report, 'score' => $score]))->toBeFalse();
    });

    test('accepts run metadata but keeps it out of the measurement payload', function () {
        $parsed = Report::auditReport()->parse([
            ...SampleReports::baseReport(),
            'run' => ['auditedAt' => '2026-09-16T10:00:00.000Z', 'durationMs' => 812.5],
        ]);
        expect($parsed['run']['auditedAt'])->toBe('2026-09-16T10:00:00.000Z')
            ->and(Report::measurementPayload($parsed))->not->toHaveKey('run');
    });

    test('rejects malformed run timestamps', function () {
        expect(Report::auditReport()->accepts([...SampleReports::baseReport(), 'run' => ['auditedAt' => 'yesterday']]))->toBeFalse();
    });
});

describe('measurementPayload', function () {
    test('excludes timestamps and timings from equality inputs', function () {
        $first = Report::auditReport()->parse([
            ...SampleReports::baseReport(),
            'run' => ['auditedAt' => '2026-09-16T10:00:00.000Z', 'durationMs' => 812.5],
        ]);
        $second = Report::auditReport()->parse([
            ...SampleReports::baseReport(),
            'run' => ['auditedAt' => '2026-09-17T22:41:03.000Z', 'durationMs' => 1203],
        ]);
        expect(Report::measurementPayload($first))->toBe(Report::measurementPayload($second))
            ->and(Json::encode(Report::measurementPayload($first)))->toBe(Json::encode(Report::measurementPayload($second)));
    });

    test('equals the raw report when no run metadata is present', function () {
        $report = Report::auditReport()->parse(SampleReports::baseReport());
        expect(Report::measurementPayload($report))->toBe($report);
    });
});
