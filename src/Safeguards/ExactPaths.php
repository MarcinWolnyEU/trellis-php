<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use WeakMap;

/**
 * Whether a repository path names a file by its exact name (no upstream file; the Pest arch entry of {@see ToolCatalog}).
 *
 * A CI service checks the repository out of git onto a file system where `tests/archtest.php` is not `tests/ArchTest.php`
 * and `Tests/` is not `tests/`; Windows and macOS find either. {@see self::isFile()} asks every part of the path to be a
 * name its directory lists, byte for byte ({@see CiFiles::exact()}, which round 25 added for the CI files), so a path reads
 * the same on every system. The listings are made once per context and dropped with it.
 */
final class ExactPaths
{
    /** @var WeakMap<SafeguardContext, CiFiles>|null the directory listings of each context */
    private static ?WeakMap $listings = null;

    /** True when `$rel` is an existing file below the root whose every part is the name on disk. */
    public static function isFile(SafeguardContext $ctx, string $rel): bool
    {
        return $ctx->fileExists($rel) && self::exact($ctx, $rel);
    }

    /** True when `$rel` is an existing directory below the root whose every part is the name on disk. */
    public static function isDirectory(SafeguardContext $ctx, string $rel): bool
    {
        return $ctx->pathExists($rel) && !$ctx->fileExists($rel) && self::exact($ctx, $rel);
    }

    /**
     * True when `$rel` is there by its name on disk, whatever it is: a link that resolves nowhere or outside the root is
     * there too (it is refused as such, never taken for an absent file).
     */
    public static function listed(SafeguardContext $ctx, string $rel): bool
    {
        return ($ctx->pathExists($rel) || $ctx->escapes($rel)) && self::exact($ctx, $rel);
    }

    private static function exact(SafeguardContext $ctx, string $rel): bool
    {
        self::$listings ??= new WeakMap();

        return (self::$listings[$ctx] ??= new CiFiles())->exact($ctx->root, $rel);
    }
}
