<?php

declare(strict_types=1);

namespace Trellis\Support;

/**
 * A capped read of one file of the audited workspace that never leaves it (no
 * upstream file: a trellis-php hardening). A `composer.json` or `README.md`
 * committed as a symlink to a file outside the repository, or one of several
 * gigabytes, is treated as absent: its bytes never reach a report and never
 * exhaust memory.
 */
final class BoundedRead
{
    /** The largest manifest or text file read whole: 1 MiB, the cap the safeguard inspection applies to config files. */
    public const MAX_BYTES = 1_048_576;

    /**
     * The bytes of regular file `$abs` when it resolves, through every symlink, inside `$root` and holds at most
     * `$maxBytes` bytes; `null` when it is absent, not a regular file, outside the root, too large or unreadable.
     * Warnings are swallowed.
     */
    public static function file(string $root, string $abs, int $maxBytes = self::MAX_BYTES): ?string
    {
        if (!is_file($abs) || !Containment::inside($root, $abs)) {
            return null;
        }
        set_error_handler(static fn(): bool => true);
        try {
            $size = filesize($abs);
            if ($size === false || $size > $maxBytes) {
                return null;
            }
            $text = file_get_contents($abs, false, null, 0, $maxBytes + 1);
        } finally {
            restore_error_handler();
        }

        return $text === false || strlen($text) > $maxBytes ? null : $text;
    }
}
