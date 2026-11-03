<?php

declare(strict_types=1);

namespace Trellis\Discovery;

use JsonException;
use RuntimeException;
use Trellis\Support\BoundedRead;
use Trellis\Support\Containment;
use Trellis\Support\Json;
use Trellis\Support\Path;

/**
 * Port of src/discovery/inventory.ts (SPEC §3.1; conventions §6.1).
 *
 * PHP source discovery → classified workspace inventory.
 *
 * One deterministic filesystem walk over the audited root produces:
 * - the **packages** (ownership from `composer.json` manifests; workspace
 *   declarations are the root manifest's Composer `repositories` of type
 *   `path` — the peer of npm/pnpm `workspaces`),
 * - every PHP file classified into exactly one source set
 *   (production/test/generated/vendored/declaration-only), owned by its
 *   nearest ancestor package so nested packages are never double-counted
 *   (a `composer.json` inside a vendored `third_party/` directory is never a
 *   package),
 * - the **excluded** scope (build outputs `dist`/`build`/`out`/`coverage`,
 *   config `source.exclude` globs, and directories and PHP files whose name
 *   no report can show: not valid UTF-8, a backslash, or a drive-letter
 *   prefix — `unrepresentable-name`) — counted, never scored,
 * - the **unsupported** scope (non-PHP source files and whole non-PHP
 *   packages, §3.3) — reported as coverage, never as cleanliness,
 * - the **ignored** scope (dependency dirs, dot dirs, symlinked dirs) —
 *   surfaced by path, never descended into. Composer's install dir is the
 *   peer of `node_modules`: every `vendor/` directory and each discovered
 *   manifest's `config.vendor-dir` is ignored as `dependency-dir` and never
 *   read — except where that would hide a package's own sources (see
 *   {@see DependencyDirs}).
 *
 * Guarantees: no package installation, no repository script execution, no
 * network access, no Git requirement — the walk sees uncommitted files and
 * non-Git trees identically. Directory symlinks are never followed (no
 * cycles, no double-counting); symlinked files are followed. All output
 * collections are sorted, so the inventory is stable across filesystem
 * enumeration order.
 *
 * @phpstan-type WalkState array{root: string, phpFiles: list<string>, excluded: list<array{path: string, reason: string}>, unsupportedByExt: array<string, int>, ignored: list<array{path: string, reason: string}>, manifestDirs: list<string>, dependencyDirs: array<string, true>, autoloadDirs: array<string, true>}
 */
final class Inventory
{
    /**
     * Build-output dirs whose PHP content is counted as `excluded` coverage —
     * compiled artifacts are not source debt, but they are reported, not hidden.
     */
    private const BUILD_OUTPUT_DIRS = ['dist', 'build', 'out', 'coverage'];

    /**
     * Dot directories that hold PHP source rather than tool state: PhpStorm's
     * `.phpstorm.meta.php/` directory form is classified `declaration-only`
     * (conventions §6.1), so the walk descends into it.
     */
    private const SOURCE_DOT_DIRS = ['.phpstorm.meta.php'];

    private const MANIFEST = 'composer.json';

    private const VENDORED_DIRS = ['third_party'];

    /**
     * Discover the workspace's PHP files and classify each into exactly one
     * source set (SPEC §3.1). See the class docblock for guarantees. Throws
     * `RuntimeException` (an operational error) when a directory cannot be
     * read — the same failure upstream's `readdir` raises.
     *
     * @param array{source?: array{exclude?: list<string>, classify?: array<string, string>}} $opts
     *        audit-config source overrides (§6.5); documented defaults when omitted
     */
    public static function discoverSourceInventory(string $root, array $opts = []): SourceInventory
    {
        $absRoot = Path::resolve($root);
        $exclude = $opts['source']['exclude'] ?? [];

        $state = [
            'root' => $absRoot,
            'phpFiles' => [],
            'excluded' => [],
            'unsupportedByExt' => [],
            'ignored' => [],
            'manifestDirs' => [],
            'dependencyDirs' => [],
            'autoloadDirs' => [],
        ];
        self::walk($absRoot, '', false, $exclude, $state);

        $manifestDirs = array_values(array_unique($state['manifestDirs']));
        usort($manifestDirs, strcmp(...));
        $packages = self::packagesOf($absRoot, $manifestDirs);
        $files = self::classifyFiles($state, $manifestDirs, $opts['source'] ?? null);
        $unsupportedPackages = self::unsupportedPackages($packages, $files);

        $byExtension = $state['unsupportedByExt'];
        ksort($byExtension, SORT_STRING);

        return new SourceInventory(
            root: $absRoot,
            packages: self::sortByPath($packages),
            files: self::sortByPath($files),
            excluded: self::sortByPath($state['excluded']),
            unsupported: ['files' => array_sum($byExtension), 'byExtension' => $byExtension],
            ignored: self::sortByPath($state['ignored']),
            unsupportedPackages: $unsupportedPackages,
        );
    }

    /**
     * Project an inventory onto the §6.4 `sourceCoverage` contract shape:
     * per-scope file counts. `sloc` is left to the measurement layer; only
     * scopes with a non-zero count are populated beyond the always-present
     * `production` and `test`. Key order follows the contract schema.
     *
     * @return array<string, array{files: int, note?: string}>
     */
    public static function toSourceCoverage(SourceInventory $inventory): array
    {
        $counts = [];
        foreach ($inventory->files as $file) {
            $counts[$file['sourceSet']] = ($counts[$file['sourceSet']] ?? 0) + 1;
        }
        $coverage = [
            'production' => ['files' => $counts['production'] ?? 0],
            'test' => ['files' => $counts['test'] ?? 0],
        ];
        foreach (['generated', 'vendored', 'declaration-only'] as $set) {
            if (($counts[$set] ?? 0) > 0) {
                $coverage[$set] = ['files' => $counts[$set]];
            }
        }
        if ($inventory->excluded !== []) {
            $coverage['excluded'] = [
                'files' => count($inventory->excluded),
                'note' => 'build outputs and config-excluded paths — not analyzed',
            ];
        }
        if ($inventory->unsupported['files'] > 0) {
            $coverage['unsupported'] = [
                'files' => $inventory->unsupported['files'],
                'note' => 'non-PHP sources, not analyzed',
            ];
        }

        return $coverage;
    }

    /**
     * Parse the manifest at `$absPath`; `[]` on any read/parse failure or a
     * non-object document, and when the file resolves outside `$absRoot` (a
     * symlink out of the workspace) or is larger than
     * {@see BoundedRead::MAX_BYTES} — trellis-php hardening: no read leaves
     * the audited workspace. Public so consumers that need other manifest
     * fields read manifests with the same tolerance.
     *
     * @return array<mixed>
     */
    public static function readManifest(string $absRoot, string $absPath): array
    {
        $text = BoundedRead::file($absRoot, $absPath);
        if ($text === null) {
            return [];
        }
        try {
            $parsed = Json::decode($text);
        } catch (JsonException) {
            return [];
        }

        return is_array($parsed) ? $parsed : [];
    }

    /**
     * One package per discovered manifest dir (sorted), named by its
     * manifest and `declared` when it is the root or the root manifest's
     * path repositories name it; plus a manifest-less root package when the
     * root has no `composer.json`.
     *
     * @param list<string> $manifestDirs
     * @return list<array{path: string, name?: string, hasManifest: bool, declared: bool}>
     */
    private static function packagesOf(string $absRoot, array $manifestDirs): array
    {
        $rootManifest = self::readManifest($absRoot, $absRoot . '/' . self::MANIFEST);
        $workspaceGlobs = self::composerPathRepositoryGlobs($absRoot, $rootManifest);
        $packages = [];
        foreach ($manifestDirs as $dir) {
            $manifest = $dir === '' ? $rootManifest : self::readManifest($absRoot, $absRoot . '/' . $dir . '/' . self::MANIFEST);
            $package = ['path' => $dir === '' ? '.' : $dir];
            if (is_string($manifest['name'] ?? null)) {
                $package['name'] = $manifest['name'];
            }
            $package['hasManifest'] = true;
            $package['declared'] = $dir === '' || self::isDeclared($workspaceGlobs, $dir);
            $packages[] = $package;
        }
        if (!in_array('', $manifestDirs, true)) {
            $packages[] = ['path' => '.', 'hasManifest' => false, 'declared' => false];
        }

        return $packages;
    }

    /**
     * Classify every walked PHP file under its owning package; framework
     * runtime output is moved to the `excluded` scope instead (counted,
     * never parsed).
     *
     * @param WalkState $state
     * @param list<string> $manifestDirs
     * @param array{exclude?: list<string>, classify?: array<string, string>}|null $sourceConfig
     * @return list<array{path: string, sourceSet: string, packagePath: string, rule: string}>
     */
    private static function classifyFiles(array &$state, array $manifestDirs, ?array $sourceConfig): array
    {
        $files = [];
        foreach ($state['phpFiles'] as $rel) {
            $owner = self::ownerOf($rel, $manifestDirs);
            if (Classify::isFrameworkRuntime($rel, $owner)) {
                $state['excluded'][] = ['path' => $rel, 'reason' => 'build-output'];

                continue;
            }
            $classification = Classify::classifyPhpFile($rel, $sourceConfig, $owner);
            $files[] = [
                'path' => $rel,
                'sourceSet' => $classification['sourceSet'],
                'packagePath' => $owner,
                'rule' => $classification['rule'],
            ];
        }

        return $files;
    }

    /**
     * Paths of the manifest packages that own no PHP file (whole non-PHP
     * packages, §3.3), sorted.
     *
     * @param list<array{path: string, hasManifest: bool}> $packages
     * @param list<array{packagePath: string}> $files
     * @return list<string>
     */
    private static function unsupportedPackages(array $packages, array $files): array
    {
        $owned = [];
        foreach ($files as $file) {
            $owned[$file['packagePath']] = true;
        }
        $unsupported = [];
        foreach ($packages as $package) {
            if ($package['hasManifest'] && !isset($owned[$package['path']])) {
                $unsupported[] = $package['path'];
            }
        }
        usort($unsupported, strcmp(...));

        return $unsupported;
    }

    /**
     * Recursive walk; never follows directory symlinks, never scans ignored dirs.
     *
     * @param list<string> $exclude
     * @param WalkState $state
     */
    private static function walk(string $absDir, string $relDir, bool $inBuildOutput, array $exclude, array &$state): void
    {
        $names = self::sortedEntryNames($absDir);
        // A manifest's custom install dir must be known before its sibling
        // directories are visited (sorted order may reach them first).
        if (in_array(self::MANIFEST, $names, true) && !self::isVendoredDir($relDir)) {
            $manifest = self::readManifest($state['root'], $absDir . '/' . self::MANIFEST);
            $autoloadDirs = DependencyDirs::autoloadDirsOf($manifest, $relDir);
            foreach ($autoloadDirs as $dir) {
                $state['autoloadDirs'][$dir] = true;
            }
            $vendorDir = DependencyDirs::vendorDirOf($manifest, $state['root'], $absDir, $relDir, $autoloadDirs);
            if ($vendorDir !== null) {
                $state['dependencyDirs'][$vendorDir] = true;
            }
        }
        foreach ($names as $name) {
            $abs = $absDir . '/' . $name;
            $rel = $relDir === '' ? $name : $relDir . '/' . $name;
            if (!self::excludedForName($abs, $rel, $state)) {
                self::handleEntry($abs, $rel, $name, $inBuildOutput, $exclude, $state);
            }
        }
    }

    /**
     * The names in directory `$absDir` without `.` and `..`, sorted with
     * `strcmp`; throws `RuntimeException` when it cannot be read.
     *
     * @return list<string>
     */
    private static function sortedEntryNames(string $absDir): array
    {
        $names = is_dir($absDir)
            ? self::quietly(static fn(): array|false => scandir($absDir, SCANDIR_SORT_NONE))
            : false;
        if ($names === false) {
            throw new RuntimeException('cannot read directory ' . $absDir);
        }
        $names = array_values(array_filter($names, static fn(string $n): bool => $n !== '.' && $n !== '..'));
        usort($names, strcmp(...));

        return $names;
    }

    /**
     * Dispatch one representable directory entry by its type: symlinked
     * files that resolve inside the root are followed, symlinked dirs, broken
     * links and file links that resolve outside the root reported (never
     * read — trellis-php hardening: no read leaves the audited workspace),
     * dirs and files handled, a Windows junction reported.
     *
     * @param list<string> $exclude
     * @param WalkState $state
     */
    private static function handleEntry(string $abs, string $rel, string $name, bool $inBuildOutput, array $exclude, array &$state): void
    {
        if (is_link($abs)) {
            // Follow files inside the root, report (never descend or read) dirs, broken links and files outside it.
            if (is_file($abs) && Containment::inside($state['root'], $abs)) {
                self::handleFile($state, $rel, $name, $inBuildOutput, $exclude);
            } else {
                $state['ignored'][] = ['path' => $rel, 'reason' => 'symlink'];
            }
        } elseif (is_dir($abs)) {
            self::handleDirectory($abs, $rel, $name, $inBuildOutput, $exclude, $state);
        } elseif (is_file($abs)) {
            self::handleFile($state, $rel, $name, $inBuildOutput, $exclude);
        } elseif (self::quietly(static fn(): string|false => readlink($abs)) !== false) {
            // A reparse point PHP types as neither link, dir nor file
            // (a Windows junction): a directory link, never followed.
            $state['ignored'][] = ['path' => $rel, 'reason' => 'symlink'];
        }
    }

    /**
     * Whether a repo-relative path can appear in a report: valid UTF-8 (the JSON encoder refuses anything else), no
     * backslash and no drive-letter prefix (`Contract\Primitives::isRepoRelativePath()` rejects both). A path that fails is
     * never walked further, so its parent always passed and only the last name can fail.
     */
    private static function representable(string $rel): bool
    {
        return mb_check_encoding($rel, 'UTF-8') && !str_contains($rel, chr(92)) && preg_match('/^[A-Za-z]:/', $rel) !== 1;
    }

    /**
     * Record the entry as excluded (`unrepresentable-name`, shown with U+FFFD for its invalid bytes) when its name cannot appear in a
     * report and it could put a path there: a PHP source, or a directory (its content is not walked). Another entry with such a name is
     * at most counted by its extension, which is one of a fixed list.
     *
     * @param WalkState $state
     */
    private static function excludedForName(string $abs, string $rel, array &$state): bool
    {
        if (self::representable($rel) || !(Classify::isPhpSource($rel) || (is_dir($abs) && !is_link($abs)))) {
            return false;
        }
        $state['excluded'][] = ['path' => Path::scrubbed($rel), 'reason' => 'unrepresentable-name'];

        return true;
    }

    /**
     * Handle one directory entry: ignore dot/dependency dirs, descend otherwise.
     *
     * @param list<string> $exclude
     * @param WalkState $state
     */
    private static function handleDirectory(
        string $abs,
        string $rel,
        string $name,
        bool $inBuildOutput,
        array $exclude,
        array &$state,
    ): void {
        if (str_starts_with($name, '.') && !in_array($name, self::SOURCE_DOT_DIRS, true)) {
            $state['ignored'][] = ['path' => $rel, 'reason' => 'dot-dir'];

            return;
        }
        if (DependencyDirs::isDependencyDir($abs, $rel, $name, $state['dependencyDirs'], $state['autoloadDirs'])) {
            $state['ignored'][] = ['path' => $rel, 'reason' => 'dependency-dir'];

            return;
        }
        self::walk($abs, $rel, $inBuildOutput || in_array($name, self::BUILD_OUTPUT_DIRS, true), $exclude, $state);
    }

    /**
     * Record one file entry encountered during the walk.
     *
     * @param WalkState $state
     * @param list<string> $exclude
     */
    private static function handleFile(array &$state, string $rel, string $name, bool $inBuildOutput, array $exclude): void
    {
        if ($name === self::MANIFEST) {
            $dir = $rel === $name ? '' : substr($rel, 0, -(strlen($name) + 1));
            if (!self::isVendoredDir($dir)) {
                $state['manifestDirs'][] = $dir;
            }

            return;
        }
        if (Classify::isPhpSource($rel)) {
            self::recordPhpFile($state, $rel, $inBuildOutput, $exclude);

            return;
        }
        if (!$inBuildOutput && !Glob::matchAnyGlob($exclude, $rel) && Classify::isUnsupportedSource($rel)) {
            $ext = (string) Classify::unsupportedExtension($rel);
            $state['unsupportedByExt'][$ext] = ($state['unsupportedByExt'][$ext] ?? 0) + 1;
        }
    }

    /**
     * Record a PHP source: excluded as build output or by a config glob,
     * otherwise kept for classification.
     *
     * @param WalkState $state
     * @param list<string> $exclude
     */
    private static function recordPhpFile(array &$state, string $rel, bool $inBuildOutput, array $exclude): void
    {
        if ($inBuildOutput) {
            $state['excluded'][] = ['path' => $rel, 'reason' => 'build-output'];
        } elseif (Glob::matchAnyGlob($exclude, $rel)) {
            $state['excluded'][] = ['path' => $rel, 'reason' => 'config-exclude'];
        } else {
            $state['phpFiles'][] = $rel;
        }
    }

    /**
     * Run a filesystem call with PHP warnings swallowed — failure is reported
     * through its `false` return, never as an emitted warning.
     *
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private static function quietly(callable $call): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }

    /** True when repo-relative `$dir` lies inside a vendored directory (its manifest is not a package). */
    private static function isVendoredDir(string $dir): bool
    {
        if ($dir === '') {
            return false;
        }
        foreach (explode('/', $dir) as $segment) {
            if (in_array($segment, self::VENDORED_DIRS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Workspace globs declared by the root manifest: the `url` of every
     * Composer repository of type `path` (list or keyed-object form),
     * normalized to a repo-relative POSIX glob. URLs outside the root are
     * dropped — they cannot name a package of this workspace.
     *
     * @param array<mixed> $rootManifest
     * @return list<string>
     */
    private static function composerPathRepositoryGlobs(string $absRoot, array $rootManifest): array
    {
        $repositories = $rootManifest['repositories'] ?? null;
        if (!is_array($repositories)) {
            return [];
        }
        $globs = [];
        foreach ($repositories as $repository) {
            $glob = self::pathRepositoryGlob($absRoot, $repository);
            if ($glob !== null) {
                $globs[] = $glob;
            }
        }

        return $globs;
    }

    /**
     * The repo-relative POSIX glob of one `type: path` repository's `url`,
     * or null for any other entry and for a URL outside the root.
     */
    private static function pathRepositoryGlob(string $absRoot, mixed $repository): ?string
    {
        if (!is_array($repository) || ($repository['type'] ?? null) !== 'path' || !is_string($repository['url'] ?? null)) {
            return null;
        }
        $url = Path::toPosix($repository['url']);
        if (Path::isAbsolute($url)) {
            if (!Path::isWithin($absRoot, $url)) {
                return null;
            }
            $url = Path::relative($absRoot, $url);
        }
        $glob = Path::normalize($url);

        return $glob === '..' || str_starts_with($glob, '../') ? null : $glob;
    }

    /**
     * True when workspace `$globs` (with `!` negation) declare the package at repo-relative `$dir`.
     *
     * @param list<string> $globs
     */
    private static function isDeclared(array $globs, string $dir): bool
    {
        $positive = [];
        $negative = [];
        foreach ($globs as $glob) {
            if (str_starts_with($glob, '!')) {
                $negative[] = substr($glob, 1);
            } else {
                $positive[] = $glob;
            }
        }

        return Glob::matchAnyGlob($positive, $dir) && !Glob::matchAnyGlob($negative, $dir);
    }

    /**
     * Nearest ancestor manifest dir owns `$relPath`; the root (`.`) owns what nothing else does.
     *
     * @param list<string> $manifestDirs
     */
    private static function ownerOf(string $relPath, array $manifestDirs): string
    {
        $owner = '.';
        $depth = 0;
        foreach ($manifestDirs as $dir) {
            if ($dir !== '' && str_starts_with($relPath, $dir . '/')) {
                $dirDepth = count(explode('/', $dir));
                if ($dirDepth > $depth) {
                    $owner = $dir;
                    $depth = $dirDepth;
                }
            }
        }

        return $owner;
    }

    /**
     * Sort entries by `path`: `.` (root) first, then by code-unit order.
     *
     * @template T of array{path: string}
     * @param list<T> $entries
     * @return list<T>
     */
    private static function sortByPath(array $entries): array
    {
        usort($entries, static function (array $a, array $b): int {
            if ($a['path'] === '.') {
                return $b['path'] === '.' ? 0 : -1;
            }
            if ($b['path'] === '.') {
                return 1;
            }

            return strcmp($a['path'], $b['path']) <=> 0;
        });

        return $entries;
    }
}
