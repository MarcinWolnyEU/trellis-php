<?php

declare(strict_types=1);

namespace Trellis\Syntax;

/**
 * Port of the `SyntaxInventory` interface of src/syntax/types.ts (SPEC §4).
 *
 * The shared syntax and function inventory for one audit. Built once from a
 * discovery `SourceInventory`, then reused by every metric — building it is
 * the only parsing an audit performs.
 */
final readonly class SyntaxInventory
{
    /**
     * @param string $root absolute audited root
     * @param string $compilerVersion parser identity that produced these facts — `<php-parser>+php<target>`
     *        (e.g. `5.9.0+php8.3`), recorded where upstream records `ts.version`
     * @param string $parserVersion installed `nikic/php-parser` version
     * @param string $phpVersion PHP version (`major.minor`) the parser targets
     * @param list<FileSyntax> $files parsed files in the discovery inventory's (sorted) order
     * @param int $functionCount total inventoried functions across all files
     * @param list<array{path: string, range: array{start: array{line: int, column: int}, end: array{line: int, column: int}}, code: string, message: string}> $diagnostics
     *        every parse diagnostic, sorted by path then line then column
     * @param 'complete'|'incomplete' $completeness `incomplete` when any file produced diagnostics (SPEC §3.3)
     */
    public function __construct(
        public string $root,
        public string $compilerVersion,
        public string $parserVersion,
        public string $phpVersion,
        public array $files,
        public int $functionCount,
        public array $diagnostics,
        public string $completeness,
    ) {}
}
