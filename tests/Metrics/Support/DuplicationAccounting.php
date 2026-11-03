<?php

declare(strict_types=1);

namespace Trellis\Tests\Metrics\Support;

use Trellis\Metrics\Duplication;
use Trellis\Syntax\FileSyntax;
use Trellis\Syntax\Sloc;

/**
 * Port of src/metrics/tests/duplication-accounting.ts — the test-only
 * line-union oracle, independent of the production interval accounting: it
 * visits every code line and asks whether any oracle member covers it.
 */
final class DuplicationAccounting
{
    /**
     * @param list<FileSyntax> $files
     * @return array{groups: list<array<string, mixed>>, codeLines: int, duplicatedLines: int, density: int|float|null, tokenCount: int}
     */
    public static function referenceScope(array $files): array
    {
        $streams = array_map(Duplication::collectTokenStream(...), $files);
        $groups = DuplicationOracle::referenceDetection($streams)['groups'];
        $codeLines = 0;
        $duplicatedLines = 0;
        foreach ($files as $file) {
            foreach (Sloc::classifyLines($file->sourceFile) as $index => $kind) {
                if ($kind !== Sloc::CODE) {
                    continue;
                }
                $codeLines++;
                $line = $index + 1;
                foreach ($groups as $group) {
                    foreach ($group['members'] as $member) {
                        if (
                            $member['path'] === $file->path
                            && $member['range']['start']['line'] <= $line
                            && $member['range']['end']['line'] >= $line
                        ) {
                            $duplicatedLines++;
                            continue 3;
                        }
                    }
                }
            }
        }
        $tokenCount = 0;
        foreach ($streams as $stream) {
            $tokenCount += count($stream->kinds);
        }

        return [
            'groups' => $groups,
            'codeLines' => $codeLines,
            'duplicatedLines' => $duplicatedLines,
            'density' => $codeLines === 0 ? null : $duplicatedLines / $codeLines,
            'tokenCount' => $tokenCount,
        ];
    }
}
