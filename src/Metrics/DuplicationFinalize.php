<?php

declare(strict_types=1);

namespace Trellis\Metrics;

/**
 * Port of src/metrics/duplication-finalize.ts — bounded materialization and
 * containment, preserving the original finalizer's result.
 *
 * Materialization first applies the three-line minimum per member. All
 * members of a group have equal token length, so none strictly contains
 * another. Across eligible groups, a file/start/end-sorted interval sweep
 * marks strict containment, including the equal-end/earlier-start case and
 * excluding equal ranges — the old single-pass subsumption result in
 * O(m log m), with guarded sorting/visits instead of nested group/member
 * scans. Survivors are projected to CloneGroup arrays (see {@see Duplication}),
 * sorted by first member location, then token count (descending), then copy
 * count (descending), and numbered `clone-group-<n>`.
 *
 * Located member (internal): `[file, start, end, startLine, endLine, owner]`.
 */
final class DuplicationFinalize
{
    /**
     * @param array<int, list<RawGroup>> $raw
     * @param list<TokenStream> $streams
     * @param array<int, int> $fileStart
     * @return list<array{id: string, tokenCount: int, members: list<array{path: string, range: array{start: array{line: int}, end: array{line: int}}, tokenCount: int, lineCount: int}>}>
     */
    public static function finalizeCandidateGroups(array $raw, array $streams, array $fileStart, DuplicationWork $work): array
    {
        $work->enter('materialization');
        $located = self::locate($raw, $streams, $fileStart, $work);
        $work->enter('finalization');
        $survives = self::markSurvivors($located, $work);
        $groups = [];
        foreach ($located as $owner => $group) {
            $work->charge();
            if ($survives[$owner] ?? false) {
                $groups[] = self::project($group, $streams, $work);
            }
        }
        usort($groups, static function (array $a, array $b) use ($work): int {
            $work->charge();

            return self::groupOrder($a, $b);
        });
        foreach ($groups as $index => $group) {
            $work->charge();
            $groups[$index] = ['id' => 'clone-group-' . ($index + 1)] + $group;
        }
        $work->checkpoint();

        return $groups;
    }

    /**
     * Upstream `memberOrder`: path (code-unit order via `strcmp`), start line, end line.
     *
     * @param array{path: string, range: array{start: array{line: int}, end: array{line: int}}} $a
     * @param array{path: string, range: array{start: array{line: int}, end: array{line: int}}} $b
     */
    public static function memberOrder(array $a, array $b): int
    {
        if ($a['path'] !== $b['path']) {
            return strcmp($a['path'], $b['path']) < 0 ? -1 : 1;
        }

        return ($a['range']['start']['line'] <=> $b['range']['start']['line'])
            ?: ($a['range']['end']['line'] <=> $b['range']['end']['line']);
    }

    /**
     * Upstream `groupOrder`: first member location, then token count
     * (descending), then copy count (descending).
     *
     * @param array{tokenCount: int, members: list<array{path: string, range: array{start: array{line: int}, end: array{line: int}}}>} $a
     * @param array{tokenCount: int, members: list<array{path: string, range: array{start: array{line: int}, end: array{line: int}}}>} $b
     */
    public static function groupOrder(array $a, array $b): int
    {
        $firstA = $a['members'][0] ?? null;
        $firstB = $b['members'][0] ?? null;
        if ($firstA === null || $firstB === null) {
            return 0;
        }

        return self::memberOrder($firstA, $firstB)
            ?: (($b['tokenCount'] <=> $a['tokenCount']) ?: (count($b['members']) <=> count($a['members'])));
    }

    /**
     * Resolve raw members to line ranges and apply the per-member line minimum.
     *
     * @param array<int, list<RawGroup>> $raw
     * @param list<TokenStream> $streams
     * @param array<int, int> $fileStart
     * @return list<array{length: int, members: list<array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int}>}>
     */
    private static function locate(array $raw, array $streams, array $fileStart, DuplicationWork $work): array
    {
        $groups = [];
        foreach ($raw as $sameLength) {
            $work->charge();
            foreach ($sameLength as $group) {
                $work->retainGroup();
                $owner = count($groups);
                $length = $group->length;
                $members = [];
                $work->charge(6 * count($group->members));
                foreach ($group->members as $start => $file) {
                    $stream = $streams[$file];
                    $offset = $fileStart[$file];
                    $startLine = $stream->startLines[$start - $offset] ?? 1;
                    $endLine = $stream->endLines[$start + $length - $offset - 1] ?? $startLine;
                    if ($endLine - $startLine + 1 < Duplication::DUPLICATION_MIN_LINES) {
                        continue;
                    }
                    $work->retainOccurrence();
                    $members[] = [$file, $start, $start + $length, $startLine, $endLine, $owner];
                }
                if (count($members) >= 2) {
                    $groups[] = ['length' => $length, 'members' => $members];
                }
            }
        }

        return $groups;
    }

    /**
     * Mark every located group that has at least one member not strictly
     * token-contained in any other located member of the same file.
     *
     * @param list<array{length: int, members: list<array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int}>}> $groups
     * @return array<int, bool> owner => survives
     */
    private static function markSurvivors(array $groups, DuplicationWork $work): array
    {
        $ordered = [];
        foreach ($groups as $group) {
            $work->charge();
            foreach ($group['members'] as $member) {
                $work->reserve(2);
                $ordered[] = $member;
            }
        }
        usort($ordered, static function (array $a, array $b) use ($work): int {
            $work->charge(3);

            return ($a[0] <=> $b[0]) ?: (($a[1] <=> $b[1]) ?: ($b[2] <=> $a[2]));
        });
        $survives = [];
        $file = -1;
        $start = -1;
        $priorEnd = -1;
        $sameStartEnd = -1;
        $count = count($ordered);
        $paid = 0;
        for ($i = 0; $i < $count; $i++) {
            if ($i === $paid) {
                $paid = $work->prepay($i, $count, 5);
            }
            [$memberFile, $memberStart, $memberEnd, , , $owner] = $ordered[$i];
            if ($memberFile !== $file) {
                $file = $memberFile;
                $start = -1;
                $priorEnd = -1;
                $sameStartEnd = -1;
            }
            if ($memberStart !== $start) {
                $priorEnd = max($priorEnd, $sameStartEnd);
                $sameStartEnd = -1;
                $start = $memberStart;
            }
            if ($priorEnd < $memberEnd && $sameStartEnd <= $memberEnd) {
                $survives[$owner] = true;
            }
            $sameStartEnd = max($sameStartEnd, $memberEnd);
        }
        $work->release($count * 2);

        return $survives;
    }

    /**
     * @param array{length: int, members: list<array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int}>} $group
     * @param list<TokenStream> $streams
     * @return array{tokenCount: int, members: list<array{path: string, range: array{start: array{line: int}, end: array{line: int}}, tokenCount: int, lineCount: int}>}
     */
    private static function project(array $group, array $streams, DuplicationWork $work): array
    {
        $work->retainGroup();
        $members = [];
        foreach ($group['members'] as [$file, , , $startLine, $endLine]) {
            $work->retainOccurrence();
            $members[] = [
                'path' => $streams[$file]->path,
                'range' => ['start' => ['line' => $startLine], 'end' => ['line' => $endLine]],
                'tokenCount' => $group['length'],
                'lineCount' => $endLine - $startLine + 1,
            ];
        }
        usort($members, static function (array $a, array $b) use ($work): int {
            $work->charge();

            return self::memberOrder($a, $b);
        });

        return ['tokenCount' => $group['length'], 'members' => $members];
    }
}
