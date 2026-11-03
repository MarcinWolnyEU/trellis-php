<?php

declare(strict_types=1);

namespace Trellis\Metrics;

/**
 * Port of src/metrics/line-overlap.ts — inclusive line context only,
 * independent of token matching and score accounting (SPEC §5.3
 * "Line-overlap review context", trellis-8a72).
 *
 * Produces `facts.lineOverlap` v1 (`\Trellis\Contract\LineOverlap::lineOverlap()`):
 * `['version' => 1, 'overlaps' => bool, 'memberIndexes' => list<int>, 'spans'
 * => list<['path' => string, 'startLine' => int, 'endLine' => int]>]`.
 * Zero-based `memberIndexes` identify affected entries of the finding's
 * `facts.members`; `spans` are the sorted union of inclusive ranges covered
 * by at least two members of the group in the same file. This is line
 * overlap, not proof of token overlap or a safe extraction opportunity.
 */
final class LineOverlap
{
    /**
     * O(n log n) time and O(n) output: never enumerate a quadratic set of
     * member pairs.
     *
     * @param list<array{path: string, range: array{start: array{line: int}, end: array{line: int}}}> $members
     * @return array{version: int, overlaps: bool, memberIndexes: list<int>, spans: list<array{path: string, startLine: int, endLine: int}>}
     */
    public static function cloneLineOverlap(array $members): array
    {
        $ordered = self::orderedMembers($members);
        $memberIndexes = [];
        $events = [];
        $path = '';
        $furthestEnd = 0;
        $count = count($ordered);
        foreach ($ordered as $i => [$memberPath, $start, $end, $index]) {
            if ($path !== $memberPath) {
                $path = $memberPath;
                $furthestEnd = 0;
            }
            $next = $i + 1 < $count ? $ordered[$i + 1] : null;
            if ($start <= $furthestEnd || ($next !== null && $next[0] === $path && $next[1] <= $end)) {
                $memberIndexes[] = $index;
            }
            $furthestEnd = max($furthestEnd, $end);
            $events[$path][$start] = ($events[$path][$start] ?? 0) + 1;
            $events[$path][$end + 1] = ($events[$path][$end + 1] ?? 0) - 1;
        }
        sort($memberIndexes);
        $spans = self::overlapSpans($events);

        return [
            'version' => 1,
            'overlaps' => $spans !== [],
            'memberIndexes' => $memberIndexes,
            'spans' => $spans,
        ];
    }

    /**
     * Members as `[path, startLine, endLine, memberIndex]` tuples, sorted by
     * path, start, end, then original index.
     *
     * @param list<array{path: string, range: array{start: array{line: int}, end: array{line: int}}}> $members
     * @return list<array{string, int, int, int}>
     */
    private static function orderedMembers(array $members): array
    {
        $ordered = [];
        foreach ($members as $index => $member) {
            $ordered[] = [$member['path'], $member['range']['start']['line'], $member['range']['end']['line'], $index];
        }
        usort($ordered, static fn(array $a, array $b): int => (strcmp($a[0], $b[0]) <=> 0)
            ?: (($a[1] <=> $b[1]) ?: (($a[2] <=> $b[2]) ?: ($a[3] <=> $b[3]))));

        return $ordered;
    }

    /**
     * @param array<string, array<int, int>> $events path => line => coverage delta (paths in sorted order)
     * @return list<array{path: string, startLine: int, endLine: int}>
     */
    private static function overlapSpans(array $events): array
    {
        $spans = [];
        foreach ($events as $path => $fileEvents) {
            ksort($fileEvents, SORT_NUMERIC);
            $active = 0;
            $startLine = 0;
            foreach ($fileEvents as $line => $delta) {
                $previous = $active;
                $active += $delta;
                if ($previous < 2 && $active >= 2) {
                    $startLine = $line;
                }
                if ($previous >= 2 && $active < 2) {
                    $spans[] = ['path' => (string) $path, 'startLine' => $startLine, 'endLine' => $line - 1];
                }
            }
        }

        return $spans;
    }
}
