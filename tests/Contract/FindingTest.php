<?php

declare(strict_types=1);

use Trellis\Contract\Finding;
use Trellis\Tests\Contract\Fixtures\Arr;

/** The SPEC §6.2 example: a located complexity hotspot. */
function hotspotFinding(): array
{
    return [
        'kind' => 'complexity.hotspot',
        'path' => 'src/Audit/Audit.php',
        'range' => ['start' => ['line' => 41], 'end' => ['line' => 128]],
        'summary' => 'CC 23, mass 214',
        'facts' => ['cc' => 23, 'mass' => 214],
    ];
}

describe('finding schema', function () {
    test('round-trips the SPEC §6.2 example', function () {
        expect(Finding::finding()->parse(hotspotFinding()))->toBe(hotspotFinding());
    });

    test('rejects absolute, traversal, and backslash paths', function () {
        foreach (['/abs/Build.php', '../Build.php', 'src\\Build.php'] as $path) {
            expect(Finding::finding()->accepts([...hotspotFinding(), 'path' => $path]))->toBeFalse();
        }
    });

    test('rejects malformed kinds, empty summaries, and unknown keys', function () {
        expect(Finding::finding()->accepts([...hotspotFinding(), 'kind' => 'Complexity Hotspot']))->toBeFalse()
            ->and(Finding::finding()->accepts([...hotspotFinding(), 'summary' => '']))->toBeFalse()
            ->and(Finding::finding()->accepts([...hotspotFinding(), 'extra' => true]))->toBeFalse();
    });

    test('requires a range', function () {
        expect(Finding::finding()->accepts(Arr::omit(hotspotFinding(), 'range')))->toBeFalse();
    });
});

describe('range schema', function () {
    test('accepts multi-line and same-line ranges with columns', function () {
        expect(Finding::range()->accepts(['start' => ['line' => 1, 'column' => 3], 'end' => ['line' => 2, 'column' => 1]]))->toBeTrue()
            ->and(Finding::range()->accepts(['start' => ['line' => 5, 'column' => 2], 'end' => ['line' => 5, 'column' => 9]]))->toBeTrue();
    });

    test('rejects an end that precedes the start', function () {
        $result = Finding::range()->safeParse(['start' => ['line' => 128], 'end' => ['line' => 41]]);
        expect($result->success)->toBeFalse()
            ->and($result->issues()[0]['path'])->toBe(['end'])
            ->and(Finding::range()->accepts(['start' => ['line' => 5, 'column' => 9], 'end' => ['line' => 5, 'column' => 2]]))->toBeFalse();
    });

    test('rejects zero and negative positions', function () {
        expect(Finding::range()->accepts(['start' => ['line' => 0], 'end' => ['line' => 1]]))->toBeFalse()
            ->and(Finding::range()->accepts(['start' => ['line' => 1, 'column' => 0], 'end' => ['line' => 1]]))->toBeFalse();
    });
});
