<?php

declare(strict_types=1);

namespace Trellis\Metrics;

use Closure;
use LogicException;
use Trellis\Syntax\FileSyntax;

/**
 * Port of src/metrics/duplication-candidate.ts — the single bounded native
 * engine, promoted after trellis-b594 acceptance. Candidate names retain the
 * acceptance harness seam; there is no runtime engine selector.
 *
 * Whole-scope collection, indexing (SA-IS + Kasai), maximal extraction,
 * legacy-compatible ordering, finalization and code-line union share one
 * {@see DuplicationWork} guard. No groups or totals are committed until every
 * requested phase and the final cancellation check complete: a stopped pass
 * returns its located stop, empty groups and `null` totals — never a
 * complete zero.
 *
 * CandidateDetection shape: `['diagnosticFiles' => list<string>, 'groups' =>
 * list<CloneGroup>, 'totals' => ['codeLines' => int, 'duplicatedLines' => int,
 * 'density' => int|float|null]|null, 'exhaustion' => DuplicationStop|null,
 * 'tokenCount' => int, 'work' => ['total' => int, 'phases' => array<phase, int>,
 * 'peakCells' => int, 'groups' => int, 'occurrences' => int]]`. `totals` is
 * null when line accounting was not requested or the pass was incomplete.
 */
final class DuplicationCandidate
{
    /**
     * Detect clones in one source set's already-collected token streams.
     *
     * @param list<TokenStream> $streams
     * @param array<string, mixed> $options {@see DuplicationWork} options
     * @return array<string, mixed> CandidateDetection
     */
    public static function detectCandidateClones(array $streams, array $options = []): array
    {
        $work = new DuplicationWork($options);

        return self::run($work, static fn(): array => [
            'groups' => self::detect($streams, $work),
            'totals' => null,
            'diagnosticFiles' => [],
        ]);
    }

    /**
     * Collection, detection, materialization, containment and line unions of
     * one source set's files under one budget.
     *
     * @param list<FileSyntax> $files
     * @param array<string, mixed> $options {@see DuplicationWork} options
     * @return array<string, mixed> CandidateDetection
     */
    public static function measureCandidateScope(array $files, array $options = []): array
    {
        $work = new DuplicationWork($options);

        return self::run($work, static function () use ($files, $work): array {
            [$streams, $diagnosticFiles] = self::collectFiles($files, $work);
            $groups = self::detect($streams, $work);

            return [
                'groups' => $groups,
                'totals' => DuplicationAccount::accountCandidateLines($files, $groups, $work),
                'diagnosticFiles' => $diagnosticFiles,
            ];
        });
    }

    /**
     * @param list<FileSyntax> $files
     * @return array{0: list<TokenStream>, 1: list<string>}
     */
    private static function collectFiles(array $files, DuplicationWork $work): array
    {
        $work->enter('input');
        if (count($files) > $work->limits['maxStreams']) {
            $work->stop('maxStreams', $work->limits['maxStreams']);
        }
        $streams = [];
        $diagnosticFiles = [];
        $sourceSet = $files[0]->sourceSet ?? null;
        foreach ($files as $file) {
            $work->charge();
            if ($file->sourceSet !== $sourceSet) {
                throw new LogicException('Duplication requires one source set');
            }
            if ($file->diagnostics !== []) {
                $work->reserve(2);
                $diagnosticFiles[] = $file->path;
            }
            $streams[] = Duplication::collectControlledTokens($file, $work);
        }
        usort($diagnosticFiles, static function (string $a, string $b) use ($work): int {
            $work->charge();

            return strcmp($a, $b) <=> 0;
        });
        $work->checkpoint();

        return [$streams, $diagnosticFiles];
    }

    /**
     * @param list<TokenStream> $streams
     * @return list<array{id: string, tokenCount: int, members: list<array{path: string, range: array{start: array{line: int}, end: array{line: int}}, tokenCount: int, lineCount: int}>}> CloneGroup list
     */
    private static function detect(array $streams, DuplicationWork $work): array
    {
        $work->enter('input');
        if (count($streams) > $work->limits['maxStreams']) {
            $work->stop('maxStreams', $work->limits['maxStreams']);
        }
        $sourceSet = $streams[0]->sourceSet ?? null;
        foreach ($streams as $stream) {
            $work->charge();
            if ($stream->sourceSet !== $sourceSet) {
                throw new LogicException('Duplication requires one source set');
            }
        }
        $data = DuplicationIndexInput::rankTokenStreams($streams, $work);
        if ($data->tokens === []) {
            return [];
        }
        $sa = DuplicationSuffix::suffixArray($data->tokens, $data->alphabetSize, $work);
        $lcp = DuplicationSuffix::longestCommonPrefixes($data->tokens, $sa, $work);
        $raw = DuplicationExtract::extractCloneGroups($data, $sa, $lcp, $work);
        // PHP frees index memory as soon as it is dead; the reservations stay as upstream's.
        unset($sa, $lcp);
        DuplicationOrder::orderRawGroups($raw, $streams, $data, $work);

        return DuplicationFinalize::finalizeCandidateGroups($raw, $streams, $data->fileStart, $work);
    }

    /**
     * Only a budget/cancellation stop becomes incomplete. No partial groups escape.
     *
     * @param Closure(): array{groups: list<array<string, mixed>>, totals: array<string, mixed>|null, diagnosticFiles: list<string>} $operation
     * @return array<string, mixed>
     */
    private static function run(DuplicationWork $work, Closure $operation): array
    {
        try {
            $work->checkpoint();
            $outcome = $operation();
            $work->checkpoint();

            return self::result($work, $outcome['groups'], $outcome['totals'], null, $outcome['diagnosticFiles']);
        } catch (DuplicationLimitError $error) {
            return self::result($work, [], null, $error->exhaustion);
        }
    }

    /**
     * @param list<array<string, mixed>> $groups
     * @param array<string, mixed>|null $totals
     * @param array{phase: string, kind: string, limit: int}|null $exhaustion
     * @param list<string> $diagnosticFiles
     * @return array<string, mixed>
     */
    private static function result(
        DuplicationWork $work,
        array $groups,
        ?array $totals,
        ?array $exhaustion,
        array $diagnosticFiles = [],
    ): array {
        return [
            'diagnosticFiles' => $diagnosticFiles,
            'groups' => $groups,
            'totals' => $totals,
            'exhaustion' => $exhaustion,
            'tokenCount' => $work->inputTokens,
            'work' => [
                'total' => $work->total,
                'phases' => $work->counts,
                'peakCells' => $work->peakCells,
                'groups' => $work->groups,
                'occurrences' => $work->occurrences,
            ],
        ];
    }
}
