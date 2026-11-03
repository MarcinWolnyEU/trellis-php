<?php

declare(strict_types=1);

namespace Trellis\Syntax;

/**
 * Port of the `FileSyntax` interface of src/syntax/types.ts: one parsed file —
 * the shared parse plus every derived fact. Upstream's `scriptKind` has no
 * PHP peer; `$namespaces` and `$symbols` are PHP additions for the
 * dependency graph (see {@see Declarations}).
 */
final readonly class FileSyntax
{
    /**
     * @param string $path repo-relative POSIX path
     * @param string $packagePath owning package root from discovery (`.` for the repo root)
     * @param string $sourceSet discovery source set
     * @param SourceFile $sourceFile the one shared parse of this file — reused by every analyzer
     * @param list<FunctionFacts> $functions inventoried functions in pre-order (parents precede nested children)
     * @param array{total: int, code: int, commentOnly: int, blank: int} $lines
     * @param int $signatureCount bodiless function-like signatures seen (abstract methods/hooks); never inventoried
     * @param list<array{path: string, range: array{start: array{line: int, column: int}, end: array{line: int, column: int}}, code: string, message: string}> $diagnostics
     *        located parse problems; empty when the parse was clean
     * @param list<string> $namespaces declared namespaces in source order, distinct (`''` = global code)
     * @param list<array{kind: string, name: string, range: array{start: array{line: int, column: int}, end: array{line: int, column: int}}}> $symbols
     *        declared symbols (fully qualified, no leading `\`) in source order
     */
    public function __construct(
        public string $path,
        public string $packagePath,
        public string $sourceSet,
        public SourceFile $sourceFile,
        public array $functions,
        public array $lines,
        public int $signatureCount,
        public array $diagnostics,
        public array $namespaces,
        public array $symbols,
    ) {}
}
