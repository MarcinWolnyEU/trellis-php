<?php

declare(strict_types=1);

namespace Trellis\Metrics;

use Trellis\Syntax\FileSyntax;
use Trellis\Syntax\Sloc;

/**
 * Port of src/metrics/duplication-account.ts — bounded code-line union using
 * the shared, unchanged line classification.
 *
 * Groups member line intervals by file, sorts them, and counts each covered
 * **code-classified** line once ({@see Sloc::classifyLines()}); it never sums
 * spans, and comments/blanks inside a match are excluded.
 */
final class DuplicationAccount
{
    /**
     * @param list<FileSyntax> $files
     * @param list<array{id: string, tokenCount: int, members: list<array{path: string, range: array{start: array{line: int}, end: array{line: int}}}>}> $groups
     * @return array{codeLines: int, duplicatedLines: int, density: int|float|null}
     */
    public static function accountCandidateLines(array $files, array $groups, DuplicationWork $work): array
    {
        $work->enter('finalization');
        $paths = self::intervalsByPath($groups, $work);
        $codeLines = 0;
        $duplicatedLines = 0;
        foreach ($files as $file) {
            $work->charge();
            $codeLines += $file->lines['code'];
            if (isset($paths[$file->path])) {
                $duplicatedLines += self::coveredLines($file, $paths[$file->path], $work);
            }
        }
        $work->checkpoint();

        return [
            'codeLines' => $codeLines,
            'duplicatedLines' => $duplicatedLines,
            'density' => $codeLines === 0 ? null : $duplicatedLines / $codeLines,
        ];
    }

    /**
     * @param list<array{members: list<array{path: string, range: array{start: array{line: int}, end: array{line: int}}}>}> $groups
     * @return array<string, list<array{0: int, 1: int}>>
     */
    private static function intervalsByPath(array $groups, DuplicationWork $work): array
    {
        $paths = [];
        foreach ($groups as $group) {
            $work->charge();
            foreach ($group['members'] as $member) {
                $work->retainOccurrence();
                $paths[$member['path']][] = [$member['range']['start']['line'], $member['range']['end']['line']];
            }
        }

        return $paths;
    }

    /** @param list<array{0: int, 1: int}> $intervals */
    private static function coveredLines(FileSyntax $file, array $intervals, DuplicationWork $work): int
    {
        usort($intervals, static function (array $a, array $b) use ($work): int {
            $work->charge();

            return ($a[0] <=> $b[0]) ?: ($b[1] <=> $a[1]);
        });
        $syntaxWork = $work->syntaxWork();
        $kinds = Sloc::classifyLines($file->sourceFile, $syntaxWork);
        $syntaxWork->settle();
        $lineCount = count($kinds);
        $last = 0;
        $count = 0;
        foreach ($intervals as [$start, $end]) {
            $work->charge();
            $end = min($end, $lineCount);
            $from = max($last + 1, $start);
            if ($end >= $from) {
                $work->charge($end - $from + 1);
            }
            for ($line = $from; $line <= $end; $line++) {
                if ($kinds[$line - 1] === Sloc::CODE) {
                    $count++;
                }
            }
            $last = max($last, $end);
        }
        $work->release($lineCount);

        return $count;
    }
}
