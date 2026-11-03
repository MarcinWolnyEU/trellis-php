<?php

declare(strict_types=1);

use Trellis\Contract\Evidence;
use Trellis\Tests\Contract\Fixtures\AnalysisResultFixtures as F;
use Trellis\Tests\Contract\Fixtures\ReportFixtures;

function evidenceMetric(string $id, int $value = 1): array
{
    return ['id' => $id, 'state' => 'complete', 'value' => $value, 'unit' => 'count'];
}

function evidenceIncompleteMetric(string $id): array
{
    return ['id' => $id, 'state' => 'incomplete', 'unit' => 'count', 'reason' => 'parse diagnostics'];
}

/** @param list<string> $metricIds */
function evidenceNativeEntry(array $metricIds, string $scoring = 'scored'): array
{
    return ReportFixtures::fixtureNativeAnalysis($metricIds, $scoring);
}

/** @param list<string> $metricIds */
function evidenceIncompleteNativeEntry(array $metricIds): array
{
    return [
        ...evidenceNativeEntry($metricIds),
        'state' => 'incomplete',
        'reason' => '1 selected file produced parse diagnostics',
        'observedCoverage' => F::partialCoverage(),
    ];
}

function evidenceExternalEntry(string $state): array
{
    $base = ['scoring' => 'advisory', 'metricIds' => [], 'provider' => F::externalProvider(), 'state' => $state];

    return match ($state) {
        'unrequested' => $base,
        'unavailable' => [...$base, 'reason' => 'pinned tool not installed'],
        'unsupported' => [...$base, 'reason' => 'capability deferred for this scope', 'location' => 'trellis.yaml'],
        'incomplete' => [
            ...$base,
            'analysis' => F::fullAnalysis(),
            'reason' => '2 of 3 selected files analyzed',
            'observedCoverage' => F::partialCoverage(),
        ],
        'complete' => [...$base, 'analysis' => F::fullAnalysis(), 'observedCoverage' => F::fullCoverage()],
    };
}

describe('reportAnalysis schema', function () {
    test('accepts a scored native analysis and an advisory external analysis', function () {
        expect(Evidence::reportAnalysis()->accepts(evidenceNativeEntry(['duplication.density.production'])))->toBeTrue()
            ->and(Evidence::reportAnalysis()->accepts(evidenceExternalEntry('complete')))->toBeTrue();
    });

    test('rejects unsorted or duplicate owned metric ids', function () {
        expect(Evidence::reportAnalysis()->accepts([...evidenceNativeEntry(['a.one', 'a.two']), 'metricIds' => ['a.two', 'a.one']]))->toBeFalse()
            ->and(Evidence::reportAnalysis()->accepts([...evidenceNativeEntry(['a.one']), 'metricIds' => ['a.one', 'a.one']]))->toBeFalse();
    });

    test('rejects a native entry owning no metric or carrying native measured output', function () {
        expect(Evidence::reportAnalysis()->accepts(evidenceNativeEntry([])))->toBeFalse()
            ->and(Evidence::reportAnalysis()->accepts([...evidenceNativeEntry(['a.one']), 'metrics' => [evidenceMetric('a.one')]]))->toBeFalse()
            ->and(Evidence::reportAnalysis()->accepts([
                ...evidenceNativeEntry(['a.one']),
                'findings' => [[
                    'kind' => 'complexity.hotspot',
                    'path' => 'src/A.php',
                    'range' => ['start' => ['line' => 1], 'end' => ['line' => 2]],
                    'summary' => 'CC 23',
                ]],
            ]))->toBeFalse();
    });

    test('rejects an external entry owning native metric ids', function () {
        expect(Evidence::reportAnalysis()->accepts([...evidenceExternalEntry('complete'), 'metricIds' => ['duplication.density.production']]))
            ->toBeFalse();
    });

    test('keeps the §16.2 state matrix: an incomplete entry needs its gap, an unrequested one no evidence', function () {
        expect(Evidence::reportAnalysis()->accepts([
            'scoring' => 'advisory',
            'metricIds' => [],
            'provider' => F::externalProvider(),
            'state' => 'incomplete',
            'analysis' => F::fullAnalysis(),
        ]))->toBeFalse()
            ->and(Evidence::reportAnalysis()->accepts(evidenceExternalEntry('unrequested')))->toBeTrue()
            ->and(Evidence::reportAnalysis()->accepts([...evidenceExternalEntry('unrequested'), 'analysis' => F::fullAnalysis()]))->toBeFalse();
    });

    test('runs both the analysis-result and the entry refinements (extend keeps checks)', function () {
        $result = Evidence::reportAnalysis()->safeParse([
            ...evidenceExternalEntry('unrequested'),
            'reason' => 'x',
            'metricIds' => ['native.metric'],
        ]);
        $messages = array_column($result->issues(), 'message');
        expect($messages)->toContain('an unrequested analysis carries no evidence: "reason" must be absent')
            ->and($messages)->toContain('external evidence is namespaced inside its entry and never owns native metric ids');
    });
});

describe('evidenceArea schema', function () {
    test('accepts unique provider-id-ordered analyses and rejects duplicates or disorder', function () {
        $ordered = [
            'completeness' => 'complete',
            'analyses' => [
                [...evidenceNativeEntry(['a.one']), 'provider' => [...F::nativeProvider(), 'id' => 'trellis.alpha']],
                [...evidenceNativeEntry(['b.one']), 'provider' => [...F::nativeProvider(), 'id' => 'trellis.beta']],
            ],
        ];
        expect(Evidence::evidenceArea()->accepts($ordered))->toBeTrue()
            ->and(Evidence::evidenceArea()->accepts([...$ordered, 'analyses' => [$ordered['analyses'][0], $ordered['analyses'][0]]]))->toBeFalse()
            ->and(Evidence::evidenceArea()->accepts([...$ordered, 'analyses' => array_reverse($ordered['analyses'])]))->toBeFalse();
    });
});

describe('rollUpEvidenceCompleteness', function () {
    test('stays complete over complete analyses and complete metrics', function () {
        expect(Evidence::rollUpEvidenceCompleteness(
            [evidenceNativeEntry(['a.one']), evidenceExternalEntry('complete')],
            [evidenceMetric('a.one')],
        ))->toBe('complete');
    });

    test('degrades on any analysis gap, never on unrequested', function () {
        $metrics = [evidenceMetric('a.one')];
        foreach (['incomplete', 'unavailable', 'unsupported'] as $state) {
            expect(Evidence::rollUpEvidenceCompleteness([evidenceNativeEntry(['a.one']), evidenceExternalEntry($state)], $metrics))
                ->toBe('incomplete');
        }
        expect(Evidence::rollUpEvidenceCompleteness([evidenceNativeEntry(['a.one']), evidenceExternalEntry('unrequested')], $metrics))
            ->toBe('complete');
    });

    test('degrades on an incomplete native metric', function () {
        expect(Evidence::rollUpEvidenceCompleteness([evidenceNativeEntry(['a.one'])], [evidenceIncompleteMetric('a.one')]))->toBe('incomplete');
        // Unsupported and not-applicable metrics are honest states, never gaps.
        $unsupported = ['id' => 'a.two', 'state' => 'unsupported', 'unit' => 'count'];
        expect(Evidence::rollUpEvidenceCompleteness([evidenceNativeEntry(['a.one', 'a.two'])], [evidenceMetric('a.one'), $unsupported]))
            ->toBe('complete');
    });
});

describe('rollUpScoreCompleteness', function () {
    test('computes score completeness only from the declared scored inputs', function () {
        $metrics = ['scored.one' => evidenceMetric('scored.one'), 'advisory.one' => evidenceMetric('advisory.one')];
        expect(Evidence::rollUpScoreCompleteness([evidenceNativeEntry(['scored.one']), evidenceExternalEntry('complete')], $metrics))
            ->toBe('complete');
    });

    test('an incomplete advisory analysis never flips a complete native score', function () {
        $metrics = ['scored.one' => evidenceMetric('scored.one')];
        foreach (['incomplete', 'unavailable', 'unsupported', 'unrequested'] as $state) {
            expect(Evidence::rollUpScoreCompleteness([evidenceNativeEntry(['scored.one']), evidenceExternalEntry($state)], $metrics))
                ->toBe('complete');
        }
    });

    test('a scored analysis gap or an incomplete scored-owned metric marks the score incomplete', function () {
        $metrics = ['scored.one' => evidenceMetric('scored.one')];
        expect(Evidence::rollUpScoreCompleteness([evidenceIncompleteNativeEntry(['scored.one'])], $metrics))->toBe('incomplete')
            ->and(Evidence::rollUpScoreCompleteness([evidenceNativeEntry(['scored.one'])], ['scored.one' => evidenceIncompleteMetric('scored.one')]))
            ->toBe('incomplete')
            // An incomplete metric owned by an advisory analysis never enters the score.
            ->and(Evidence::rollUpScoreCompleteness(
                [evidenceNativeEntry(['scored.one']), evidenceNativeEntry(['advisory.one'], 'advisory')],
                ['scored.one' => evidenceMetric('scored.one'), 'advisory.one' => evidenceIncompleteMetric('advisory.one')],
            ))->toBe('complete');
    });

    test('an absent scored metric reads as complete only because ownership is validated elsewhere', function () {
        expect(Evidence::rollUpScoreCompleteness([evidenceNativeEntry(['scored.one'])], []))->toBe('complete');
    });
});
