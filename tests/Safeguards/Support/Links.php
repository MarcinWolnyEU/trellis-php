<?php

declare(strict_types=1);

namespace Trellis\Tests\Safeguards\Support;

/**
 * Symbolic links in a temp repository, for the tests of what an inspection reads through a link. A platform that cannot make one
 * (Windows without the privilege) skips the test. No upstream peer.
 */
final class Links
{
    /** Make a symlink or skip the test when the platform does not allow it. */
    public static function orSkip(string $target, string $link): void
    {
        if (!is_dir(dirname($link))) {
            mkdir(dirname($link), 0777, true);
        }
        set_error_handler(static fn(): bool => true);
        try {
            $made = symlink($target, $link);
        } finally {
            restore_error_handler();
        }
        if (!$made) {
            test()->markTestSkipped('symlink() is unavailable on this platform');
        }
    }

    /**
     * Make a directory link: a symlink, or on Windows without the privilege a junction (`mklink /J`, which needs none).
     * Returns whether it is a junction, which the caller must `rmdir()` before removing the temp tree. Skips the test when
     * neither can be made.
     */
    public static function dirOrSkip(string $target, string $link): bool
    {
        set_error_handler(static fn(): bool => true);
        try {
            $made = symlink($target, $link);
        } finally {
            restore_error_handler();
        }
        if ($made) {
            return false;
        }
        if (PHP_OS_FAMILY === 'Windows') {
            $native = static fn(string $p): string => str_replace('/', '\\', $p);
            exec('cmd /c mklink /J "' . $native($link) . '" "' . $native($target) . '"', $output, $status);
            if ($status === 0) {
                return true;
            }
        }
        test()->markTestSkipped('neither symlink() nor a junction is available on this platform');
    }
}
