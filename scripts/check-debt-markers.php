<?php

declare(strict_types=1);

namespace Trellis\Scripts;

use Generator;
use RuntimeException;

require_once __DIR__ . '/lib/ScriptSupport.php';

/**
 * Port of scripts/check-debt-markers.ts — the debt-marker scanner (L5 toolkit
 * ratchet).
 *
 * Walks every PHP file under the configured scan roots (default: `src/`,
 * `scripts/` and `tests/` — upstream's tests were co-located under `src/`) and
 * flags any TODO / FIXME / HACK / XXX marker that is not paired with a
 * tracker reference on the same line.
 *
 * Tracker regex patterns are sourced from `scripts/debt-markers-budget.json`
 * under the `trackerPatterns` key: PCRE pattern bodies (no delimiters),
 * matched case-insensitively. For trellis-php they cover the `trellis-XXXX`
 * tool tracker, GitHub-style `#NNN` references, and any URL.
 *
 * Untracked markers must either be removed, paired with a tracker reference,
 * or — as an escape hatch — grandfathered in the budget's `allowlist`. Each
 * allowlist entry is a `path:line` string that must match an existing
 * untracked marker. The ratchet only goes DOWN: entries should be removed as
 * debt is paid off. This script never auto-edits its own budget; loosening
 * requires an explicit commit by a human.
 *
 * CLI:
 *   php scripts/check-debt-markers.php                     # scan defaults
 *   php scripts/check-debt-markers.php --budget P.json --root src --root scripts
 *
 * @phpstan-type AllowlistEntry array{path: string, line: int}
 * @phpstan-type Marker array{path: string, line: int, marker: string, text: string}
 * @phpstan-type ScanOptions array{repoRoot?: string, budgetPath?: string, scanRoots?: list<string>, excludePathPrefixes?: list<string>, selfExclude?: list<string>}
 * @phpstan-type ScanResult array{untracked: list<Marker>, staleAllowlistEntries: list<string>, allowedSilenced: list<Marker>}
 */
final class CheckDebtMarkers
{
    public const DEFAULT_REPO_ROOT = __DIR__ . '/..';
    public const DEFAULT_BUDGET_PATH = __DIR__ . '/debt-markers-budget.json';
    public const DEFAULT_SCAN_ROOTS = ['src', 'scripts', 'tests'];
    public const EXCLUDED_SEGMENTS = ['vendor', 'node_modules', '__golden__', 'Fixtures'];
    public const SELF_EXCLUDE = ['scripts/check-debt-markers.php', 'tests/Scripts/CheckDebtMarkersTest.php'];

    private const MARKER_RE = '/\b(TODO|FIXME|HACK|XXX)\b/';

    /**
     * @return array{trackerRegexes: list<string>, allowlist: list<AllowlistEntry>, rawAllowlist: list<string>}
     * @throws RuntimeException on a malformed budget
     */
    public static function loadBudget(string $path): array
    {
        $raw = ScriptSupport::readJson($path);
        $trackerRegexes = self::loadTrackerRegexes($path, $raw['trackerPatterns'] ?? null);
        [$entries, $rawAllowlist] = self::loadAllowlist($path, $raw['allowlist'] ?? null);

        return ['trackerRegexes' => $trackerRegexes, 'allowlist' => $entries, 'rawAllowlist' => $rawAllowlist];
    }

    /**
     * The budget's `trackerPatterns`, each compiled to a valid regex.
     *
     * @return list<string>
     * @throws RuntimeException on a malformed list or an invalid pattern
     */
    private static function loadTrackerRegexes(string $path, mixed $patterns): array
    {
        if (!is_array($patterns) || !array_is_list($patterns)) {
            throw new RuntimeException("{$path}: \"trackerPatterns\" must be an array of regex source strings");
        }
        $trackerRegexes = [];
        foreach ($patterns as $pattern) {
            if (!is_string($pattern)) {
                throw new RuntimeException("{$path}: each trackerPatterns entry must be a string");
            }
            $regex = self::trackerRegex($pattern);
            if (!self::isValidRegex($regex)) {
                throw new RuntimeException("{$path}: trackerPatterns entry \"{$pattern}\" is not a valid regex");
            }
            $trackerRegexes[] = $regex;
        }

        return $trackerRegexes;
    }

    /**
     * The budget's `allowlist`, parsed and as written.
     *
     * @return array{list<AllowlistEntry>, list<string>}
     * @throws RuntimeException on a malformed list or entry
     */
    private static function loadAllowlist(string $path, mixed $allowlist): array
    {
        if (!is_array($allowlist) || !array_is_list($allowlist)) {
            throw new RuntimeException("{$path}: \"allowlist\" must be an array of \"path:line\" strings");
        }
        $entries = [];
        $rawAllowlist = [];
        foreach ($allowlist as $item) {
            if (!is_string($item)) {
                throw new RuntimeException("{$path}: allowlist entries must be strings (\"path:line\")");
            }
            $entries[] = self::allowlistEntry($path, $item);
            $rawAllowlist[] = $item;
        }

        return [$entries, $rawAllowlist];
    }

    /**
     * One `path:line` allowlist entry.
     *
     * @return AllowlistEntry
     * @throws RuntimeException when it is not a `path:line` pair with a positive line
     */
    private static function allowlistEntry(string $path, string $item): array
    {
        $idx = strrpos($item, ':');
        if ($idx === false) {
            throw new RuntimeException("{$path}: \"{$item}\" is not formatted as \"path:line\"");
        }
        $file = substr($item, 0, $idx);
        $lineText = substr($item, $idx + 1);
        $lineNo = (int) $lineText;
        if ($file === '' || preg_match('/^\d+/', $lineText) !== 1 || $lineNo <= 0) {
            throw new RuntimeException("{$path}: \"{$item}\" is not a valid \"path:line\" entry");
        }

        return ['path' => $file, 'line' => $lineNo];
    }

    /** Whether `$regex` compiles (the compile warning is swallowed, not surfaced). */
    private static function isValidRegex(string $regex): bool
    {
        set_error_handler(static fn(): bool => true);
        try {
            return preg_match($regex, '') !== false;
        } finally {
            restore_error_handler();
        }
    }

    /** A budget pattern body as a case-insensitive PCRE (balanced-paren delimiters). */
    public static function trackerRegex(string $pattern): string
    {
        return '(' . $pattern . ')i';
    }

    /**
     * @param ScanOptions $options
     * @return ScanResult
     */
    public static function scan(array $options = []): array
    {
        $repoRoot = $options['repoRoot'] ?? self::DEFAULT_REPO_ROOT;
        ['trackerRegexes' => $trackers, 'allowlist' => $allowlist, 'rawAllowlist' => $rawAllowlist]
            = self::loadBudget($options['budgetPath'] ?? self::DEFAULT_BUDGET_PATH);
        $allowSet = array_fill_keys($rawAllowlist, true);
        $matchedAllow = [];
        $untracked = [];
        $allowedSilenced = [];

        foreach (self::scannedFiles($repoRoot, $options) as $rel => $abs) {
            foreach (self::markersWithoutTracker($rel, ScriptSupport::readIfExists($abs) ?? '', $trackers) as $marker) {
                $key = $rel . ':' . $marker['line'];
                if (isset($allowSet[$key])) {
                    $matchedAllow[$key] = true;
                    $allowedSilenced[] = $marker;
                } else {
                    $untracked[] = $marker;
                }
            }
        }

        return ['untracked' => $untracked, 'staleAllowlistEntries' => self::staleEntries($allowlist, $matchedAllow), 'allowedSilenced' => $allowedSilenced];
    }

    /**
     * The PHP files a scan covers (repo-relative path => absolute path): the
     * scan roots minus excluded prefixes and the scanner's own files.
     *
     * @param ScanOptions $options
     * @return Generator<string, string>
     */
    private static function scannedFiles(string $repoRoot, array $options): Generator
    {
        $selfExclude = $options['selfExclude'] ?? self::SELF_EXCLUDE;
        $files = ScriptSupport::phpFiles(
            $repoRoot,
            $options['scanRoots'] ?? self::DEFAULT_SCAN_ROOTS,
            self::EXCLUDED_SEGMENTS,
            $options['excludePathPrefixes'] ?? [],
        );
        foreach ($files as $rel => $abs) {
            if (!in_array($rel, $selfExclude, true)) {
                yield $rel => $abs;
            }
        }
    }

    /**
     * The markers in one file's text that carry no tracker on their line,
     * allowlisted or not ({@see self::scan()} tells the two apart).
     *
     * @param list<string> $trackers
     * @return list<Marker>
     */
    private static function markersWithoutTracker(string $rel, string $text, array $trackers): array
    {
        $markers = [];
        foreach (explode("\n", $text) as $i => $line) {
            if (preg_match(self::MARKER_RE, $line, $match) === 1 && !self::hasTracker($line, $trackers)) {
                $markers[] = ['path' => $rel, 'line' => $i + 1, 'marker' => $match[1], 'text' => trim($line)];
            }
        }

        return $markers;
    }

    /**
     * Allowlist entries that silenced no marker, as `path:line`.
     *
     * @param list<AllowlistEntry> $allowlist
     * @param array<string, true> $matched the `path:line` keys that silenced a marker
     * @return list<string>
     */
    private static function staleEntries(array $allowlist, array $matched): array
    {
        $stale = [];
        foreach ($allowlist as $entry) {
            $key = $entry['path'] . ':' . $entry['line'];
            if (!isset($matched[$key])) {
                $stale[] = $key;
            }
        }

        return $stale;
    }

    /** @param list<string> $trackers */
    private static function hasTracker(string $line, array $trackers): bool
    {
        foreach ($trackers as $regex) {
            if (preg_match($regex, $line) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $argv */
    public static function main(array $argv): int
    {
        /** @var ScanOptions $options */
        $options = ScriptSupport::scanOptions($argv, 'budgetPath');
        ['untracked' => $untracked, 'staleAllowlistEntries' => $stale] = self::scan($options);

        return ScriptSupport::ratchetVerdict(
            ['debt-markers allowlist has entries that no longer match an untracked marker:', $stale, 'Remove these entries — the ratchet only goes down.'],
            [
                'Untracked debt markers found:',
                array_map(static fn(array $m): string => "{$m['path']}:{$m['line']}  {$m['marker']}: {$m['text']}", $untracked),
                "Pair each marker with a tracker reference on the same line, remove it, or — only with justification — add it to the budget's allowlist.",
            ],
            'Debt-marker guard ok.',
        );
    }
}

if (ScriptSupport::isMain(__FILE__)) {
    exit(CheckDebtMarkers::main(ScriptSupport::argv()));
}
