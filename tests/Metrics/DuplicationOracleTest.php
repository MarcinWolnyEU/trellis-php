<?php

declare(strict_types=1);

use Trellis\Metrics\Duplication;
use Trellis\Metrics\TokenStream;
use Trellis\Tests\Metrics\Support\DuplicationFixtures as Fixtures;
use Trellis\Tests\Metrics\Support\DuplicationOracle;
use Trellis\Tests\Metrics\Support\LegacyDuplication;

/**
 * The complete legacy engine must agree with the oracle (an incomplete
 * engine result is never a parity oracle).
 *
 * @param list<TokenStream> $streams
 * @return array{groups: list<array<string, mixed>>, raw: list<array<string, mixed>>}
 */
function dupOracleParity(array $streams): array
{
    $reference = DuplicationOracle::referenceDetection($streams);
    $previous = LegacyDuplication::detectClones($streams);
    if ($previous['exhaustion'] !== null) {
        throw new LogicException('incomplete engine result is not a parity oracle');
    }
    expect($previous['groups'])->toBe($reference['groups']);

    return $reference;
}

describe('native duplication semantic oracle', function () {
    foreach ([99, 100, 101] as $length) {
        test("enforces the {$length}-token boundary with exact token and line locations", function () use ($length) {
            $run = array_slice(range(1, 101), 0, $length);
            $result = dupOracleParity([Fixtures::syntheticStream('a.php', $run), Fixtures::syntheticStream('b.php', $run)]);
            expect($result['groups'])->toHaveCount($length < 100 ? 0 : 1);
            if ($length >= 100) {
                expect($result['raw'][0]['members'])->toBe([
                    ['path' => 'a.php', 'start' => 0, 'end' => $length],
                    ['path' => 'b.php', 'start' => 0, 'end' => $length],
                ])
                    ->and($result['groups'][0]['tokenCount'])->toBe($length)
                    ->and(array_column($result['groups'][0]['members'], 'range'))->toBe([
                        ['start' => ['line' => 1], 'end' => ['line' => 3]],
                        ['start' => ['line' => 1], 'end' => ['line' => 3]],
                    ]);
            }
        });
    }

    test('requires three lines per surviving member', function () {
        $run = range(1, 101);
        expect(dupOracleParity([Fixtures::syntheticStream('a.php', $run, 2), Fixtures::syntheticStream('b.php', $run, 3)])['groups'])
            ->toBe([]);
        expect(dupOracleParity([Fixtures::syntheticStream('a.php', $run, 3), Fixtures::syntheticStream('b.php', $run, 3)])['groups'])
            ->toHaveCount(1);
    });

    test('separates maximal branches instead of transitively joining overlapping content', function () {
        $first = range(1, 100);
        $second = array_map(fn($kind) => $kind + 110, $first);
        $streams = [
            Fixtures::syntheticStream('a.php', [...$first, ...$second], 8),
            Fixtures::syntheticStream('b.php', [...$first, 250], 4),
            Fixtures::syntheticStream('c.php', [251, ...$second], 4),
        ];
        $result = dupOracleParity($streams);
        $paths = array_map(fn(array $group) => array_column($group['members'], 'path'), $result['groups']);
        expect($paths)->toBe([['a.php', 'b.php'], ['a.php', 'c.php']]);
        expect(dupOracleParity(array_reverse($streams))['groups'])->toBe($result['groups']);
    });

    test('preserves within-file overlapping periodic and single-token runs', function () {
        foreach ([1, 3, 11] as $period) {
            $stream = Fixtures::syntheticStream('a.php', array_map(fn($i) => ($i % $period) + 1, range(0, 210)), 15);
            $result = dupOracleParity([$stream]);
            expect($result['groups'])->toHaveCount(1)
                ->and($result['groups'][0]['tokenCount'])->toBe(211 - $period);
            $startsAtPeriod = false;
            foreach ($result['raw'] as $group) {
                foreach ($group['members'] as $member) {
                    $startsAtPeriod = $startsAtPeriod || $member['start'] === $period;
                }
            }
            expect($startsAtPeriod)->toBeTrue();
        }
    });

    test('never crosses file boundaries or treats empty files as clean duplicate members', function () {
        $split = range(1, 100);
        expect(dupOracleParity([
            Fixtures::syntheticStream('a.php', array_slice($split, 0, 50)),
            Fixtures::syntheticStream('b.php', array_slice($split, 50)),
            Fixtures::syntheticStream('c.php', $split),
            Fixtures::syntheticStream('empty.php', []),
        ])['groups'])->toBe([]);
        // Real kind values remain tokens; the index reserves distinct internal sentinels.
        expect(dupOracleParity([
            Fixtures::syntheticStream('a.php', array_fill(0, 100, 0)),
            Fixtures::syntheticStream('b.php', array_fill(0, 100, 0)),
        ])['groups'])->toHaveCount(1);
        expect(dupOracleParity([])['groups'])->toBe([]);
    });

    test('freezes exact, renamed and divergence-split tokenization from the shared parse', function () {
        $original = Fixtures::repeatedSource('alpha');
        $renamed = preg_replace('/\$x\b/', '$value', str_replace('alpha', 'beta', $original));
        $base = Duplication::collectTokenStream(Fixtures::sourceFile('a.php', $original));
        foreach ([$original, $renamed] as $text) {
            $result = dupOracleParity([$base, Duplication::collectTokenStream(Fixtures::sourceFile('b.php', $text))]);
            expect($result['groups'][0]['tokenCount'])->toBe(229)
                ->and(array_column($result['groups'][0]['members'], 'lineCount'))->toBe([27, 27]);
        }
        $edited = str_replace(' if ($value === 12) return 13;', " print(\$value);\n if (\$value === 12) return 13;", $renamed);
        $result = dupOracleParity([$base, Duplication::collectTokenStream(Fixtures::sourceFile('b.php', $edited))]);
        expect(count($result['groups']))->toBeGreaterThan(0);
        foreach ($result['groups'] as $group) {
            expect($group['tokenCount'])->toBeLessThan(229);
        }
    });

    foreach ([2, 10] as $copies) {
        test("retains all {$copies} copies in a complete reference group", function () use ($copies) {
            $result = dupOracleParity(Fixtures::repeatedStreams($copies));
            expect($result['groups'])->toHaveCount(1)
                ->and($result['groups'][0]['tokenCount'])->toBe(229)
                ->and($result['groups'][0]['members'])->toHaveCount($copies);
        });
    }

    test('records forty-copy exhaustion without treating partial old output as truth', function () {
        $streams = Fixtures::repeatedStreams(40);
        expect(LegacyDuplication::detectClones($streams)['exhaustion'])->toBe(['kind' => 'match-work', 'limit' => 100_000_000]);
        expect(fn() => DuplicationOracle::exhaustiveGroups($streams))->toThrow(LogicException::class, 'oracle input exceeds 2500 tokens');
    });

    test('refuses cross-source-set inputs instead of certifying production/test mixing', function () {
        $a = Fixtures::syntheticStream('a.php', range(1, 101));
        expect(fn() => DuplicationOracle::exhaustiveGroups([$a, $a->with('a.test.php', 'test')]))
            ->toThrow(LogicException::class, 'one source set');
    });
});
