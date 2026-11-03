<?php

declare(strict_types=1);

namespace Trellis\Tests\Audit\Fixtures;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Trellis\Support\Path;

/**
 * Zero-footprint snapshots of a directory tree (upstream's local `tree()` of
 * `audit.test.ts` and `snapshot()` of `offline.test.ts`).
 */
final class Snapshot
{
    /**
     * Recursive, sorted, root-relative listing of every entry (files and
     * directories).
     *
     * @return list<string>
     */
    public static function tree(string $dir): array
    {
        $paths = [];
        foreach (self::iterate($dir) as $relative => $info) {
            $paths[] = $relative;
        }
        sort($paths, SORT_STRING);

        return $paths;
    }

    /**
     * Every file with its exact bytes (base64), keyed by root-relative path,
     * sorted — so overwrites are detected as well as newly created files.
     *
     * @return array<string, string>
     */
    public static function files(string $dir): array
    {
        $files = [];
        foreach (self::iterate($dir) as $relative => $info) {
            if ($info->isFile()) {
                $files[$relative] = base64_encode((string) file_get_contents($info->getPathname()));
            }
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    /** @return iterable<string, SplFileInfo> */
    private static function iterate(string $dir): iterable
    {
        $root = rtrim(Path::toPosix($dir), '/');
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($items as $info) {
            /** @var SplFileInfo $info */
            yield substr(Path::toPosix($info->getPathname()), strlen($root) + 1) => $info;
        }
    }
}
