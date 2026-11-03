<?php

declare(strict_types=1);

namespace Trellis\Support;

/**
 * POSIX-style path helpers — the peer of `node:path` as upstream uses it.
 *
 * Every path this class returns uses forward slashes, also on Windows, so
 * repo-relative report paths are identical across platforms. Windows drive
 * roots (`C:/`) and UNC-less absolute POSIX roots (`/`) are both absolute.
 */
final class Path
{
    /** Convert backslashes to forward slashes. */
    public static function toPosix(string $path): string
    {
        return str_replace('\\', '/', $path);
    }

    /** `$text` with every byte that is not valid UTF-8 replaced by U+FFFD (what a path may show of a name no report can hold). */
    public static function scrubbed(string $text): string
    {
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        return (string) json_decode((string) json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE), true);
    }

    public static function isAbsolute(string $path): bool
    {
        $path = self::toPosix($path);

        return str_starts_with($path, '/') || preg_match('#^[A-Za-z]:/#', $path) === 1
            || preg_match('#^[A-Za-z]:$#', $path) === 1;
    }

    /** `path.join`: join segments and normalize `.`/`..`/duplicate slashes. */
    public static function join(string ...$parts): string
    {
        $parts = array_values(array_filter($parts, static fn(string $p): bool => $p !== ''));
        if ($parts === []) {
            return '.';
        }

        return self::normalize(implode('/', array_map(self::toPosix(...), $parts)));
    }

    /** `path.resolve`: absolute, normalized path against the current working directory. */
    public static function resolve(string ...$parts): string
    {
        $resolved = '';
        for ($i = count($parts) - 1; $i >= 0; $i--) {
            $part = self::toPosix($parts[$i]);
            if ($part === '') {
                continue;
            }
            $resolved = $resolved === '' ? $part : $part . '/' . $resolved;
            if (self::isAbsolute($part)) {
                return self::normalize($resolved);
            }
        }
        $cwd = self::toPosix((string) getcwd());

        return self::normalize($resolved === '' ? $cwd : $cwd . '/' . $resolved);
    }

    /** Normalize `.`/`..` segments and repeated slashes; keeps a trailing-slash-free form. */
    public static function normalize(string $path): string
    {
        [$prefix, $rest] = self::splitRoot(self::toPosix($path));
        $joined = implode('/', self::normalizeSegments($rest, $prefix !== ''));
        if ($prefix !== '') {
            return $prefix . $joined;
        }

        return $joined === '' ? '.' : $joined;
    }

    /**
     * Split a forward-slash path into its root and the rest: `X:/` (drive
     * letter upper-cased) for a drive path, `/` for a POSIX absolute path,
     * `''` for a relative one.
     *
     * @return array{string, string}
     */
    private static function splitRoot(string $path): array
    {
        if (preg_match('#^([A-Za-z]:)(/|$)#', $path, $m) === 1) {
            return [strtoupper($m[1]) . '/', substr($path, strlen($m[0]))];
        }

        return str_starts_with($path, '/') ? ['/', $path] : ['', $path];
    }

    /**
     * The segments left after dropping empty and `.` segments and resolving
     * `..` against its parent; a `..` above the root is dropped for an
     * absolute path and kept for a relative one.
     *
     * @return list<string>
     */
    private static function normalizeSegments(string $path, bool $absolute): array
    {
        $out = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($out !== [] && end($out) !== '..') {
                    array_pop($out);
                } elseif (!$absolute) {
                    $out[] = '..';
                }
                continue;
            }
            $out[] = $segment;
        }

        return $out;
    }

    /**
     * `path.relative(from, to)` over absolute or cwd-relative inputs, POSIX
     * separators. Returns `''` when both resolve to the same path.
     */
    public static function relative(string $from, string $to): string
    {
        $from = self::resolve($from);
        $to = self::resolve($to);
        if ($from === $to) {
            return '';
        }
        $fromParts = array_values(array_filter(explode('/', $from), static fn(string $s): bool => $s !== ''));
        $toParts = array_values(array_filter(explode('/', $to), static fn(string $s): bool => $s !== ''));
        $caseInsensitive = PHP_OS_FAMILY === 'Windows';
        $common = 0;
        $max = min(count($fromParts), count($toParts));
        while ($common < $max && self::segmentEquals($fromParts[$common], $toParts[$common], $caseInsensitive)) {
            $common++;
        }
        if ($common === 0 && $from[0] !== '/') {
            return $to; // different drives: no relative form exists
        }
        $up = array_fill(0, count($fromParts) - $common, '..');

        return implode('/', array_merge($up, array_slice($toParts, $common)));
    }

    public static function dirname(string $path): string
    {
        $path = self::toPosix($path);
        $dir = dirname($path);
        $dir = self::toPosix($dir);

        return $dir === '' ? '.' : $dir;
    }

    /** `path.basename(path, ext?)`. */
    public static function basename(string $path, string $suffix = ''): string
    {
        $path = rtrim(self::toPosix($path), '/');
        $pos = strrpos($path, '/');
        $base = $pos === false ? $path : substr($path, $pos + 1);
        if ($suffix !== '' && $base !== $suffix && str_ends_with($base, $suffix)) {
            $base = substr($base, 0, -strlen($suffix));
        }

        return $base;
    }

    /** `path.extname`: the extension including the dot, or `''`. Dotfiles have none. */
    public static function extname(string $path): string
    {
        $base = self::basename($path);
        $pos = strrpos($base, '.');
        if ($pos === false || $pos === 0) {
            return '';
        }

        return substr($base, $pos);
    }

    /** True when `$path` equals `$root` or lies inside it (both resolved). */
    public static function isWithin(string $root, string $path): bool
    {
        $rel = self::relative($root, $path);

        return $rel === '' || ($rel !== '..' && !str_starts_with($rel, '../') && !self::isAbsolute($rel));
    }

    private static function segmentEquals(string $a, string $b, bool $caseInsensitive): bool
    {
        return $caseInsensitive ? strcasecmp($a, $b) === 0 : $a === $b;
    }
}
