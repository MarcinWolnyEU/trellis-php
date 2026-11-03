<?php

declare(strict_types=1);

namespace Trellis\Syntax;

use Trellis\Discovery\SourceInventory;
use Trellis\Support\Containment;

/**
 * Port of src/syntax/inventory.ts (SPEC §4 `syntax/`, §13).
 *
 * The shared syntax and function inventory for one audit.
 * {@see self::buildSyntaxInventory()} consumes a discovery `SourceInventory`,
 * reads and parses every classified PHP file **once**, and bundles the
 * parses, function inventories, line counts, declarations and located parse
 * diagnostics into one immutable {@see SyntaxInventory}. Every metric
 * analyzer in the audit consumes this object — no analyzer re-reads or
 * re-parses a file, which is what makes parsing "reused across metrics within
 * one audit" (SPEC §13).
 *
 * Failure handling (SPEC §3.3): a file that fails to read or parses with
 * diagnostics still contributes a {@see FileSyntax} (read failures parse as
 * empty text); the problem is surfaced as a located `ParseDiagnostic` and the
 * inventory's `completeness` rolls up to `incomplete`. The parse layer never
 * throws on source content.
 */
final class Inventory
{
    /**
     * The largest PHP source parsed (4 MiB; trellis-php hardening). The largest hand-written file in the real corpus is
     * well under 1 MiB; a larger one is generated or hostile, and parsing it would cost the whole audit's memory. A
     * file over the limit is still discovered and counted, never read or parsed: it gets a `read-error` diagnostic,
     * so the inventory (and every metric over it) reports `incomplete`.
     */
    public const MAX_SOURCE_BYTES = 4_194_304;

    /** A point range at line 1, column 1 — the location for file-wide problems (read failures). */
    private const FILE_START_RANGE = ['start' => ['line' => 1, 'column' => 1], 'end' => ['line' => 1, 'column' => 1]];

    /**
     * Build the shared syntax inventory for one audit. File order follows the
     * discovery inventory (already sorted), so the result is stable across
     * filesystem enumeration order.
     */
    public static function buildSyntaxInventory(SourceInventory $source): SyntaxInventory
    {
        $files = [];
        $diagnostics = [];
        $functionCount = 0;
        foreach ($source->files as $file) {
            $syntax = self::parseClassifiedFile($source->root, $file);
            $files[] = $syntax;
            $functionCount += count($syntax->functions);
            array_push($diagnostics, ...$syntax->diagnostics);
        }
        usort($diagnostics, self::byLocation(...));

        return new SyntaxInventory(
            root: $source->root,
            compilerVersion: Parse::compilerVersion(),
            parserVersion: Parse::parserVersion(),
            phpVersion: Parse::targetPhpVersion(),
            files: $files,
            functionCount: $functionCount,
            diagnostics: $diagnostics,
            completeness: $diagnostics === [] ? 'complete' : 'incomplete',
        );
    }

    /**
     * Parse one classified file into a {@see FileSyntax}; read failures become `read-error` diagnostics.
     *
     * @param array{path: string, sourceSet: string, packagePath: string, rule: string} $file
     */
    public static function parseClassifiedFile(string $root, array $file): FileSyntax
    {
        $absolute = $root . '/' . $file['path'];
        [$text, $refusal] = self::readSource($root, $absolute);
        $parsed = Parse::parseSource($file['path'], $text ?? '');
        $collected = Functions::collectFunctions($parsed->sourceFile);
        $declarations = Declarations::collectDeclarations($parsed->sourceFile);
        $diagnostics = $parsed->diagnostics;
        if ($text === null) {
            array_unshift($diagnostics, [
                'path' => $file['path'],
                'range' => self::FILE_START_RANGE,
                'code' => Types::READ_ERROR_CODE,
                'message' => ($refusal ?? 'could not read ' . $file['path']) . '; analyzed as empty',
            ]);
        }

        return new FileSyntax(
            path: $file['path'],
            packagePath: $file['packagePath'],
            sourceSet: $file['sourceSet'],
            sourceFile: $parsed->sourceFile,
            functions: $collected['functions'],
            lines: Sloc::countLines($parsed->sourceFile),
            signatureCount: $collected['signatureCount'],
            diagnostics: $diagnostics,
            namespaces: $declarations['namespaces'],
            symbols: $declarations['symbols'],
        );
    }

    /**
     * The text of one source file, or `null` and why it was not read: it resolves outside the root (a link a
     * discovery check raced), or it is over {@see self::MAX_SOURCE_BYTES} (never parsed — the file stays counted in
     * coverage and the inventory is `incomplete`), or it cannot be read.
     *
     * @return array{?string, ?string}
     */
    private static function readSource(string $root, string $absolute): array
    {
        if (!is_file($absolute)) {
            return [null, null];
        }
        if (!Containment::inside($root, $absolute)) {
            return [null, 'not read: it resolves outside the audited workspace'];
        }
        $size = (int) @filesize($absolute);
        if ($size > self::MAX_SOURCE_BYTES) {
            return [null, "not parsed: {$size} bytes is over the " . self::MAX_SOURCE_BYTES . '-byte source limit'];
        }
        set_error_handler(static fn(): bool => true);
        try {
            $text = file_get_contents($absolute, false, null, 0, self::MAX_SOURCE_BYTES + 1);
        } finally {
            restore_error_handler();
        }
        if ($text === false) {
            return [null, null];
        }
        if (strlen($text) > self::MAX_SOURCE_BYTES) {
            return [null, 'not parsed: it is over the ' . self::MAX_SOURCE_BYTES . '-byte source limit'];
        }

        return [$text, null];
    }

    /**
     * Order diagnostics by path, then start line, then start column.
     *
     * @param array{path: string, range: array{start: array{line: int, column?: int}}} $a
     * @param array{path: string, range: array{start: array{line: int, column?: int}}} $b
     */
    private static function byLocation(array $a, array $b): int
    {
        if ($a['path'] !== $b['path']) {
            return strcmp($a['path'], $b['path']) < 0 ? -1 : 1;
        }
        if ($a['range']['start']['line'] !== $b['range']['start']['line']) {
            return $a['range']['start']['line'] <=> $b['range']['start']['line'];
        }

        return ($a['range']['start']['column'] ?? 1) <=> ($b['range']['start']['column'] ?? 1);
    }
}
