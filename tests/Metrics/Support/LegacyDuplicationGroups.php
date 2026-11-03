<?php

declare(strict_types=1);

namespace Trellis\Tests\Metrics\Support;

use Trellis\Metrics\Duplication;
use Trellis\Metrics\RawGroup;
use Trellis\Metrics\TokenStream;

/**
 * Port of src/metrics/tests/legacy-duplication-groups.ts — the frozen
 * finalizer reference, for bounded regression tests only (never imported by
 * an audit).
 *
 * Clone-group finalization (SPEC §5.3, trellis-6e4c): members spanning fewer
 * than {@see Duplication::DUPLICATION_MIN_LINES} lines are dropped; same-file
 * token-contained members are dropped; groups with fewer than two surviving
 * members are dropped; a group whose every member is token-contained in
 * members of other groups is **subsumed** and dropped; survivors are sorted by
 * location (never hash-map order) and assigned stable `clone-group-<n>` ids.
 * Deliberately quadratic (nested scans), exactly like the original.
 *
 * Located member (internal): `['file', 'start', 'end', 'path', 'startLine', 'endLine']`.
 */
final class LegacyDuplicationGroups
{
    /**
     * Fold raw groups into the final deterministic group list. Subsumption is
     * single-pass: strict containment is transitive, so a group subsumed
     * through a chain is subsumed directly by the chain's largest group.
     *
     * @param array<int, list<RawGroup>> $byLength
     * @param list<TokenStream> $streams
     * @param list<int> $fileStart
     * @return list<array<string, mixed>> CloneGroup list
     */
    public static function finalizeGroups(array $byLength, array $streams, array $fileStart): array
    {
        $groups = [];
        foreach ($byLength as $sameLength) {
            foreach ($sameLength as $group) {
                $members = self::locateGroup($group, $streams, $fileStart);
                if (count($members) >= 2) {
                    $groups[] = ['length' => $group->length, 'members' => $members];
                }
            }
        }
        $surviving = [];
        foreach ($groups as $index => $group) {
            $survives = false;
            foreach ($group['members'] as $member) {
                $contained = false;
                foreach ($groups as $otherIndex => $other) {
                    if ($otherIndex === $index) {
                        continue;
                    }
                    foreach ($other['members'] as $outer) {
                        if (self::contains($outer, $member)) {
                            $contained = true;
                            break 2;
                        }
                    }
                }
                if (!$contained) {
                    $survives = true;
                    break;
                }
            }
            if ($survives) {
                $surviving[] = self::materializeGroup($group);
            }
        }
        usort($surviving, self::byGroup(...));
        $result = [];
        foreach ($surviving as $index => $group) {
            $result[] = ['id' => 'clone-group-' . ($index + 1)] + $group;
        }

        return $result;
    }

    /** True when `$inner` is strictly token-contained in `$outer` (same file). */
    private static function contains(array $outer, array $inner): bool
    {
        return $outer['file'] === $inner['file']
            && $outer['start'] <= $inner['start']
            && $outer['end'] >= $inner['end']
            && ($outer['start'] < $inner['start'] || $outer['end'] > $inner['end']);
    }

    /**
     * Resolve raw members to located ones, applying the minimum-line and containment rules.
     *
     * @param list<TokenStream> $streams
     * @param list<int> $fileStart
     * @return list<array<string, mixed>>
     */
    private static function locateGroup(RawGroup $group, array $streams, array $fileStart): array
    {
        $located = [];
        foreach ($group->members as $start => $file) {
            $stream = $streams[$file] ?? null;
            if ($stream === null) {
                continue;
            }
            $localStart = $start - ($fileStart[$file] ?? 0);
            $localEnd = $start + $group->length - ($fileStart[$file] ?? 0) - 1;
            $startLine = $stream->startLines[$localStart] ?? 1;
            $endLine = $stream->endLines[$localEnd] ?? $startLine;
            if ($endLine - $startLine + 1 < Duplication::DUPLICATION_MIN_LINES) {
                continue;
            }
            $located[] = [
                'file' => $file,
                'start' => $start,
                'end' => $start + $group->length,
                'path' => $stream->path,
                'startLine' => $startLine,
                'endLine' => $endLine,
            ];
        }
        $kept = [];
        foreach ($located as $index => $member) {
            $contained = false;
            foreach ($located as $otherIndex => $other) {
                if ($otherIndex !== $index && self::contains($other, $member)) {
                    $contained = true;
                    break;
                }
            }
            if (!$contained) {
                $kept[] = $member;
            }
        }

        return $kept;
    }

    /** Deterministic member order: path, then start line, then end line. */
    private static function byMember(array $a, array $b): int
    {
        if ($a['path'] !== $b['path']) {
            return strcmp($a['path'], $b['path']) < 0 ? -1 : 1;
        }
        if ($a['range']['start']['line'] !== $b['range']['start']['line']) {
            return $a['range']['start']['line'] <=> $b['range']['start']['line'];
        }

        return $a['range']['end']['line'] <=> $b['range']['end']['line'];
    }

    /**
     * Materialize one surviving group's members into sorted CloneMembers.
     *
     * @param array{length: int, members: list<array<string, mixed>>} $group
     * @return array{tokenCount: int, members: list<array<string, mixed>>}
     */
    private static function materializeGroup(array $group): array
    {
        $members = [];
        foreach ($group['members'] as $member) {
            $members[] = [
                'path' => $member['path'],
                'range' => ['start' => ['line' => $member['startLine']], 'end' => ['line' => $member['endLine']]],
                'tokenCount' => $group['length'],
                'lineCount' => $member['endLine'] - $member['startLine'] + 1,
            ];
        }
        usort($members, self::byMember(...));

        return ['tokenCount' => $group['length'], 'members' => $members];
    }

    /** Deterministic group order: first member's location, then token count, then copy count. */
    private static function byGroup(array $a, array $b): int
    {
        $firstA = $a['members'][0] ?? null;
        $firstB = $b['members'][0] ?? null;
        if ($firstA === null || $firstB === null) {
            return 0;
        }
        $byLocation = self::byMember($firstA, $firstB);
        if ($byLocation !== 0) {
            return $byLocation;
        }
        if ($a['tokenCount'] !== $b['tokenCount']) {
            return $b['tokenCount'] <=> $a['tokenCount'];
        }

        return count($b['members']) <=> count($a['members']);
    }
}
