<?php

declare(strict_types=1);

namespace Trellis\Syntax;

/**
 * Port of src/syntax/types.ts (SPEC §4 `syntax/`, §13 "one shared parse layer").
 *
 * Shared syntax-layer contract. The syntax layer parses every classified PHP
 * file **once per audit** (nikic/php-parser) and exposes the resulting facts
 * — the parsed {@see SourceFile} (AST after `NameResolver`, token list, line
 * map), the function inventory ({@see FunctionFacts}), source-line counts,
 * declared namespaces/symbols and located parse diagnostics — to every metric
 * analyzer (complexity, duplication, dependency cycles). It embeds **no
 * scoring**: everything here is a raw, reproducible fact about the source.
 *
 * Documented rules (binding on all consumers):
 *
 * - **Positions** are 1-based `['line' => int, 'column' => int]` arrays. The
 *   line map follows PHP's own lexer (`\n`, `\r\n` and a lone `\r` each end a
 *   line), so lines always agree with `Token::$line` and node `startLine`;
 *   columns count UTF-16 code units from the line start, exactly as upstream
 *   (a TypeScript string offset), so a {@see FunctionFacts::$range} is
 *   directly usable as a contract `Finding.range` (§6.2).
 * - **Ownership**: every {@see FileSyntax} carries the discovery layer's
 *   `packagePath` and `sourceSet`; every {@see FunctionFacts} carries the
 *   `parentIndex` of its directly enclosing function. A nested function body
 *   belongs to the nested function alone — analyzers measuring a parent walk
 *   it with {@see Functions::walkOwnNodes()}, which treats nested functions as
 *   opaque leaves, so nested branches can never leak into parent totals
 *   (SPEC §5.1).
 * - **Bodiless signatures**: a function-like node without a body (abstract
 *   methods, bodiless property hooks) is **not** an inventory entry. It is
 *   counted once in {@see FileSyntax::$signatureCount}, and an implementation
 *   with the same name in the same child list records the count in
 *   {@see FunctionFacts::$overloadSignatures} (PHP has no overloads, so this
 *   is `0` for valid code). Interface methods are types, not implementations:
 *   ignored entirely, like upstream's interface members.
 *
 * Shapes used across the layer (plain arrays, upstream key order):
 * - `Range`           `['start' => Position, 'end' => Position]`
 * - `ParseDiagnostic` `['path' => string, 'range' => Range, 'code' => string, 'message' => string]`
 *   (`code` is `parse-error` for a php-parser error, `read-error` when the
 *   file could not be read; a diagnostic without a span points at its line,
 *   column 1 — or 1:1 without a line)
 * - `LineCounts`      `['total' => int, 'code' => int, 'commentOnly' => int, 'blank' => int]`
 */
final class Types
{
    /** The function-like node kinds the inventory recognizes (SPEC §5.1). */
    public const FUNCTION_KINDS = [
        'function-declaration',
        'function-expression',
        'arrow-function',
        'method',
        'constructor',
        'get-accessor',
        'set-accessor',
    ];

    /** Diagnostic code of a php-parser syntax error (peer of upstream's `TS<n>`). */
    public const PARSE_ERROR_CODE = 'parse-error';

    /** Diagnostic code of an unreadable file. */
    public const READ_ERROR_CODE = 'read-error';
}
