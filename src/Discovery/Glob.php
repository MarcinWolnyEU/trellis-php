<?php

declare(strict_types=1);

namespace Trellis\Discovery;

/**
 * Port of src/discovery/glob.ts (SPEC §3.1, §6.5).
 *
 * Minimal POSIX-path glob matching for source classification.
 *
 * Supported syntax — a deliberately small, documented subset of minimatch:
 * - `*`  — any run of characters within one path segment (never crosses `/`)
 * - `?`  — exactly one character within a segment (never `/`)
 * - `**` — a whole segment matching zero or more complete segments
 *
 * Patterns match the ENTIRE repo-relative POSIX path; there is no implicit
 * prefix matching (`src/generated` does NOT match files under it — write
 * `src/generated/**`). `a/**` matches `a` itself plus every descendant, and a
 * middle `**` (pattern `a` + `**` + `b`) matches `a/b` via the zero-segment
 * case. No brace expansion, character classes, escaping, or leading `!`.
 *
 * Matching is pure and deterministic — no filesystem access. This is its own
 * matcher, not `fnmatch()`: `fnmatch` has different `*`/`/` and
 * character-class semantics and is platform dependent.
 *
 * Cost (trellis-php hardening; upstream's recursion is exponential in the
 * number of `**` segments): consecutive `**` segments collapse to one (they
 * match the same paths), and the matcher memoizes each (pattern segment,
 * path segment) state, so one match costs at most O(pattern segments × path
 * segments) segment tests. The config schema bounds both factors
 * (`Config::MAX_GLOB_SEGMENTS`, `Config::MAX_GLOBS`).
 */
final class Glob
{
    /** @var array<string, array{string, string}> compiled segment regexes (UTF-8 and byte mode), keyed by the raw segment */
    private static array $segmentCache = [];

    /**
     * True when `$pattern` matches the whole repo-relative POSIX `$path`.
     * See the class docblock for the supported syntax.
     */
    public static function matchGlob(string $pattern, string $path): bool
    {
        $memo = [];

        return self::matchFrom(self::segments($pattern), 0, explode('/', $path), 0, $memo);
    }

    /**
     * The pattern's segments with every run of consecutive `**` collapsed to one.
     *
     * @return list<string>
     */
    private static function segments(string $pattern): array
    {
        $segments = [];
        foreach (explode('/', $pattern) as $segment) {
            if ($segment === '**' && $segments !== [] && $segments[count($segments) - 1] === '**') {
                continue;
            }
            $segments[] = $segment;
        }

        return $segments;
    }

    /**
     * True when `$path` matches at least one of `$patterns`.
     *
     * @param list<string> $patterns
     */
    public static function matchAnyGlob(array $patterns, string $path): bool
    {
        foreach ($patterns as $pattern) {
            if (self::matchGlob($pattern, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Memoized segment matcher: `**` either consumes nothing (the rest of the pattern matches here) or one more
     * segment (and stays). Each (`$pi`, `$si`) state is decided once.
     *
     * @param list<string> $pattern
     * @param list<string> $path
     * @param array<int, bool> $memo
     */
    private static function matchFrom(array $pattern, int $pi, array $path, int $si, array &$memo): bool
    {
        $patternCount = count($pattern);
        $pathCount = count($path);
        if ($pi === $patternCount) {
            return $si === $pathCount;
        }
        $key = $pi * ($pathCount + 1) + $si;
        if (isset($memo[$key])) {
            return $memo[$key];
        }
        $segment = $pattern[$pi];
        if ($segment === '**') {
            $matched = self::matchFrom($pattern, $pi + 1, $path, $si, $memo)
                || ($si < $pathCount && self::matchFrom($pattern, $pi, $path, $si + 1, $memo));
        } else {
            $matched = $si < $pathCount
                && self::segmentMatches($segment, $path[$si])
                && self::matchFrom($pattern, $pi + 1, $path, $si + 1, $memo);
        }

        return $memo[$key] = $matched;
    }

    /**
     * Match one non-`**` segment (`*`/`?`/literal). `?` matches one character
     * (UTF-8 code point); a path segment that is not valid UTF-8 falls back to
     * byte matching so a malformed name never errors.
     */
    private static function segmentMatches(string $segment, string $value): bool
    {
        [$utf8, $bytes] = self::$segmentCache[$segment] ??= self::compile($segment);
        $result = preg_match($utf8, $value);
        if ($result === false) {
            $result = preg_match($bytes, $value);
        }

        return $result === 1;
    }

    /** @return array{string, string} */
    private static function compile(string $segment): array
    {
        $source = '';
        $length = strlen($segment);
        for ($i = 0; $i < $length; $i++) {
            $char = $segment[$i];
            $source .= match ($char) {
                '*' => '[^/]*',
                '?' => '[^/]',
                default => preg_quote($char, '~'),
            };
        }

        // `D`: `$` anchors at the very end (never before a trailing newline).
        $bytes = '~^' . $source . '$~D';

        return [mb_check_encoding($segment, 'UTF-8') ? $bytes . 'u' : $bytes, $bytes];
    }
}
