<?php

declare(strict_types=1);

namespace Trellis\PhpSecurity;

/**
 * Minimal PHP version arithmetic for the security advisory (no upstream peer).
 *
 * Only the numeric `major.minor.patch` triple matters: pre-release suffixes
 * (`8.4.0RC1`, `8.3.13-dev`) are ignored, so a release candidate compares as
 * its final release. That errs towards reporting (never hiding) a fix that
 * the candidate may not yet contain.
 */
final class Version
{
    /**
     * @return array{int, int, int}|null null when the text is not a version
     */
    public static function parse(string $version): ?array
    {
        if (preg_match('/^\s*v?(\d+)\.(\d+)(?:\.(\d+))?/', $version, $m) !== 1) {
            return null;
        }

        return [(int) $m[1], (int) $m[2], (int) ($m[3] ?? 0)];
    }

    /** The `major.minor` branch of a version ("8.3.13" → "8.3"), or null when unparseable. */
    public static function minor(string $version): ?string
    {
        $parsed = self::parse($version);

        return $parsed === null ? null : "{$parsed[0]}.{$parsed[1]}";
    }

    /** Three-way comparison of two versions (unparseable text sorts first). */
    public static function compare(string $a, string $b): int
    {
        return (self::parse($a) ?? [0, 0, 0]) <=> (self::parse($b) ?? [0, 0, 0]);
    }

    /** The next patch release number ("8.3.13" → "8.3.14"). */
    public static function nextPatch(string $version): string
    {
        [$major, $minor, $patch] = self::parse($version) ?? [0, 0, 0];

        return "{$major}.{$minor}." . ($patch + 1);
    }

    /**
     * True when the version satisfies every operator in a range
     * (`{">=": "8.1.0", "<": "8.1.28"}`; `=` pins one release).
     *
     * @param array<string, string> $range
     */
    public static function inRange(string $version, array $range): bool
    {
        foreach ($range as $operator => $bound) {
            $order = self::compare($version, $bound);
            $holds = match ($operator) {
                '<' => $order < 0,
                '<=' => $order <= 0,
                '>' => $order > 0,
                '>=' => $order >= 0,
                '=' => $order === 0,
                default => false,
            };
            if (!$holds) {
                return false;
            }
        }

        return true;
    }

    /**
     * The first version above a range: `< X` → X, `<= X` / `= X` → X's next
     * patch. Null when the range has no upper bound (no fix exists yet).
     *
     * @param array<string, string> $range
     */
    public static function firstAbove(array $range): ?string
    {
        if (isset($range['<'])) {
            return $range['<'];
        }
        $inclusive = $range['<='] ?? $range['='] ?? null;

        return $inclusive === null ? null : self::nextPatch($inclusive);
    }
}
