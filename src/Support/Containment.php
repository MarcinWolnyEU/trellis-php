<?php

declare(strict_types=1);

namespace Trellis\Support;

/**
 * Whether a path, with every symlink and junction resolved, stays inside the
 * audited root (no upstream file: a trellis-php hardening). No read of the
 * audited workspace may leave it — a symlink in a stranger's pull request
 * can point at `~/.aws/credentials` or `/etc/passwd`.
 */
final class Containment
{
    /** Whether `$abs`, with every symlink resolved, is `$root` or below it (an unresolvable path is not). */
    public static function inside(string $root, string $abs): bool
    {
        $real = @realpath($abs);
        $base = @realpath($root);
        if ($real === false || $base === false) {
            return false;
        }
        $base = rtrim($base, '/\\');
        if (DIRECTORY_SEPARATOR === '\\') {
            return strncasecmp($real, $base . DIRECTORY_SEPARATOR, strlen($base) + 1) === 0 || strcasecmp($real, $base) === 0;
        }

        return str_starts_with($real, $base . DIRECTORY_SEPARATOR) || $real === $base;
    }
}
