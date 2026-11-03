<?php

declare(strict_types=1);

/*
 * Port of src/report/clone-context.test.ts — the clone-group review context
 * derived from additive `facts.lineOverlap` (v1): absent, invalid and future
 * metadata stays unknown; guidance renders only for observed overlap.
 */

use Trellis\Report\CloneContext;

/** @return array<string, mixed> */
function reportCloneFinding(): array
{
    return [
        'kind' => 'duplication.clone-group',
        'path' => 'a.php',
        'range' => ['start' => ['line' => 1], 'end' => ['line' => 9]],
        'summary' => 'copies',
    ];
}

describe('cloneReviewContext', function () {
    test('keeps absent, invalid and future overlap metadata unknown', function () {
        $absent = [reportCloneFinding(), [...reportCloneFinding(), 'facts' => []]];
        foreach ($absent as $finding) {
            expect(CloneContext::cloneReviewContext($finding))->toContain('unknown');
        }
        foreach ([
            null,
            [],
            ['version' => 2, 'overlaps' => false],
            ['version' => 1, 'overlaps' => false, 'memberIndexes' => [0, 1], 'spans' => []],
        ] as $lineOverlap) {
            expect(CloneContext::cloneReviewContext([...reportCloneFinding(), 'facts' => ['lineOverlap' => $lineOverlap]]))
                ->toContain('unknown');
        }
        expect(CloneContext::cloneReviewContext([...reportCloneFinding(), 'kind' => 'import-cycle']))->toBe('');
    });

    test('renders guidance only for observed overlap', function () {
        expect(CloneContext::cloneReviewContext([
            ...reportCloneFinding(),
            'facts' => ['lineOverlap' => ['version' => 1, 'overlaps' => false, 'memberIndexes' => [], 'spans' => []]],
        ]))->toBe('');
        $context = CloneContext::cloneReviewContext([
            ...reportCloneFinding(),
            'facts' => [
                'lineOverlap' => [
                    'version' => 1,
                    'overlaps' => true,
                    'memberIndexes' => [0, 1],
                    'spans' => [['path' => 'a.php', 'startLine' => 3, 'endLine' => 5]],
                ],
            ],
        ]);
        expect($context)->toContain('review the repeated structure')
            ->and($context)->toContain('does not prove token overlap');
    });

    test('renders the unknown note with its exact wording', function () {
        expect(CloneContext::cloneReviewContext(reportCloneFinding()))
            ->toBe(' · line overlap: unknown (metadata unavailable)');
    });
});
