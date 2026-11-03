<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Which paths a safeguard result may show (no upstream file). The report contract takes a location or a finding only at a
 * repository-relative POSIX path: not empty, not absolute, no drive letter, no backslash, no empty segment, no `..`
 * (`Contract\Primitives::isRepoRelativePath()`; a test keeps the two equal), and valid UTF-8 so that the report can be
 * encoded. A name from a directory listing or a value from a configuration is not that: `x\y.yml` is one file name on Linux
 * and a directory separator on Windows, `a//b` and `scripts/` have an empty segment. {@see self::clean()} is the one choke
 * point: whatever a safeguard produced, the result shows a path the contract accepts, the longest valid directory of the
 * name when the name itself is not one, and a note says so. The outcome of the safeguard is not changed by it.
 */
final class RepoPaths
{
    /** The longest part of a name quoted in a note. */
    private const QUOTED = 80;

    /** Whether `$path` is a repository-relative POSIX path the report accepts. */
    public static function valid(string $path): bool
    {
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '\\') || preg_match('/^[A-Za-z]:/', $path) === 1) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '..') {
                return false;
            }
        }

        return mb_check_encoding($path, 'UTF-8');
    }

    /**
     * `$path` when it is valid, else its longest valid directory (`.github/workflows/x\y.yml` → `.github/workflows`,
     * `scripts/` → `scripts`), else `null`.
     */
    public static function shown(string $path): ?string
    {
        if (self::valid($path)) {
            return $path;
        }
        if (preg_match('~^/|^[A-Za-z]:~', $path) === 1) {
            return null;
        }
        $kept = [];
        foreach (explode('/', $path) as $segment) {
            if (!self::usable($segment)) {
                break;
            }
            $kept[] = $segment;
        }

        return $kept === [] ? null : implode('/', $kept);
    }

    /** Whether `$segment` can be part of a valid path: not empty, not `..`, no backslash, valid UTF-8. */
    private static function usable(string $segment): bool
    {
        return $segment !== '' && $segment !== '..' && !str_contains($segment, chr(92)) && mb_check_encoding($segment, 'UTF-8');
    }

    /** A name quoted for a note: JSON-escaped (so a newline, a tab or a quote stays visible and harmless), invalid UTF-8 replaced, cut. */
    public static function quoted(string $name): string
    {
        $text = (string) json_encode($name, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        return strlen($text) > self::QUOTED ? mb_strcut($text, 0, self::QUOTED, 'UTF-8') . '…' : $text;
    }

    /**
     * The evidence of one result with every location at a valid path: a location whose path is not valid is shown at its
     * directory (without a line range, which belonged to the file), or dropped when it has no directory, and one note names
     * the first name that could not be shown. Locations that become equal are listed once; the valid ones are left as they are.
     *
     * @param array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>, hidden?: array{matches: int, locations: int, notes: int}} $evidence
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>, hidden?: array{matches: int, locations: int, notes: int}}
     */
    public static function clean(array $evidence): array
    {
        $locations = [];
        $replaced = [];
        $first = null;
        foreach ($evidence['locations'] as $location) {
            $path = (string) ($location['path'] ?? '');
            if (self::valid($path)) {
                $locations[] = $location;
                continue;
            }
            $first ??= $path;
            $shown = self::shown($path);
            if ($shown !== null && !isset($replaced[$shown])) {
                $replaced[$shown] = true;
                $locations[] = ['path' => $shown];
            }
        }
        $evidence['locations'] = $locations;
        if ($first !== null) {
            $evidence['notes'][] = 'a path that is not a repository-relative POSIX path is shown as its directory: ' . self::quoted($first);
        }

        return $evidence;
    }

    /**
     * A finding at a valid path: its directory when its path is not valid, else `$fallback` (the caller's manifest path: this class imports
     * nothing from Context, which imports it, and not Types); the line range then points at line 1.
     *
     * @param array<string, mixed> $finding
     * @return array<string, mixed>
     */
    public static function finding(array $finding, string $fallback): array
    {
        $path = (string) ($finding['path'] ?? '');
        if (self::valid($path)) {
            return $finding;
        }
        $finding['path'] = self::shown($path) ?? $fallback;
        $finding['range'] = ['start' => ['line' => 1], 'end' => ['line' => 1]];

        return $finding;
    }
}
