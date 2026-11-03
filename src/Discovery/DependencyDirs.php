<?php

declare(strict_types=1);

namespace Trellis\Discovery;

use Trellis\Support\Path;

/**
 * Part of the port of src/discovery/inventory.ts (SPEC §3.1): which
 * directories the inventory walk skips as installed dependencies — the
 * `node_modules` peer. Split out of {@see Inventory} with the trellis-php
 * hardening that keeps a workspace's `composer.json` from hiding its own
 * sources (no upstream peer for those rules).
 *
 * The manifest is workspace content that a trusted `--config` cannot
 * override, so a pull request must not be able to turn source into a
 * "dependency" with one line. A declared `config.vendor-dir` is honoured
 * only when it lies strictly below its manifest's dir, holds a Composer
 * install (`autoload.php`; a fresh checkout has nothing installed there, so
 * fresh and installed checkouts audit identically) and neither is nor
 * contains a path the manifest autoloads from. A directory named `vendor`
 * that is or lies inside such an autoload path is source unless it holds a
 * Composer install.
 */
final class DependencyDirs
{
    /**
     * Dependency/install dir names (install-state dependent, not the repo's
     * source): `node_modules` and Composer's default install dir `vendor`.
     */
    private const NAMES = ['node_modules', 'vendor'];

    /** Composer writes this file into every vendor dir it installs. */
    private const INSTALL_MARKER = 'autoload.php';

    /** The autoload sections and kinds whose paths are a package's own sources. */
    private const AUTOLOAD_SECTIONS = ['autoload', 'autoload-dev'];

    private const AUTOLOAD_KINDS = ['psr-4', 'psr-0', 'classmap', 'files'];

    /**
     * Whether directory `$rel` (named `$name`, at `$abs`) is a dependency dir
     * the walk never enters: a declared vendor dir in `$declared`, any
     * `node_modules`, or a `vendor` dir that holds a Composer install or lies
     * outside every path in `$autoloadDirs`.
     *
     * @param array<string, true> $declared
     * @param array<string, true> $autoloadDirs
     */
    public static function isDependencyDir(string $abs, string $rel, string $name, array $declared, array $autoloadDirs): bool
    {
        if (isset($declared[$rel]) || $name === 'node_modules') {
            return true;
        }
        if (!in_array($name, self::NAMES, true)) {
            return false;
        }

        return self::holdsComposerInstall($abs) || !self::insideAny($rel, array_keys($autoloadDirs));
    }

    /**
     * The repo-relative install dir `$manifest` (in `$absDir`, repo-relative
     * `$relDir`) declares and that the walk honours, or `null`: see the class
     * docblock for when a declared dir is refused.
     *
     * @param array<mixed> $manifest
     * @param list<string> $autoloadDirs the manifest's {@see self::autoloadDirsOf()}
     */
    public static function vendorDirOf(array $manifest, string $absRoot, string $absDir, string $relDir, array $autoloadDirs): ?string
    {
        $resolved = self::declaredVendorDir($manifest, $absDir, $relDir);
        if ($resolved === null || !self::strictlyBelow($resolved, $relDir) || !self::holdsComposerInstall($absRoot . '/' . $resolved)) {
            return null;
        }

        return self::coversAny($resolved, $autoloadDirs) ? null : $resolved;
    }

    /**
     * The repo-relative paths `$manifest` in repo-relative `$relDir` autoloads
     * from — every `psr-4`, `psr-0`, `classmap` and `files` entry of
     * `autoload` and `autoload-dev` — normalized; entries that name the
     * manifest's own dir, leave it, are absolute or hold a wildcard are skipped.
     *
     * @param array<mixed> $manifest
     * @return list<string>
     */
    public static function autoloadDirsOf(array $manifest, string $relDir): array
    {
        $dirs = [];
        foreach (self::autoloadEntries($manifest) as $path) {
            if ($path === '' || str_contains($path, '*') || Path::isAbsolute(Path::toPosix($path))) {
                continue;
            }
            $resolved = Path::normalize(($relDir === '' ? '' : $relDir . '/') . Path::toPosix($path));
            if (self::strictlyBelow($resolved, $relDir)) {
                $dirs[] = $resolved;
            }
        }

        return $dirs;
    }

    /**
     * Every string path in the autoload sections of `$manifest`, in document order.
     *
     * @param array<mixed> $manifest
     * @return list<string>
     */
    private static function autoloadEntries(array $manifest): array
    {
        $paths = [];
        foreach (self::AUTOLOAD_SECTIONS as $section) {
            $autoload = $manifest[$section] ?? null;
            foreach (self::AUTOLOAD_KINDS as $kind) {
                $entries = is_array($autoload) ? ($autoload[$kind] ?? null) : null;
                if (is_array($entries)) {
                    array_walk_recursive($entries, static function (mixed $path) use (&$paths): void {
                        if (is_string($path)) {
                            $paths[] = $path;
                        }
                    });
                }
            }
        }

        return $paths;
    }

    /**
     * The normalized repo-relative `config.vendor-dir` of `$manifest` (relative
     * to that manifest, or absolute inside the audited tree), unchecked; `null`
     * when absent, blank, the manifest dir itself or on another drive.
     *
     * @param array<mixed> $manifest
     */
    private static function declaredVendorDir(array $manifest, string $absDir, string $relDir): ?string
    {
        $config = $manifest['config'] ?? null;
        $vendorDir = is_array($config) ? ($config['vendor-dir'] ?? null) : null;
        if (!is_string($vendorDir) || trim($vendorDir) === '') {
            return null;
        }
        $vendorDir = self::relativeToManifest($absDir, Path::toPosix($vendorDir));

        return $vendorDir === null ? null : Path::normalize(($relDir === '' ? '' : $relDir . '/') . $vendorDir);
    }

    /**
     * A POSIX `config.vendor-dir` relative to the manifest's dir `$absDir`:
     * a relative one as is, an absolute one made relative; null when it is
     * the manifest dir itself or on another drive.
     */
    private static function relativeToManifest(string $absDir, string $vendorDir): ?string
    {
        if (!Path::isAbsolute($vendorDir)) {
            return $vendorDir;
        }
        $relative = Path::relative($absDir, $vendorDir);

        return $relative === '' || Path::isAbsolute($relative) ? null : $relative; // the manifest dir itself, or another drive
    }

    /** Whether normalized repo-relative `$path` lies strictly below repo-relative dir `$dir` (`''` is the root). */
    private static function strictlyBelow(string $path, string $dir): bool
    {
        if ($path === '.' || $path === '..' || str_starts_with($path, '../')) {
            return false;
        }

        return $dir === '' || str_starts_with($path, $dir . '/');
    }

    /**
     * Whether repo-relative `$rel` is one of `$dirs` or lies below one.
     *
     * @param list<string> $dirs
     */
    private static function insideAny(string $rel, array $dirs): bool
    {
        foreach ($dirs as $dir) {
            if ($rel === $dir || str_starts_with($rel, $dir . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether repo-relative dir `$dir` is one of `$paths` or contains one.
     *
     * @param list<string> $paths
     */
    private static function coversAny(string $dir, array $paths): bool
    {
        foreach ($paths as $path) {
            if (self::insideAny($path, [$dir])) {
                return true;
            }
        }

        return false;
    }

    /** Whether directory `$absDir` holds a Composer install. */
    private static function holdsComposerInstall(string $absDir): bool
    {
        return is_file($absDir . '/' . self::INSTALL_MARKER);
    }
}
