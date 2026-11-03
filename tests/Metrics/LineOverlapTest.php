<?php

declare(strict_types=1);

use Trellis\Contract\LineOverlap as LineOverlapSchema;
use Trellis\Metrics\LineOverlap;

/** One CloneMember for `$path` lines `$start`–`$end`. */
function dupOverlapMember(string $path, int $start, int $end): array
{
    return [
        'path' => $path,
        'range' => ['start' => ['line' => $start], 'end' => ['line' => $end]],
        'tokenCount' => 100,
        'lineCount' => $end - $start + 1,
    ];
}

describe('cloneLineOverlap', function () {
    test('distinguishes disjoint members and different files from inclusive boundary overlap', function () {
        $disjoint = [dupOverlapMember('a.php', 1, 3), dupOverlapMember('a.php', 4, 6), dupOverlapMember('b.php', 1, 6)];
        expect(LineOverlap::cloneLineOverlap($disjoint))->toBe([
            'version' => 1,
            'overlaps' => false,
            'memberIndexes' => [],
            'spans' => [],
        ]);
        expect(LineOverlap::cloneLineOverlap([dupOverlapMember('a.php', 1, 3), dupOverlapMember('a.php', 3, 6)]))->toBe([
            'version' => 1,
            'overlaps' => true,
            'memberIndexes' => [0, 1],
            'spans' => [['path' => 'a.php', 'startLine' => 3, 'endLine' => 3]],
        ]);
    });

    test('unions multiply covered spans and retains all affected member indexes', function () {
        $members = [
            dupOverlapMember('b.php', 1, 4),
            dupOverlapMember('a.php', 8, 15),
            dupOverlapMember('a.php', 1, 10),
            dupOverlapMember('a.php', 3, 4),
            dupOverlapMember('a.php', 9, 12),
            dupOverlapMember('b.php', 4, 7),
            dupOverlapMember('a.php', 20, 23),
        ];
        $evidence = LineOverlap::cloneLineOverlap($members);
        expect(LineOverlapSchema::lineOverlap()->parse($evidence))->toBe([
            'version' => 1,
            'overlaps' => true,
            'memberIndexes' => [0, 1, 2, 3, 4, 5],
            'spans' => [
                ['path' => 'a.php', 'startLine' => 3, 'endLine' => 4],
                ['path' => 'a.php', 'startLine' => 8, 'endLine' => 12],
                ['path' => 'b.php', 'startLine' => 4, 'endLine' => 4],
            ],
        ]);
        expect(LineOverlap::cloneLineOverlap(array_reverse($members))['spans'])->toBe($evidence['spans']);
    });

    test('keeps dense multi-member evidence linear in output size', function () {
        $members = [];
        for ($i = 0; $i < 10000; $i++) {
            $members[] = dupOverlapMember('a.php', $i + 1, $i + 20000);
        }
        $evidence = LineOverlap::cloneLineOverlap($members);
        expect($evidence['memberIndexes'])->toHaveCount(10000)
            ->and($evidence['spans'])->toBe([['path' => 'a.php', 'startLine' => 2, 'endLine' => 29998]]);
    });

    test('keeps numeric-looking paths as strings', function () {
        $evidence = LineOverlap::cloneLineOverlap([dupOverlapMember('1', 1, 5), dupOverlapMember('1', 4, 8)]);
        expect($evidence['spans'])->toBe([['path' => '1', 'startLine' => 4, 'endLine' => 5]]);
    });
});
