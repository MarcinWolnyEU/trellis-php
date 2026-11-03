<?php

declare(strict_types=1);

namespace Trellis\Tests\Metrics\Support;

use LogicException;
use Trellis\Metrics\TokenStream;

/**
 * Port of src/metrics/tests/duplication-oracle.ts — the test-only exhaustive
 * oracle. Never imported by an audit or offered as a backend.
 *
 * Independently enumerates every left-maximal pair and extends it right
 * without hashes, suffix indexes or the production finalizer, then finalizes
 * groups itself. Its 2,500-token ceiling keeps it a small-input truth oracle,
 * never a resource benchmark.
 *
 * ReferenceGroup: `['tokens' => list<int>, 'members' => list<['path' => string,
 * 'start' => int, 'end' => int]>]` (stream-local half-open token intervals).
 */
final class DuplicationOracle
{
    /**
     * Every eligible raw group (≥ 100 tokens), in earliest-token order.
     *
     * @param list<TokenStream> $streams
     * @return list<array{tokens: list<int>, members: list<array{path: string, start: int, end: int}>}>
     */
    public static function exhaustiveGroups(array $streams): array
    {
        $total = 0;
        $sets = [];
        foreach ($streams as $stream) {
            $total += count($stream->kinds);
            $sets[$stream->sourceSet] = true;
        }
        if ($total > 2_500) {
            throw new LogicException('oracle input exceeds 2500 tokens');
        }
        if (count($sets) > 1) {
            throw new LogicException('oracle requires one source set');
        }
        $groups = [];
        foreach ($streams as $i => $a) {
            foreach ($streams as $j => $b) {
                if ($j < $i) {
                    continue;
                }
                self::enumeratePair($groups, $a, $b, $i === $j);
            }
        }
        // The legacy final sort is stable on equal line/count keys. Its raw groups
        // arrive by earliest token occurrence, rather than this oracle's pair order.
        $offsets = [];
        $offset = 0;
        foreach ($streams as $stream) {
            $offsets[$stream->path] = $offset;
            $offset += count($stream->kinds);
        }
        $first = static function (array $group) use ($offsets): int {
            $min = PHP_INT_MAX;
            foreach ($group['members'] as $member) {
                $min = min($min, ($offsets[$member['path']] ?? 0) + $member['start']);
            }

            return $min;
        };
        $groups = array_values($groups);
        usort($groups, static fn(array $x, array $y): int => $first($x) <=> $first($y));

        return $groups;
    }

    /**
     * Independent finalization: minimum span, strict token containment, then
     * canonical locations.
     *
     * @param list<TokenStream> $streams
     * @return array{groups: list<array<string, mixed>>, raw: list<array{tokens: list<int>, members: list<array{path: string, start: int, end: int}>}>}
     */
    public static function referenceDetection(array $streams): array
    {
        $raw = self::exhaustiveGroups($streams);
        $byPath = [];
        foreach ($streams as $stream) {
            $byPath[$stream->path] = $stream;
        }
        $location = static function (array $member) use ($byPath): array {
            $stream = $byPath[$member['path']] ?? null;
            $start = $stream?->startLines[$member['start']] ?? null;
            $end = $stream?->endLines[$member['end'] - 1] ?? null;
            if ($start === null || $end === null) {
                throw new LogicException('oracle member has no location');
            }

            return [$start, $end];
        };
        $contains = static fn(array $outer, array $inner): bool => $outer['path'] === $inner['path']
            && $outer['start'] <= $inner['start']
            && $outer['end'] >= $inner['end']
            && ($outer['start'] < $inner['start'] || $outer['end'] > $inner['end']);

        $located = [];
        foreach ($raw as $group) {
            $members = array_values(array_filter($group['members'], static function (array $member) use ($location): bool {
                [$start, $end] = $location($member);

                return $end - $start + 1 >= 3;
            }));
            $kept = [];
            foreach ($members as $member) {
                $contained = false;
                foreach ($members as $other) {
                    if ($contains($other, $member)) {
                        $contained = true;
                        break;
                    }
                }
                if (!$contained) {
                    $kept[] = $member;
                }
            }
            if (count($kept) >= 2) {
                $located[] = ['tokens' => $group['tokens'], 'members' => $kept];
            }
        }
        $surviving = [];
        foreach ($located as $index => $group) {
            foreach ($group['members'] as $member) {
                $contained = false;
                foreach ($located as $otherIndex => $other) {
                    if ($otherIndex === $index) {
                        continue;
                    }
                    foreach ($other['members'] as $outer) {
                        if ($contains($outer, $member)) {
                            $contained = true;
                            break 2;
                        }
                    }
                }
                if (!$contained) {
                    $surviving[] = $group;
                    break;
                }
            }
        }
        $memberOrder = static fn(array $a, array $b): int => $a['path'] !== $b['path']
            ? (strcmp($a['path'], $b['path']) < 0 ? -1 : 1)
            : (($a['range']['start']['line'] <=> $b['range']['start']['line'])
                ?: ($a['range']['end']['line'] <=> $b['range']['end']['line']));
        $groups = [];
        foreach ($surviving as $group) {
            $tokenCount = count($group['tokens']);
            $members = [];
            foreach ($group['members'] as $member) {
                [$start, $end] = $location($member);
                $members[] = [
                    'path' => $member['path'],
                    'range' => ['start' => ['line' => $start], 'end' => ['line' => $end]],
                    'tokenCount' => $tokenCount,
                    'lineCount' => $end - $start + 1,
                ];
            }
            usort($members, $memberOrder);
            $groups[] = ['tokenCount' => $tokenCount, 'members' => $members];
        }
        usort($groups, static function (array $a, array $b) use ($memberOrder): int {
            $firstA = $a['members'][0] ?? null;
            $firstB = $b['members'][0] ?? null;
            if ($firstA === null || $firstB === null) {
                throw new LogicException('oracle empty group');
            }

            return $memberOrder($firstA, $firstB)
                ?: (($b['tokenCount'] <=> $a['tokenCount']) ?: (count($b['members']) <=> count($a['members'])));
        });
        $result = [];
        foreach ($groups as $i => $group) {
            $result[] = ['id' => 'clone-group-' . ($i + 1)] + $group;
        }

        return ['groups' => $result, 'raw' => $raw];
    }

    /**
     * Enumerate every left-maximal pair and extend right without hashes or
     * suffix indexes.
     *
     * @param array<string, array{tokens: list<int>, members: list<array{path: string, start: int, end: int}>}> $groups
     */
    private static function enumeratePair(array &$groups, TokenStream $a, TokenStream $b, bool $sameFile): void
    {
        $x = $a->kinds;
        $y = $b->kinds;
        $lengthA = count($x);
        $lengthB = count($y);
        for ($p = 0; $p <= $lengthA - 100; $p++) {
            for ($q = $sameFile ? $p + 1 : 0; $q <= $lengthB - 100; $q++) {
                if ($p > 0 && $q > 0 && $x[$p - 1] === $y[$q - 1]) {
                    continue;
                }
                $length = 0;
                while ($p + $length < $lengthA && $q + $length < $lengthB && $x[$p + $length] === $y[$q + $length]) {
                    $length++;
                }
                if ($length < 100) {
                    continue;
                }
                $tokens = array_slice($x, $p, $length);
                $key = implode(',', $tokens);
                $groups[$key] ??= ['tokens' => $tokens, 'members' => []];
                foreach ([[$a->path, $p], [$b->path, $q]] as [$path, $start]) {
                    $known = false;
                    foreach ($groups[$key]['members'] as $old) {
                        if ($old['path'] === $path && $old['start'] === $start) {
                            $known = true;
                            break;
                        }
                    }
                    if (!$known) {
                        $groups[$key]['members'][] = ['path' => $path, 'start' => $start, 'end' => $start + $length];
                    }
                }
            }
        }
    }
}
