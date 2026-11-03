<?php

declare(strict_types=1);

namespace Trellis\PhpSecurity;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Builds the terminal advisory for the PHP runtime an audit executes on:
 * known CVEs that affect it, the release to move to, and end-of-security-
 * support warnings (no upstream peer — see docs/php-security.md).
 *
 * The advisory describes the *machine*, not the audited workspace, so it is
 * deliberately kept out of the §6.4 report contract: a report stays
 * reproducible across machines and days, and only the human terminal view
 * adds this section (after the safeguards).
 *
 * @phpstan-import-type CveEntry from Database
 * @phpstan-import-type Lifetime from Database
 */
final class Advisory
{
    /** Warn this far ahead of a branch's end of security support. */
    public const EOL_WARNING_MONTHS = 6;

    /**
     * The advisory for the running PHP (or an explicit version) from the bundled
     * databases. A missing or corrupt database degrades to one explanatory line
     * rather than failing the audit.
     *
     * @return list<string>
     */
    public static function forRuntime(?string $phpVersion = null, ?DateTimeImmutable $now = null): array
    {
        try {
            return self::lines($phpVersion ?? PHP_VERSION, $now ?? new DateTimeImmutable("now", new DateTimeZone("UTC")), Database::cves(), Database::lifetimes());
        } catch (Throwable $error) {
            return ["PHP security advisory unavailable: {$error->getMessage()}"];
        }
    }

    /**
     * @param list<CveEntry> $cves
     * @param array<string, Lifetime> $lifetimes
     * @return list<string> terminal lines; empty when there is nothing to report
     */
    public static function lines(string $phpVersion, DateTimeImmutable $now, array $cves, array $lifetimes): array
    {
        $minor = Version::minor($phpVersion);
        if ($minor === null) {
            return [];
        }
        $today = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
        $vulnerable = Matcher::affecting($cves, $phpVersion);
        $lines = $vulnerable === [] ? [] : self::vulnerabilityLines($phpVersion, $vulnerable);
        $advice = self::adviceLines($phpVersion, $minor, $today, $vulnerable, $cves, $lifetimes);
        if ($lines !== [] && $advice !== []) {
            $lines[] = '';
        }

        return [...$lines, ...$advice];
    }

    /**
     * `Found PHP … :` then one `[Severity]` heading per rating followed by
     * its comma-separated `ID [type] name` list, most severe first.
     *
     * @param list<CveEntry> $vulnerable
     * @return list<string>
     */
    private static function vulnerabilityLines(string $phpVersion, array $vulnerable): array
    {
        $groups = [];
        foreach ($vulnerable as $entry) {
            $groups[self::rating($entry)][] = $entry;
        }
        uksort($groups, static fn(string $a, string $b): int => Severity::rank($a) <=> Severity::rank($b));

        $lines = ["Found PHP {$phpVersion} with security vulnerabilities:"];
        foreach ($groups as $rating => $entries) {
            usort($entries, static fn(array $a, array $b): int => [$b['severity'] ?? -1, self::id($a)] <=> [$a['severity'] ?? -1, self::id($b)]);
            $lines[] = "[{$rating}]";
            $lines[] = implode(', ', array_map(self::describe(...), $entries));
        }

        return $lines;
    }

    /**
     * The upgrade recommendation and end-of-life warnings.
     *
     * @param list<CveEntry> $vulnerable
     * @param list<CveEntry> $cves
     * @param array<string, Lifetime> $lifetimes
     * @return list<string>
     */
    private static function adviceLines(
        string $phpVersion,
        string $minor,
        string $today,
        array $vulnerable,
        array $cves,
        array $lifetimes,
    ): array {
        $supported = self::supportedMinors($lifetimes, $today);
        $own = $lifetimes[$minor] ?? null;
        if ($own !== null && $own['eol'] < $today && $supported !== []) {
            return self::endOfLifeLines($minor, $own['eol'], $supported[0], $cves);
        }
        $latest = $supported === [] ? null : $supported[count($supported) - 1];
        $lines = $vulnerable === [] ? [] : [self::fixLine($phpVersion, $minor, $vulnerable, $latest)];

        return [...$lines, ...self::endOfSupportWarnings($minor, $own, $latest, $today)];
    }

    /**
     * A branch past its end of life: move to the oldest supported branch
     * (`$target`), at its first release no known CVE affects.
     *
     * @param list<CveEntry> $cves
     * @return list<string>
     */
    private static function endOfLifeLines(string $minor, string $eol, string $target, array $cves): array
    {
        $fixed = Matcher::firstUnaffected($cves, "{$target}.0");

        return [
            'Update your version of PHP to ' . ($fixed ?? $target),
            "Your current version of PHP requires an update to {$target} as {$minor} reached its end of life at {$eol}",
        ];
    }

    /**
     * The upgrade line for a vulnerable runtime: the first fixed release of
     * its branch, else the newest supported branch when no fix exists yet.
     *
     * @param list<CveEntry> $vulnerable
     */
    private static function fixLine(string $phpVersion, string $minor, array $vulnerable, ?string $latest): string
    {
        $fixed = Matcher::firstUnaffected($vulnerable, $phpVersion);

        return $fixed !== null
            ? "Update your version of PHP to {$fixed}"
            : "No fixed {$minor} release is available yet" . ($latest === null ? '' : "; update your version of PHP to {$latest}");
    }

    /**
     * The end-of-security-support warning, when the runtime's branch is not the
     * newest and its end of support falls within the warning window.
     *
     * @param Lifetime|null $own
     * @return list<string>
     */
    private static function endOfSupportWarnings(string $minor, ?array $own, ?string $latest, string $today): array
    {
        if ($own === null || $latest === null || $latest === $minor || !self::withinWarningWindow($own['eol'], $today)) {
            return [];
        }
        $days = (int) (new DateTimeImmutable($today))->diff(new DateTimeImmutable($own['eol']))->format('%a');

        return ["Please, prepare to update your PHP to {$latest} as your version {$minor} is about to reach its end of security updates in {$days} days."];
    }

    /**
     * Branches still receiving security fixes that are already released,
     * oldest first (so `[0]` is the oldest supported, `[last]` the newest).
     *
     * @param array<string, Lifetime> $lifetimes
     * @return list<string>
     */
    private static function supportedMinors(array $lifetimes, string $today): array
    {
        $minors = array_keys(array_filter(
            $lifetimes,
            static fn(array $life): bool => $life['initialRelease'] <= $today && $life['eol'] >= $today,
        ));
        usort($minors, Version::compare(...));

        return $minors;
    }

    private static function withinWarningWindow(string $eol, string $today): bool
    {
        if ($eol < $today) {
            return false;
        }
        $limit = (new DateTimeImmutable($today))->modify('+' . self::EOL_WARNING_MONTHS . ' months')->format('Y-m-d');

        return $eol < $limit;
    }

    /** @param CveEntry $entry */
    private static function rating(array $entry): string
    {
        if (isset($entry['severityRating'])) {
            return $entry['severityRating'];
        }

        return isset($entry['severity']) ? Severity::rating((float) $entry['severity']) : 'Unrated';
    }

    /**
     * `CVE-… [type] common name` — the CVE name when known, else the GHSA name.
     *
     * @param CveEntry $entry
     */
    private static function describe(array $entry): string
    {
        $type = isset($entry['type']) ? " [{$entry['type']}]" : '';

        return self::id($entry) . $type . ' ' . ($entry['commonName'] ?? $entry['name']);
    }

    /** @param array<string, mixed> $entry */
    private static function id(array $entry): string
    {
        return (string) ($entry['cve'] ?? $entry['ghsa'] ?? '');
    }
}
