<?php

declare(strict_types=1);

use Trellis\Contract\CloneEvidence;

function cloneLocationAt(string $path, int $startLine, int $endLine): array
{
    return ['path' => $path, 'range' => ['start' => ['line' => $startLine], 'end' => ['line' => $endLine]]];
}

function clonePairFixture(): array
{
    return [
        'kind' => 'pair',
        'matchMode' => 'normalized',
        'members' => [cloneLocationAt('src/A.php', 3, 17), cloneLocationAt('src/B.php', 5, 19)],
    ];
}

function cloneGroupFixture(): array
{
    return [
        'kind' => 'group',
        'matchMode' => 'exact',
        'members' => [cloneLocationAt('src/A.php', 3, 17), cloneLocationAt('src/B.php', 5, 19), cloneLocationAt('src/C.php', 1, 15)],
    ];
}

describe('cloneEvidence schema', function () {
    test('round-trips a pair and a group as distinct evidence kinds', function () {
        expect(CloneEvidence::cloneEvidence()->parse(clonePairFixture()))->toBe(clonePairFixture())
            ->and(CloneEvidence::cloneEvidence()->parse(cloneGroupFixture()))->toBe(cloneGroupFixture())
            ->and(CloneEvidence::CLONE_MATCH_MODES)->toBe(['exact', 'normalized', 'near']);
    });

    test('rejects a pair with identical members', function () {
        expect(CloneEvidence::cloneEvidence()->accepts([
            ...clonePairFixture(),
            'members' => [cloneLocationAt('src/A.php', 3, 17), cloneLocationAt('src/A.php', 3, 17)],
        ]))->toBeFalse();
    });

    test('rejects a pair out of deterministic location order', function () {
        expect(CloneEvidence::cloneEvidence()->accepts([
            ...clonePairFixture(),
            'members' => [cloneLocationAt('src/B.php', 5, 19), cloneLocationAt('src/A.php', 3, 17)],
        ]))->toBeFalse();
    });

    test('rejects a pair member with an invalid range', function () {
        expect(CloneEvidence::cloneEvidence()->accepts([
            ...clonePairFixture(),
            'members' => [
                ['path' => 'src/A.php', 'range' => ['start' => ['line' => 17], 'end' => ['line' => 3]]],
                cloneLocationAt('src/B.php', 5, 19),
            ],
        ]))->toBeFalse();
    });

    test('rejects a pair with more or fewer than two members', function () {
        expect(CloneEvidence::cloneEvidence()->accepts([...clonePairFixture(), 'members' => [cloneLocationAt('src/A.php', 3, 17)]]))
            ->toBeFalse()
            ->and(CloneEvidence::cloneEvidence()->accepts([...clonePairFixture(), 'members' => cloneGroupFixture()['members']]))
            ->toBeFalse();
    });

    test('rejects a group with a near match mode (nontransitive similarity)', function () {
        expect(CloneEvidence::groupMatchMode()->accepts('near'))->toBeFalse()
            ->and(CloneEvidence::groupMatchMode()->options())->toBe(['exact', 'normalized'])
            ->and(CloneEvidence::cloneEvidence()->accepts([...cloneGroupFixture(), 'matchMode' => 'near']))->toBeFalse();
    });

    test('rejects a group with fewer than two members', function () {
        expect(CloneEvidence::cloneEvidence()->accepts([...cloneGroupFixture(), 'members' => [cloneGroupFixture()['members'][0]]]))
            ->toBeFalse();
    });

    test('rejects a group with duplicate or unsorted members', function () {
        $unsorted = CloneEvidence::cloneEvidence()->safeParse([
            ...cloneGroupFixture(),
            'members' => [cloneLocationAt('src/C.php', 1, 15), cloneLocationAt('src/A.php', 3, 17), cloneLocationAt('src/B.php', 5, 19)],
        ]);
        expect($unsorted->success)->toBeFalse()
            ->and($unsorted->issues()[0]['path'])->toBe(['members', 1])
            ->and(CloneEvidence::cloneEvidence()->accepts([
                ...cloneGroupFixture(),
                'members' => [cloneLocationAt('src/A.php', 3, 17), cloneLocationAt('src/A.php', 3, 17), cloneLocationAt('src/B.php', 5, 19)],
            ]))->toBeFalse();
    });

    test('rejects an unknown evidence kind', function () {
        $result = CloneEvidence::cloneEvidence()->safeParse([...clonePairFixture(), 'kind' => 'cluster']);
        expect($result->success)->toBeFalse()
            ->and($result->issues()[0]['path'])->toBe(['kind'])
            ->and($result->issues()[0]['message'])->toBe("Invalid discriminator value. Expected 'pair' | 'group'");
    });
});

describe('compareCloneLocations', function () {
    test('orders by path, then start line, then start column, then end line', function () {
        expect(CloneEvidence::compareCloneLocations(cloneLocationAt('src/A.php', 3, 9), cloneLocationAt('src/B.php', 1, 2)))->toBeLessThan(0)
            ->and(CloneEvidence::compareCloneLocations(cloneLocationAt('src/A.php', 3, 9), cloneLocationAt('src/A.php', 4, 9)))->toBeLessThan(0)
            ->and(CloneEvidence::compareCloneLocations(
                ['path' => 'src/A.php', 'range' => ['start' => ['line' => 3, 'column' => 2], 'end' => ['line' => 9]]],
                ['path' => 'src/A.php', 'range' => ['start' => ['line' => 3, 'column' => 5], 'end' => ['line' => 9]]],
            ))->toBeLessThan(0)
            ->and(CloneEvidence::compareCloneLocations(
                ['path' => 'src/A.php', 'range' => ['start' => ['line' => 3, 'column' => 5], 'end' => ['line' => 8]]],
                ['path' => 'src/A.php', 'range' => ['start' => ['line' => 3, 'column' => 5], 'end' => ['line' => 9]]],
            ))->toBeLessThan(0)
            ->and(CloneEvidence::compareCloneLocations(cloneLocationAt('src/A.php', 3, 9), cloneLocationAt('src/A.php', 3, 9)))->toBe(0)
            ->and(CloneEvidence::compareCloneLocations(cloneLocationAt('src/B.php', 1, 2), cloneLocationAt('src/A.php', 3, 9)))->toBeGreaterThan(0);
    });
});
