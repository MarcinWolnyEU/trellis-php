<?php

declare(strict_types=1);

namespace Trellis\Tests\Audit\Fixtures;

use Trellis\Discovery\SourceInventory;
use Trellis\Syntax\FileSyntax;
use Trellis\Syntax\Parse;
use Trellis\Syntax\Sloc;
use Trellis\Syntax\SyntaxInventory;

/**
 * Minimal inventories for the pure assembly tests — the local `fakeSource` /
 * `fakeFile` / `fakeSyntax` / `metric` / `finding` / `requiredMetrics` helpers
 * of upstream's `assemble.test.ts` and `assemble-evidence.test.ts`, shared.
 */
final class Fakes
{
    /**
     * One contract metric, complete by default.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function metric(string $id, int|float $value, array $overrides = []): array
    {
        return ['id' => $id, 'unit' => 'count', 'state' => 'complete', 'value' => $value, ...$overrides];
    }

    /**
     * One contract finding (hotspots carry an ambiguous identity, as schema
     * 1.2.0 requires).
     *
     * @return array<string, mixed>
     */
    public static function finding(string $kind, string $path, int $line = 1): array
    {
        $finding = [
            'kind' => $kind,
            'path' => $path,
            'range' => ['start' => ['line' => $line], 'end' => ['line' => $line]],
            'summary' => "{$kind} at {$path}:{$line}",
        ];
        if ($kind === 'complexity.hotspot') {
            $finding['identity'] = ['version' => '1.0.0', 'state' => 'ambiguous', 'reason' => 'anonymous'];
        }

        return $finding;
    }

    /**
     * A minimal source inventory (root package named `fixture`).
     *
     * @param list<array{path: string, sourceSet: string, packagePath: string, rule: string}> $files
     * @param list<array<string, mixed>>|null $packages
     * @param list<array{path: string, reason: string}> $excluded
     * @param array{files: int, byExtension: array<string, int>}|null $unsupported
     */
    public static function source(
        array $files = [],
        ?array $packages = null,
        array $excluded = [],
        ?array $unsupported = null,
    ): SourceInventory {
        return new SourceInventory(
            root: '/fixture',
            packages: $packages ?? [['path' => '.', 'name' => 'fixture', 'hasManifest' => true, 'declared' => true]],
            files: $files,
            excluded: $excluded,
            unsupported: $unsupported ?? ['files' => 0, 'byExtension' => []],
            ignored: [],
            unsupportedPackages: [],
        );
    }

    /** A real parse of `$code` wrapped as a {@see FileSyntax} in `$sourceSet`. */
    public static function file(string $path, string $sourceSet, string $code): FileSyntax
    {
        $parsed = Parse::parseSource($path, $code);

        return new FileSyntax(
            path: $path,
            packagePath: '.',
            sourceSet: $sourceSet,
            sourceFile: $parsed->sourceFile,
            functions: [],
            lines: Sloc::countLines($parsed->sourceFile),
            signatureCount: 0,
            diagnostics: [],
            namespaces: [],
            symbols: [],
        );
    }

    /**
     * A minimal syntax inventory over `$files`.
     *
     * @param list<FileSyntax> $files
     */
    public static function syntax(array $files): SyntaxInventory
    {
        return new SyntaxInventory(
            root: '/fixture',
            compilerVersion: 'test',
            parserVersion: 'test',
            phpVersion: 'test',
            files: $files,
            functionCount: 0,
            diagnostics: [],
            completeness: 'complete',
        );
    }

    /**
     * The seven formula-required metrics (incl. the production function
     * count), all complete and zero-debt.
     *
     * @return list<array<string, mixed>>
     */
    public static function requiredMetrics(): array
    {
        return [
            self::metric('complexity.functions.production', 0),
            self::metric('duplication.density.production', 0, ['unit' => 'ratio']),
            self::metric('duplication.groups.production', 0),
            self::metric('erosion.eroded-count.production', 0),
            self::metric('erosion.eroded-share.production', 0, ['unit' => 'ratio']),
            self::metric('import-cycle.density', 0, ['unit' => 'ratio']),
            self::metric('import-cycle.groups', 0),
        ];
    }
}
