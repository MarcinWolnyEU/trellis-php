<?php

declare(strict_types=1);

namespace Trellis\Tests\Metrics\Support;

use LogicException;
use Trellis\Metrics\DuplicationExtract;
use Trellis\Metrics\DuplicationFinalize;
use Trellis\Metrics\DuplicationIndexInput;
use Trellis\Metrics\DuplicationOrder;
use Trellis\Metrics\DuplicationSuffix;
use Trellis\Metrics\DuplicationWork;
use Trellis\Metrics\TokenStream;

/**
 * Shared harness of the upstream `duplication-extract.test.ts` helpers
 * (`candidate`, `canonical`, `parity`): the staged SA-IS pipeline against the
 * exhaustive oracle and the legacy reference engine.
 */
final class DuplicationParity
{
    /**
     * Run index → extraction → ordering → both finalizers over `$streams`.
     * Throws when the bounded finalizer disagrees with the legacy finalizer on
     * the same raw groups, or a raw member's tokens differ from its group's.
     *
     * @param list<TokenStream> $streams
     * @param array<string, mixed> $options
     * @return array{groups: list<array<string, mixed>>, raw: list<array{tokens: list<int>, members: list<array{path: string, start: int, end: int}>}>, work: DuplicationWork}
     */
    public static function candidate(array $streams, array $options = []): array
    {
        $work = new DuplicationWork($options);
        $data = DuplicationIndexInput::rankTokenStreams($streams, $work);
        $sa = DuplicationSuffix::suffixArray($data->tokens, $data->alphabetSize, $work);
        $lcp = DuplicationSuffix::longestCommonPrefixes($data->tokens, $sa, $work);
        $raw = DuplicationExtract::extractCloneGroups($data, $sa, $lcp, $work);
        DuplicationOrder::orderRawGroups($raw, $streams, $data, $work);
        $groups = LegacyDuplicationGroups::finalizeGroups($raw, $streams, $data->fileStart);
        $bounded = DuplicationFinalize::finalizeCandidateGroups($raw, $streams, $data->fileStart, $work);
        if ($bounded !== $groups) {
            throw new LogicException('bounded finalizer disagrees with the legacy finalizer');
        }
        $referenceRaw = [];
        foreach ($raw as $sameLength) {
            foreach ($sameLength as $group) {
                $stream = $streams[$group->repFile];
                $start = $group->repStart - $data->fileStart[$group->repFile];
                $tokens = array_slice($stream->kinds, $start, $group->length);
                $members = [];
                foreach ($group->members as $memberStart => $file) {
                    $local = $memberStart - $data->fileStart[$file];
                    if (array_slice($streams[$file]->kinds, $local, $group->length) !== $tokens) {
                        throw new LogicException('raw member content differs from its group');
                    }
                    $members[] = ['path' => $streams[$file]->path, 'start' => $local, 'end' => $local + $group->length];
                }
                $referenceRaw[] = ['tokens' => $tokens, 'members' => $members];
            }
        }

        return ['groups' => $groups, 'raw' => $referenceRaw, 'work' => $work];
    }

    /**
     * Raw groups in a canonical order: members by path then start, groups by token content.
     *
     * @param list<array{tokens: list<int>, members: list<array{path: string, start: int, end: int}>}> $raw
     * @return list<array{tokens: list<int>, members: list<array{path: string, start: int, end: int}>}>
     */
    public static function canonical(array $raw): array
    {
        foreach ($raw as $i => $group) {
            usort($group['members'], static fn(array $a, array $b): int => (strcmp($a['path'], $b['path']) <=> 0)
                ?: ($a['start'] <=> $b['start']));
            $raw[$i] = $group;
        }
        usort($raw, static fn(array $a, array $b): int => strcmp(json_encode($a['tokens']), json_encode($b['tokens'])) <=> 0);

        return $raw;
    }

    /**
     * Finalized group payloads without ids, sorted (order-insensitive comparison).
     *
     * @param list<array<string, mixed>> $groups
     * @return list<string>
     */
    public static function payloads(array $groups): array
    {
        $payloads = [];
        foreach ($groups as $group) {
            unset($group['id']);
            $payloads[] = json_encode($group);
        }
        sort($payloads, SORT_STRING);

        return $payloads;
    }
}
