<?php

declare(strict_types=1);

/*
 * Evidence vs score completeness on the versioned report (SPEC §16.2): an
 * incomplete advisory analysis degrades the overall evidence without flipping
 * a complete native score, a scored prerequisite's failure still marks the
 * score partial, unrequested and empty-successful analyses stay
 * distinguishable, and metric ownership, score contributors and the evidence
 * status are cross-validated.
 */

use Trellis\Contract\Report;
use Trellis\Tests\Contract\Fixtures\ReportFixtures;
use Trellis\Tests\Contract\Fixtures\SampleReports as R;

describe('auditReport completeness split (§16.2)', function () {
    test('accepts an incomplete advisory analysis: evidence incomplete, native score complete', function () {
        $parsed = Report::auditReport()->parse([
            ...R::evidenceReport(),
            'evidence' => [
                'completeness' => 'incomplete',
                'analyses' => [R::advisoryExternal('incomplete'), R::scoredNative(['duplication.density'])],
            ],
        ]);
        expect($parsed['evidence']['completeness'])->toBe('incomplete')
            ->and($parsed['score']['partial'])->toBeFalse()
            ->and($parsed['completeness'])->toBe('complete');
    });

    test('rejects flipping a complete native score partial over an advisory analysis', function () {
        expect(Report::auditReport()->accepts([
            ...R::evidenceReport(),
            'evidence' => [
                'completeness' => 'incomplete',
                'analyses' => [R::advisoryExternal('incomplete'), R::scoredNative(['duplication.density'])],
            ],
            'score' => [...R::evidenceReport()['score'], 'partial' => true],
        ]))->toBeFalse();
    });

    test("keeps a scored prerequisite failure marking the score partial", function () {
        $report = [
            ...R::evidenceReport(),
            'evidence' => ['completeness' => 'incomplete', 'analyses' => [R::incompleteScoredNative(['duplication.density'])]],
            'score' => [...R::evidenceReport()['score'], 'partial' => true],
        ];
        expect(Report::auditReport()->accepts($report))->toBeTrue()
            // The same scored failure without the partial headline is dishonest.
            ->and(Report::auditReport()->accepts([...$report, 'score' => [...$report['score'], 'partial' => false]]))->toBeFalse();
    });

    test('keeps an incomplete scored-owned metric flagging the headline partial', function () {
        $report = [
            ...R::evidenceReport(),
            'completeness' => 'incomplete',
            'evidence' => [
                'completeness' => 'incomplete',
                'analyses' => [R::scoredNative(['duplication.density', 'duplication.groups.production'])],
            ],
            'metrics' => [
                ...R::evidenceReport()['metrics'],
                'duplication.groups.production' => [
                    'id' => 'duplication.groups.production',
                    'state' => 'incomplete',
                    'unit' => 'count',
                    'reason' => 'budget exhausted before pairing completed',
                ],
            ],
            'score' => [...R::evidenceReport()['score'], 'partial' => true],
        ];
        expect(Report::auditReport()->accepts($report))->toBeTrue()
            ->and(Report::auditReport()->accepts([...$report, 'score' => [...$report['score'], 'partial' => false]]))->toBeFalse();
    });

    test('keeps unrequested providers and empty successful measurements distinguishable', function () {
        $unrequested = [
            ...R::evidenceReport(),
            'evidence' => [
                'completeness' => 'complete',
                'analyses' => [R::advisoryExternal('unrequested'), R::scoredNative(['duplication.density'])],
            ],
        ];
        $parsedUnrequested = Report::auditReport()->parse($unrequested);
        expect($parsedUnrequested['evidence']['completeness'])->toBe('complete')
            ->and(array_column($parsedUnrequested['evidence']['analyses'], 'state'))->toBe(['unrequested', 'complete']);
        // An honest empty measurement (complete over exactly zero selected
        // files) is a different, equally visible state.
        $emptySelection = [
            ...R::advisoryExternal('complete'),
            'analysis' => [
                'selection' => ['sourceSets' => ['production'], 'files' => []],
                'parser' => ['engine' => 'jscpd.tokenizer', 'version' => '5.2.1'],
                'options' => [],
            ],
            'observedCoverage' => [
                'analyzedFiles' => [],
                'bySourceSet' => ['production' => 0],
                'diagnostics' => [],
                'unsupported' => [],
            ],
        ];
        $parsedEmpty = Report::auditReport()->parse([
            ...$unrequested,
            'evidence' => ['completeness' => 'complete', 'analyses' => [$emptySelection, R::scoredNative(['duplication.density'])]],
        ]);
        $empty = $parsedEmpty['evidence']['analyses'][0];
        expect($empty['state'])->toBe('complete')
            ->and($empty['observedCoverage']['analyzedFiles'])->toBe([])
            ->and($empty['observedCoverage']['diagnostics'])->toBe([])
            ->and(array_column($parsedEmpty['evidence']['analyses'], 'state'))->toBe(['complete', 'complete']);
    });

    test('validates metric ownership across entries, map and contributors', function () {
        $base = R::evidenceReport();
        // A report metric no analysis owns.
        $orphan = Report::auditReport()->safeParse([
            ...$base,
            'metrics' => [
                ...$base['metrics'],
                'complexity.functions.production' => [
                    'id' => 'complexity.functions.production',
                    'state' => 'complete',
                    'value' => 3,
                    'unit' => 'count',
                ],
            ],
        ]);
        expect($orphan->success)->toBeFalse()
            ->and($orphan->issues()[0]['message'])->toBe('metric "complexity.functions.production" has no owning analysis');
        // An owned metric absent from the map.
        expect(Report::auditReport()->accepts([
            ...$base,
            'evidence' => [
                'completeness' => 'complete',
                'analyses' => [R::scoredNative(['duplication.density', 'duplication.groups.production'])],
            ],
        ]))->toBeFalse();
        // One metric owned by two analyses.
        $other = R::scoredNative(['duplication.density']);
        $other['provider'] = [...ReportFixtures::fixtureNativeProvider(), 'id' => 'trellis.other'];
        expect(Report::auditReport()->accepts([
            ...$base,
            'evidence' => ['completeness' => 'complete', 'analyses' => [R::scoredNative(['duplication.density']), $other]],
        ]))->toBeFalse();
        // A contribution tracing to advisory evidence: advisory evidence never
        // enters the score.
        $advisoryOwned = [
            ...$base,
            'evidence' => [
                'completeness' => 'complete',
                'analyses' => [
                    [
                        ...R::advisoryExternal('complete'),
                        'metrics' => [['id' => 'provider.jscpd.pairs', 'state' => 'complete', 'value' => 1, 'unit' => 'count']],
                    ],
                    R::scoredNative(['duplication.density']),
                ],
            ],
            'score' => [
                ...$base['score'],
                'contributions' => [
                    ...$base['score']['contributions'],
                    ['dimension' => 'provider-duplication', 'points' => 0, 'metricIds' => ['provider.jscpd.pairs']],
                ],
            ],
        ];
        expect(Report::auditReport()->accepts($advisoryOwned))->toBeFalse()
            // The same advisory evidence carried in-entry and unscored is fine.
            ->and(Report::auditReport()->accepts([...$base, 'evidence' => $advisoryOwned['evidence']]))->toBeTrue();
    });

    test('rejects an evidence-completeness claim that disagrees with the analyses', function () {
        expect(Report::auditReport()->accepts([
            ...R::evidenceReport(),
            'evidence' => [
                'completeness' => 'complete',
                'analyses' => [R::advisoryExternal('unavailable'), R::scoredNative(['duplication.density'])],
            ],
        ]))->toBeFalse();
    });
});
