<?php

declare(strict_types=1);

use Trellis\Metrics\DuplicationIndexInput;
use Trellis\Metrics\DuplicationLimitError;
use Trellis\Metrics\DuplicationSuffix;
use Trellis\Metrics\DuplicationWork;
use Trellis\Tests\Metrics\Support\DuplicationFixtures;

/**
 * Exhaustive suffix order and LCP check of the ranked concatenation of `$streams`.
 *
 * @param list<list<int>> $streams
 */
function dupSuffixVerify(array $streams): void
{
    $work = new DuplicationWork();
    $input = [];
    foreach ($streams as $i => $kinds) {
        $input[] = DuplicationFixtures::syntheticStream("{$i}.php", $kinds);
    }
    $data = DuplicationIndexInput::rankTokenStreams($input, $work);
    $sa = DuplicationSuffix::suffixArray($data->tokens, $data->alphabetSize, $work);
    $lcp = DuplicationSuffix::longestCommonPrefixes($data->tokens, $sa, $work);
    $tokens = $data->tokens;
    $n = count($tokens);
    $expected = array_keys($tokens);
    usort($expected, static function (int $a, int $b) use ($tokens, $n): int {
        while ($a < $n && $b < $n) {
            $difference = $tokens[$a++] - $tokens[$b++];
            if ($difference !== 0) {
                return $difference;
            }
        }

        return $b - $a;
    });
    expect($sa)->toBe($expected);
    foreach ($sa as $rank => $position) {
        $previous = $rank > 0 ? $sa[$rank - 1] : 0;
        $common = 0;
        while (
            $rank > 0
            && $position + $common < $n
            && $previous + $common < $n
            && $tokens[$position + $common] === $tokens[$previous + $common]
        ) {
            $common++;
        }
        expect($lcp[$rank])->toBe($common);
        expect($position + $common)->toBeLessThanOrEqual($data->fileEnd[$data->fileOf[$position]]);
    }
    $total = 0;
    foreach ($streams as $kinds) {
        $total += count($kinds);
    }
    expect($data->tokenCount)->toBe($total)
        ->and($work->liveCells)->toBe($n * 4 + count($streams) * 2)
        ->and($work->counts['input'])->toBeGreaterThanOrEqual($data->tokenCount);
}

/** Upstream's fixed-seed LCG (`Math.imul(state, 1664525) + 1013904223 >>> 0`). */
function dupLcg(int &$state): int
{
    $state = (($state * 1664525) + 1013904223) & 0xFFFFFFFF;

    return $state;
}

describe('suffixArray', function () {
    test('orders empty, singleton, equal-prefix, periodic and repeated-kind streams', function () {
        foreach ([
            [],
            [[]],
            [[], [], []],
            [[0]],
            [[9, 9, 9]],
            [[0, 1, 0, 1, 0, 1]],
            [[1, 2], [1, 2, 3], [], [1, 2]],
            [[0x7fffffff, 0], [0, 0x7fffffff]],
            [[8, 7, 6, 5]],
        ] as $streams) {
            dupSuffixVerify($streams);
        }
    });

    test('matches exhaustive ordering and LCP for fixed-seed generated streams', function () {
        $state = 0x19a87;
        for ($trial = 0; $trial < 250; $trial++) {
            $streams = [];
            $files = dupLcg($state) % 7;
            for ($f = 0; $f < $files; $f++) {
                $length = dupLcg($state) % 45;
                $kinds = [];
                for ($i = 0; $i < $length; $i++) {
                    $kinds[] = dupLcg($state) % 13;
                }
                $streams[] = $kinds;
            }
            dupSuffixVerify($streams);
        }
    });

    test('keeps unique boundaries outside the full integer token alphabet', function () {
        $work = new DuplicationWork();
        $data = DuplicationIndexInput::rankTokenStreams([
            DuplicationFixtures::syntheticStream('a', [0, 2]),
            DuplicationFixtures::syntheticStream('b', [0, 2]),
        ], $work);
        expect($data->tokens)->toBe([3, 4, 1, 3, 4, 2])
            ->and($data->fileStart)->toBe([0, 3])
            ->and($data->fileEnd)->toBe([2, 5])
            ->and($data->fileOf)->toBe([0, 0, 0, 1, 1, 1]);
        $sa = DuplicationSuffix::suffixArray($data->tokens, $data->alphabetSize, $work);
        expect(max(DuplicationSuffix::longestCommonPrefixes($data->tokens, $sa, $work)))->toBe(2);
    });

    test('rejects oversized input before allocating combined arrays', function () {
        foreach ([['maxTokens' => 2], ['maxStreams' => 0]] as $limits) {
            $work = new DuplicationWork($limits);
            expect(fn() => DuplicationIndexInput::rankTokenStreams(
                [DuplicationFixtures::syntheticStream('a', [1, 2, 3])],
                $work,
            ))->toThrow(DuplicationLimitError::class);
            expect($work->peakCells)->toBe(0);
        }
    });

    test('rejects malformed token kinds without treating them as sentinels', function () {
        foreach ([-1, 0.5, NAN, INF, 0x80000000, '1'] as $kind) {
            expect(fn() => DuplicationIndexInput::rankTokenStreams(
                [DuplicationFixtures::syntheticStream('a', [$kind])],
                new DuplicationWork(),
            ))->toThrow(RangeException::class);
        }
    });

    test('fails deterministically on index work and numeric allocation limits', function () {
        $run = function (): array {
            $work = new DuplicationWork(['phaseLimits' => ['index' => 30]]);
            $data = DuplicationIndexInput::rankTokenStreams([DuplicationFixtures::syntheticStream('a', [1, 1, 1, 1])], $work);
            try {
                DuplicationSuffix::suffixArray($data->tokens, $data->alphabetSize, $work);
            } catch (DuplicationLimitError $error) {
                return ['exhaustion' => $error->exhaustion, 'counts' => $work->counts];
            }
            throw new LogicException('Expected exhaustion');
        };
        expect($run())->toBe($run())
            ->and($run()['exhaustion'])->toBe(['phase' => 'index', 'kind' => 'phase-work', 'limit' => 30]);
        expect(fn() => DuplicationSuffix::suffixArray([1], 1, new DuplicationWork(['maxWorkingCells' => 0])))
            ->toThrow(DuplicationLimitError::class);
    });
});
