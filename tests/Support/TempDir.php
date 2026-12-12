<?php

declare(strict_types=1);

namespace Trellis\Tests\Support;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Trellis\Support\Path;

/**
 * Real temporary directories for tests (upstream rule: no fs mocks).
 *
 * Usage:
 *   $dir = TempDir::create();               // absolute POSIX path
 *   TempDir::write($dir, ['src/a.php' => '<?php ...', 'composer.json' => '{}']);
 *   TempDir::remove($dir);                  // in afterEach / finally
 */
final class TempDir
{
    /** @var ?bool */
    private static $holdsInvalidUtf8Names = null;

    public static function create(string $prefix = 'trellis-test-'): string
    {
        $base = Path::toPosix(sys_get_temp_dir());
        do {
            $dir = $base . '/' . $prefix . bin2hex(random_bytes(6));
        } while (file_exists($dir));
        mkdir($dir, 0777, true);

        return Path::toPosix((string) realpath($dir));
    }

    /**
     * Write a tree of files below `$root`, creating parent directories.
     *
     * @param array<string, string> $files repo-relative path => contents
     */
    public static function write(string $root, array $files): void
    {
        foreach ($files as $relative => $contents) {
            $target = $root . '/' . $relative;
            $dir = dirname($target);
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }
            file_put_contents($target, $contents);
        }
    }

    /**
     * Whether the file system of the temp dir can hold a name with a byte that is not UTF-8, probed once by creating such a
     * file and reading the listing back: ext4 yes; APFS and NTFS no (they store names as UTF-8 and refuse the byte).
     */
    public static function holdsInvalidUtf8Names(): bool
    {
        if (self::$holdsInvalidUtf8Names === null) {
            $dir = self::create('trellis-utf8-probe-');
            try {
                $name = "a\xffb";
                self::$holdsInvalidUtf8Names = @file_put_contents($dir . '/' . $name, 'x') !== false
                    && in_array($name, scandir($dir) ?: [], true);
            } finally {
                self::remove($dir);
            }
        }

        return self::$holdsInvalidUtf8Names;
    }

    public static function remove(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $path = $item->getPathname();
            if ($item->isDir() && !$item->isLink()) {
                @chmod($path, 0777);
                rmdir($path);
            } else {
                if (!$item->isLink()) {
                    @chmod($path, 0666); // a dangling link has nothing to chmod
                }
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
