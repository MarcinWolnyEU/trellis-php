<?php

declare(strict_types=1);

use Trellis\Metrics\Duplication;
use Trellis\Metrics\DuplicationLimitError;
use Trellis\Metrics\TokenStream;
use Trellis\Tests\Metrics\Support\DuplicationFixtures as Fixtures;
use Trellis\Tests\Metrics\Support\DuplicationOracle;
use Trellis\Tests\Metrics\Support\DuplicationParity;
use Trellis\Tests\Metrics\Support\LegacyDuplication;

/**
 * The bounded pipeline must equal the exhaustive oracle on raw content and
 * finalized payloads, and the complete legacy engine on the entire finalized
 * result including ids.
 *
 * @param list<TokenStream> $streams
 * @return array{groups: list<array<string, mixed>>, raw: list<array<string, mixed>>}
 */
function dupExtractParity(array $streams): array
{
    $actual = DuplicationParity::candidate($streams);
    $expected = DuplicationOracle::referenceDetection($streams);
    expect(DuplicationParity::canonical($actual['raw']))->toBe(DuplicationParity::canonical($expected['raw']));
    $legacy = LegacyDuplication::detectClones($streams);
    expect($legacy['exhaustion'])->toBeNull();
    expect(DuplicationParity::payloads($actual['groups']))->toBe(DuplicationParity::payloads($expected['groups']));
    expect($actual['groups'])->toBe($legacy['groups']);

    return $actual;
}

/** @return list<int> */
function dupRange(int $length, int $offset = 0): array
{
    return $length === 0 ? [] : range($offset, $offset + $length - 1);
}

describe('extractCloneGroups', function () {
    test('preserves threshold, empty, boundary and same-file periodic semantics', function () {
        foreach ([0, 1, 99, 100, 101] as $length) {
            $kinds = dupRange($length);
            dupExtractParity([
                Fixtures::syntheticStream('a', $kinds),
                Fixtures::syntheticStream('b', $kinds),
                Fixtures::syntheticStream('empty', []),
            ]);
        }
        foreach ([1, 3, 11] as $period) {
            dupExtractParity([Fixtures::syntheticStream('a', array_map(fn($i) => $i % $period, dupRange(211)), 15)]);
        }
        dupExtractParity([]);
        $run = dupRange(100);
        dupExtractParity([Fixtures::syntheticStream('a', $run, 2), Fixtures::syntheticStream('b', $run, 3)]);
        dupExtractParity([
            Fixtures::syntheticStream('a', array_slice($run, 0, 50)),
            Fixtures::syntheticStream('b', array_slice($run, 50)),
            Fixtures::syntheticStream('c', $run),
        ]);
    });

    test('excludes occurrences that have no partner differing on both sides', function () {
        $run = dupRange(100, 10);
        // The (1,3) occurrence has neither a left-and-right divergent partner;
        // (1,2) and (4,3) do. A mere left-diversity test would incorrectly retain it.
        $streams = [];
        foreach ([[1, ...$run, 2], [1, ...$run, 3], [4, ...$run, 3]] as $i => $kinds) {
            $streams[] = Fixtures::syntheticStream("{$i}", $kinds, 8);
        }
        $result = dupExtractParity($streams);
        $central = null;
        foreach ($result['raw'] as $group) {
            if (count($group['tokens']) === 100) {
                $central = $group;
            }
        }
        expect(array_column($central['members'], 'path'))->toBe(['0', '2']);
    });

    test('separates divergent maximal branches and preserves input-order independence', function () {
        $first = dupRange(100, 1);
        $second = array_map(fn($kind) => $kind + 110, $first);
        $streams = [
            Fixtures::syntheticStream('a', [...$first, ...$second], 8),
            Fixtures::syntheticStream('b', [...$first, 250], 4),
            Fixtures::syntheticStream('c', [251, ...$second], 4),
        ];
        expect(dupExtractParity($streams)['groups'])->toBe(dupExtractParity(array_reverse($streams))['groups']);
    });

    test('matches exact, renamed, edited and nested real-source clones', function () {
        $original = Fixtures::repeatedSource('alpha');
        $rename = preg_replace('/\$x\b/', '$value', str_replace('alpha', 'beta', $original));
        foreach ([
            $original,
            $rename,
            str_replace('return 13;', 'print($value); return 13;', $rename),
        ] as $text) {
            dupExtractParity([
                Duplication::collectTokenStream(Fixtures::sourceFile('a', $original)),
                Duplication::collectTokenStream(Fixtures::sourceFile('b', $text)),
            ]);
        }
        foreach ([2, 10] as $copies) {
            dupExtractParity(Fixtures::repeatedStreams($copies));
        }
    });

    test('completes forty copies as one maximal group with every exact member', function () {
        $result = DuplicationParity::candidate(Fixtures::repeatedStreams(40));
        expect($result['groups'])->toHaveCount(1)
            ->and($result['groups'][0]['tokenCount'])->toBe(229)
            ->and($result['groups'][0]['members'])->toHaveCount(40)
            ->and(array_sum(array_column($result['groups'][0]['members'], 'lineCount')))->toBe(1080)
            ->and($result['work']->total)->toBeLessThan(100_000_000);
    });

    test('matches fixed-seed context and overlap variants against exhaustive pairs', function () {
        $seed = 7141;
        $next = function () use (&$seed): int {
            $seed = (($seed * 1664525) + 1013904223) & 0xFFFFFFFF;

            return $seed;
        };
        for ($trial = 0; $trial < 40; $trial++) {
            $period = 1 + ($next() % 9);
            $run = array_map(fn($i) => $i % $period, dupRange(100 + ($next() % 40)));
            $streams = [];
            $count = 2 + ($next() % 4);
            for ($i = 0; $i < $count; $i++) {
                $streams[] = Fixtures::syntheticStream("{$i}", [20 + ($next() % 3), ...$run, 30 + ($next() % 3)], 12);
            }
            $original = dupExtractParity($streams);
            $reversed = dupExtractParity(array_reverse($streams));
            expect(DuplicationParity::canonical($reversed['raw']))->toBe(DuplicationParity::canonical($original['raw']));
        }
    });

    test('keeps unequal rolling-hash collisions distinct under input permutations', function () {
        $first = array_fill(0, 100, 200);
        $collision = $first;
        // Adjacent polynomial terms cancel: 31 * (201 - 200) + (169 - 200) = 0.
        $collision[0] = 201;
        $collision[1] = 169;
        $a = Fixtures::syntheticStream('a', $first);
        $b = Fixtures::syntheticStream('b', $collision);
        $c = Fixtures::syntheticStream('c', $first);
        foreach ([[$a, $b, $c], [$c, $b, $a], [$b, $c, $a]] as $order) {
            $result = dupExtractParity($order);
            expect($result['groups'])->toHaveCount(1)
                ->and(array_column($result['groups'][0]['members'], 'path'))->toBe(['a', 'c']);
        }
    });

    test('stops explicitly on extraction, retained-group and occurrence ceilings', function () {
        foreach ([['phaseLimits' => ['extraction' => 0]], ['maxGroups' => 0], ['maxOccurrences' => 1]] as $options) {
            expect(fn() => DuplicationParity::candidate(Fixtures::repeatedStreams(2), $options))
                ->toThrow(DuplicationLimitError::class);
        }
    });
});
