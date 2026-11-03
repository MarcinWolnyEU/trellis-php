<?php

declare(strict_types=1);

namespace Trellis\Discovery;

/**
 * Port of the `SourceInventory` interface of src/discovery/inventory.ts
 * (SPEC §3.1) — the classified workspace inventory.
 *
 * The container is a value object; every entry keeps upstream's plain array
 * shape and key order so consumers port field-for-field:
 *
 * - package  `WorkspacePackage`: `{path, name?, hasManifest, declared}`
 *   (`path` is `.` for the repo root; `name` is absent, not null, when the
 *   manifest declares none);
 * - file     `ClassifiedFile`:   `{path, sourceSet, packagePath, rule}`;
 * - excluded `ExcludedFile`:     `{path, reason: 'build-output'|'config-exclude'|'unrepresentable-name'}`;
 * - ignored  `IgnoredEntry`:     `{path, reason: 'dependency-dir'|'dot-dir'|'symlink'}`.
 */
final readonly class SourceInventory
{
    /**
     * @param string $root absolute audited root (POSIX separators)
     * @param list<array{path: string, name?: string, hasManifest: bool, declared: bool}> $packages
     *        all package boundaries, sorted by path (`.` first)
     * @param list<array{path: string, sourceSet: string, packagePath: string, rule: string}> $files
     *        every classified PHP file — each appears exactly once; sorted by path
     * @param list<array{path: string, reason: string}> $excluded PHP files in excluded scope, sorted by path
     * @param array{files: int, byExtension: array<string, int>} $unsupported
     *        unsupported (non-PHP) source surface outside excluded/ignored scopes
     * @param list<array{path: string, reason: string}> $ignored directories skipped without descending, sorted
     * @param list<string> $unsupportedPackages manifest packages owning zero PHP files (§3.3)
     */
    public function __construct(
        public string $root,
        public array $packages,
        public array $files,
        public array $excluded,
        public array $unsupported,
        public array $ignored,
        public array $unsupportedPackages,
    ) {}
}
