<?php

declare(strict_types=1);

/*
 * Analysis-result contract tests — the state matrix and provenance rules
 * (SPEC §16.2): contradictory statuses, missing provenance on measured
 * output, namespaced identities, and the empty-successful-output guard.
 */

use Trellis\Contract\Analysis;
use Trellis\Contract\AnalysisResult;
use Trellis\Contract\Finding;
use Trellis\Contract\Metric;
use Trellis\Contract\Provider;
use Trellis\Tests\Contract\Fixtures\AnalysisResultFixtures as F;

function incompleteResultBase(): array
{
    return ['provider' => F::externalProvider(), 'state' => 'incomplete'];
}

function completeResultBase(): array
{
    return ['provider' => F::externalProvider(), 'state' => 'complete'];
}

describe('analysisResult state matrix', function () {
    test('rejects an unrequested analysis carrying any evidence', function () {
        foreach ([
            ['analysis' => F::fullAnalysis()],
            ['reason' => 'not enabled'],
            ['location' => 'src/A.php'],
            ['observedCoverage' => F::fullCoverage()],
            ['execution' => ['durationMs' => 1]],
            ['metrics' => [F::externalMetric()]],
            ['findings' => [F::externalFinding()]],
            ['cloneEvidence' => [F::externalPair()]],
        ] as $extra) {
            $result = AnalysisResult::analysisResult()->safeParse([
                'provider' => F::externalProvider(),
                'state' => 'unrequested',
                ...$extra,
            ]);
            expect($result->success)->toBeFalse();
        }
    });

    test('names the offending field of an unrequested analysis', function () {
        $result = AnalysisResult::analysisResult()->safeParse([
            'provider' => F::externalProvider(),
            'state' => 'unrequested',
            'reason' => 'not enabled',
        ]);
        expect($result->issues())->toBe([[
            'path' => ['reason'],
            'message' => 'an unrequested analysis carries no evidence: "reason" must be absent',
            'code' => 'custom',
        ]]);
    });

    test('rejects unavailable or unsupported analyses without a reason or with fabricated evidence', function () {
        foreach (['unavailable', 'unsupported'] as $state) {
            $base = ['provider' => F::externalProvider(), 'state' => $state];
            expect(AnalysisResult::analysisResult()->accepts($base))->toBeFalse()
                ->and(AnalysisResult::analysisResult()->accepts([...$base, 'observedCoverage' => F::fullCoverage()]))->toBeFalse()
                ->and(AnalysisResult::analysisResult()->accepts([...$base, 'reason' => 'missing', 'metrics' => [F::externalMetric()]]))->toBeFalse()
                ->and(AnalysisResult::analysisResult()->accepts([...$base, 'reason' => 'missing', 'cloneEvidence' => [F::externalPair()]]))->toBeFalse();
        }
    });

    test('rejects an incomplete analysis missing its identity, coverage, or reason', function () {
        expect(AnalysisResult::analysisResult()->accepts([...incompleteResultBase(), 'observedCoverage' => F::partialCoverage(), 'reason' => 'partial']))->toBeFalse()
            ->and(AnalysisResult::analysisResult()->accepts([...incompleteResultBase(), 'analysis' => F::fullAnalysis(), 'reason' => 'partial']))->toBeFalse()
            ->and(AnalysisResult::analysisResult()->accepts([...incompleteResultBase(), 'analysis' => F::fullAnalysis(), 'observedCoverage' => F::partialCoverage()]))->toBeFalse();
    });

    test('rejects an incomplete analysis whose coverage shows no gap', function () {
        expect(AnalysisResult::analysisResult()->accepts([
            ...incompleteResultBase(),
            'analysis' => F::fullAnalysis(),
            'observedCoverage' => F::fullCoverage(),
            'reason' => 'claims a gap but shows none',
        ]))->toBeFalse();
    });

    test('rejects coverage that exceeds the selection', function () {
        $beyondSelection = Analysis::observedCoverage()->parse([
            'analyzedFiles' => ['src/A.php', 'src/C.php'],
            'diagnostics' => [],
            'unsupported' => [],
        ]);
        $result = AnalysisResult::analysisResult()->safeParse([
            ...incompleteResultBase(),
            'analysis' => F::fullAnalysis(),
            'observedCoverage' => $beyondSelection,
            'reason' => 'analyzed beyond the intended scope',
        ]);
        expect($result->success)->toBeFalse()
            ->and($result->issues()[0]['path'])->toBe(['observedCoverage', 'analyzedFiles', 1]);
    });

    test('rejects a complete analysis without coverage, with a reason, or with a location', function () {
        expect(AnalysisResult::analysisResult()->accepts([...completeResultBase(), 'analysis' => F::fullAnalysis()]))->toBeFalse()
            ->and(AnalysisResult::analysisResult()->accepts([
                ...completeResultBase(), 'analysis' => F::fullAnalysis(), 'observedCoverage' => F::fullCoverage(), 'reason' => 'done?',
            ]))->toBeFalse()
            ->and(AnalysisResult::analysisResult()->accepts([
                ...completeResultBase(), 'analysis' => F::fullAnalysis(), 'observedCoverage' => F::fullCoverage(), 'location' => 'src/A.php',
            ]))->toBeFalse();
    });

    test('rejects a complete analysis with diagnostics or unsupported context', function () {
        $withDiagnostics = Analysis::observedCoverage()->parse([...F::fullCoverage(), 'diagnostics' => [['message' => 'parse error']]]);
        $withUnsupported = Analysis::observedCoverage()->parse([
            ...F::fullCoverage(),
            'unsupported' => [['path' => 'src/A.php', 'reason' => 'outside the parser set']],
        ]);
        foreach ([$withDiagnostics, $withUnsupported] as $observedCoverage) {
            expect(AnalysisResult::analysisResult()->accepts([
                ...completeResultBase(),
                'analysis' => F::fullAnalysis(),
                'observedCoverage' => $observedCoverage,
            ]))->toBeFalse();
        }
    });

    test("rejects empty successful output claiming complete coverage (the spike's empty graph)", function () {
        expect(AnalysisResult::analysisResult()->accepts([
            ...completeResultBase(),
            'analysis' => F::fullAnalysis(),
            'observedCoverage' => F::emptyCoverage(),
            'execution' => ['exitCode' => 0, 'durationMs' => 26],
        ]))->toBeFalse()
            ->and(AnalysisResult::analysisResult()->accepts([
                ...incompleteResultBase(),
                'analysis' => F::fullAnalysis(),
                'observedCoverage' => F::emptyCoverage(),
                'reason' => 'the process exited 0 with an empty graph',
                'execution' => ['exitCode' => 0, 'durationMs' => 26],
            ]))->toBeTrue();
    });

    test('rejects partial output claiming complete coverage', function () {
        expect(AnalysisResult::analysisResult()->accepts([
            ...completeResultBase(),
            'analysis' => F::fullAnalysis(),
            'observedCoverage' => F::partialCoverage(),
        ]))->toBeFalse();
    });
});

describe('analysisResult provenance and namespacing', function () {
    test('rejects measured output without the analysis identity that produced it', function () {
        expect(AnalysisResult::analysisResult()->accepts([
            ...completeResultBase(),
            'observedCoverage' => F::fullCoverage(),
            'metrics' => [F::externalMetric()],
        ]))->toBeFalse();
    });

    test('rejects external metrics and findings outside the provider namespace', function () {
        $unnamespacedMetric = Metric::metricValue()->parse(['id' => 'duplication.pairs', 'state' => 'complete', 'value' => 1, 'unit' => 'count']);
        $foreignMetric = Metric::metricValue()->parse([
            'id' => Provider::namespacedEvidenceId('deptrac', 'pairs'),
            'state' => 'complete',
            'value' => 1,
            'unit' => 'count',
        ]);
        $unnamespacedFinding = Finding::finding()->parse([
            'kind' => 'clone-pair',
            'path' => 'src/A.php',
            'range' => ['start' => ['line' => 3], 'end' => ['line' => 17]],
            'summary' => 'renamed copy',
        ]);
        foreach ([[$unnamespacedMetric], [$foreignMetric]] as $metrics) {
            $result = AnalysisResult::analysisResult()->safeParse([
                ...completeResultBase(),
                'analysis' => F::fullAnalysis(),
                'observedCoverage' => F::fullCoverage(),
                'metrics' => $metrics,
            ]);
            expect($result->success)->toBeFalse()
                ->and($result->issues()[0]['path'])->toBe(['metrics', 0, 'id']);
        }
        expect(AnalysisResult::analysisResult()->accepts([
            ...completeResultBase(),
            'analysis' => F::fullAnalysis(),
            'observedCoverage' => F::fullCoverage(),
            'findings' => [$unnamespacedFinding],
        ]))->toBeFalse();
    });

    test('rejects native identities using the reserved provider namespace', function () {
        $reservedMetric = Metric::metricValue()->parse([
            'id' => Provider::namespacedEvidenceId('jscpd', 'pairs'),
            'state' => 'complete',
            'value' => 1,
            'unit' => 'count',
        ]);
        $reservedFinding = Finding::finding()->parse([
            'kind' => Provider::namespacedEvidenceId('jscpd', 'clone-pair'),
            'path' => 'src/A.php',
            'range' => ['start' => ['line' => 3], 'end' => ['line' => 17]],
            'summary' => 'native analyzer carrying external evidence',
        ]);
        foreach ([['metrics' => [$reservedMetric]], ['findings' => [$reservedFinding]]] as $evidence) {
            expect(AnalysisResult::analysisResult()->accepts([
                'provider' => F::nativeProvider(),
                'state' => 'complete',
                'analysis' => F::fullAnalysis(),
                'observedCoverage' => F::fullCoverage(),
                ...$evidence,
            ]))->toBeFalse();
        }
    });
});
