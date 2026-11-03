<?php

declare(strict_types=1);

namespace Trellis\PhpSecurity;

/**
 * Evaluates the CVE database's per-branch `affected` ranges against one PHP
 * version (no upstream peer).
 *
 * @phpstan-import-type CveEntry from Database
 */
final class Matcher
{
    /**
     * The entries whose affected ranges contain the version.
     *
     * @param list<CveEntry> $entries
     * @return list<CveEntry>
     */
    public static function affecting(array $entries, string $version): array
    {
        $minor = Version::minor($version);
        if ($minor === null) {
            return [];
        }

        return array_values(array_filter(
            $entries,
            static fn(array $entry): bool => self::matchingRange($entry, $minor, $version) !== null,
        ));
    }

    /**
     * The first release of the version's branch that none of the entries
     * affect, starting the search at the version itself. Null when an
     * affecting range has no upper bound (no fixed release exists yet).
     *
     * @param list<CveEntry> $entries
     */
    public static function firstUnaffected(array $entries, string $version): ?string
    {
        $minor = Version::minor($version);
        if ($minor === null) {
            return null;
        }
        $candidate = $version;
        // Each pass strictly raises the candidate, and the database is finite.
        for ($pass = 0; $pass <= count($entries); $pass++) {
            $raised = false;
            foreach ($entries as $entry) {
                $range = self::matchingRange($entry, $minor, $candidate);
                if ($range === null) {
                    continue;
                }
                $above = Version::firstAbove($range);
                if ($above === null) {
                    return null;
                }
                $candidate = $above;
                $raised = true;
            }
            if (!$raised) {
                return $candidate;
            }
        }

        return $candidate;
    }

    /**
     * @param CveEntry $entry
     * @return array<string, string>|null
     */
    private static function matchingRange(array $entry, string $minor, string $version): ?array
    {
        foreach ($entry['affected'][$minor] ?? [] as $range) {
            if (Version::inRange($version, $range)) {
                return $range;
            }
        }

        return null;
    }
}
