<?php

declare(strict_types=1);

namespace Trellis\Syntax;

/**
 * Port of the `ParsedSource` interface of src/syntax/parse.ts: the result of
 * parsing one file — the shared tree plus located diagnostics. Upstream's
 * `scriptKind` (TS vs TSX) has no PHP peer.
 */
final readonly class ParsedSource
{
    /**
     * @param list<array{path: string, range: array{start: array{line: int, column: int}, end: array{line: int, column: int}}, code: string, message: string}> $diagnostics
     */
    public function __construct(
        public SourceFile $sourceFile,
        public array $diagnostics,
    ) {}
}
