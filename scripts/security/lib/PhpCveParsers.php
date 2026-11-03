<?php

declare(strict_types=1);

namespace Trellis\Scripts;

/**
 * Pure parsers behind scripts/security/update-php-cve-db.php (no upstream peer): the
 * php.net ChangeLog-8 page, GitHub advisory version ranges, NVD scores and the
 * heuristic vulnerability-type classifier. No I/O, so the weekly job and the
 * tests exercise exactly the same code.
 *
 * Version ranges use the database's operator form — one object per range,
 * keyed by relational operator: `{">=": "8.1.0", "<": "8.1.28"}`; a branch
 * (`8.1`) maps to a list of such ranges.
 *
 * @phpstan-type ChangelogFix array{version: string, date: string, ghsa: list<string>, cve: list<string>, text: string}
 * @phpstan-type Range array<string, string>
 */
final class PhpCveParsers
{
    private const CVE = 'CVE-\d{4}-\d{4,}';
    private const GHSA = 'GHSA-[0-9a-z]{4}-[0-9a-z]{4}-[0-9a-z]{4}';

    /**
     * Every changelog bullet that names a GHSA or CVE, with the (final) release
     * that shipped it. A CVE counts only when it is the item's subject — in the
     * lead (`Fixed CVE-… (…)`) or the trailing `(CVE-…)` — never when it is
     * merely mentioned in the description (`partial CVE-2022-31629 fix`).
     *
     * @return list<ChangelogFix>
     */
    public static function changelogFixes(string $html): array
    {
        preg_match_all('#<section class="version" id="([^"]+)">(.*?)<!-- \}\}\} --></section>#s', $html, $sections, PREG_SET_ORDER);
        $fixes = [];
        foreach ($sections as [, $version, $body]) {
            if (preg_match('/^\d+\.\d+\.\d+$/', $version) !== 1) {
                continue; // alpha/beta/RC builds are not releases users run
            }
            $date = preg_match("#datetime='(\\d{4}-\\d{2}-\\d{2})'#", $body, $d) === 1 ? $d[1] : '';
            preg_match_all('#<li>(.*?)(?=</li>|<li>|</ul>)#s', $body, $items);
            foreach ($items[1] as $raw) {
                $text = self::plain($raw);
                $ids = self::subjectIds($text);
                if ($ids['ghsa'] !== [] || $ids['cve'] !== []) {
                    $fixes[] = ['version' => $version, 'date' => $date, ...$ids, 'text' => $text];
                }
            }
        }

        return $fixes;
    }

    /**
     * Human title of a changelog bullet: the description after the IDs.
     */
    public static function changelogName(string $text): string
    {
        $name = (string) preg_replace('/\s*\(\s*' . self::CVE . '(?:\s*(?:,|and)\s*' . self::CVE . ')*\s*\)\.?\s*$/', '', $text);
        $name = (string) preg_replace('/^(?:Fixed|Fix)\b\s*(?:bug\b)?\s*/i', '', $name);
        // Leading identifier list: "GHSA-…, GH-1, #2:" / "CVE-… and CVE-…".
        $name = (string) preg_replace('/^(?:(?:' . self::GHSA . '|' . self::CVE . '|GH-\d+|#\d+)\s*(?:,|and|:)?\s*)+/i', '', $name);
        if (preg_match('/^\((.*)\)\.?$/s', $name, $m) === 1) {
            $name = $m[1];
        }

        return trim($name, " \t\n.:");
    }

    /**
     * Normalise a GitHub `vulnerable_version_range` into per-branch ranges.
     * Handles `< 8.2.34`, `>= 8.1.0, <= 8.1.15`, `> 8.1.11, < 8.1.28`,
     * `8.3.6` and comma-separated `a - b` spans; a range crossing branches is
     * split so every branch carries its own bounds.
     *
     * @return array<string, list<Range>>
     */
    public static function normalizeRange(string $text): array
    {
        return self::byMinor(self::parseRanges($text));
    }

    /**
     * The ranges a `vulnerable_version_range` lists, in order; a lower bound
     * followed by an upper bound joins into one range.
     *
     * @return list<Range>
     */
    private static function parseRanges(string $text): array
    {
        $ranges = [];
        $open = null; // index of a range still waiting for its upper bound
        foreach (array_map('trim', explode(',', $text)) as $part) {
            if (preg_match('/^(\d+\.\d+\.\d+)\s*-\s*(\d+\.\d+\.\d+)$/', $part, $m) === 1) {
                $ranges[] = ['>=' => $m[1], '<=' => $m[2]];
                $open = null;
            } elseif (preg_match('/^(>=|>|<=|<|=)?\s*(\d+\.\d+(?:\.\d+)?)$/', $part, $m) === 1) {
                $operator = $m[1] === '' ? '=' : $m[1];
                $version = self::fullVersion($m[2]);
                if ($open !== null && ($operator === '<' || $operator === '<=')) {
                    $ranges[$open][$operator] = $version;
                    $open = null;
                } else {
                    $ranges[] = [$operator => $version];
                    $open = ($operator === '>' || $operator === '>=') ? array_key_last($ranges) : null;
                }
            }
        }

        return $ranges;
    }

    /**
     * Ranges grouped per branch (naturally sorted), each split at branch boundaries.
     *
     * @param list<Range> $ranges
     * @return array<string, list<Range>>
     */
    private static function byMinor(array $ranges): array
    {
        $byMinor = [];
        foreach ($ranges as $range) {
            foreach (self::splitByMinor($range) as $minor => $piece) {
                $byMinor[$minor][] = $piece;
            }
        }
        ksort($byMinor, SORT_NATURAL);

        return $byMinor;
    }

    /**
     * Branch ranges for a fix listed in a changelog release: every release of
     * that branch before the fixing one is affected.
     *
     * @param list<string> $fixedVersions releases (any branches) that shipped the fix
     * @return array<string, list<Range>>
     */
    public static function rangesFromFixes(array $fixedVersions): array
    {
        $latest = [];
        foreach ($fixedVersions as $version) {
            $minor = self::minor($version);
            // A follow-up fix in the same branch supersedes the first.
            if (!isset($latest[$minor]) || version_compare($version, $latest[$minor], '>')) {
                $latest[$minor] = $version;
            }
        }
        ksort($latest, SORT_NATURAL);

        return array_map(static fn(string $fixed): array => [['<' => $fixed]], $latest);
    }

    /**
     * The best CVSS base score in an NVD CVE 2.0 response: v3.1, then v4.0,
     * then v3.0, preferring NVD's own (Primary) assessment.
     *
     * @param array<string, mixed> $response decoded `cves/2.0` JSON
     */
    public static function nvdScore(array $response): ?float
    {
        /** @var array<string, mixed> $metrics */
        $metrics = $response['vulnerabilities'][0]['cve']['metrics'] ?? [];
        foreach (['cvssMetricV31', 'cvssMetricV40', 'cvssMetricV30'] as $family) {
            $candidates = $metrics[$family] ?? [];
            if (!is_array($candidates) || $candidates === []) {
                continue;
            }
            usort($candidates, static fn(array $a, array $b): int => ($b['type'] === 'Primary') <=> ($a['type'] === 'Primary'));
            $score = $candidates[0]['cvssData']['baseScore'] ?? null;
            if (is_int($score) || is_float($score)) {
                return (float) $score;
            }
        }

        return null;
    }

    /**
     * Best-effort vulnerability type from CWE ids and the title; null when
     * nothing is clear. Curated (LLM-reviewed) types always win over this.
     *
     * @param list<string> $cwes e.g. `CWE-125`
     */
    public static function classify(array $cwes, string $title): ?string
    {
        $rules = [
            'RCE' => ['cwes' => ['CWE-78', 'CWE-94', 'CWE-95', 'CWE-98', 'CWE-502'], 'words' => ['remote code execution', 'rce', 'arbitrary code', 'command injection']],
            'Privilege Escalation' => ['cwes' => ['CWE-269', 'CWE-250', 'CWE-266'], 'words' => ['privilege escalation', 'privilege']],
            'SQL Injection' => ['cwes' => ['CWE-89'], 'words' => ['sql injection']],
            'XSS' => ['cwes' => ['CWE-79'], 'words' => ['xss', 'cross-site scripting']],
            'DoS' => ['cwes' => ['CWE-400', 'CWE-674', 'CWE-835', 'CWE-476', 'CWE-770', 'CWE-1333'], 'words' => ['denial of service', 'dos', 'infinite loop', 'unbounded recursion', 'null pointer', 'null dereference', 'crash', 'segfault']],
            'Memory Leak' => ['cwes' => ['CWE-401', 'CWE-772', 'CWE-125', 'CWE-126', 'CWE-908'], 'words' => ['memory leak', 'information leak of memory', 'overread', 'over-read', 'out-of-bounds read', 'out of bounds read', 'uninitialized']],
            'Memory Corruption' => ['cwes' => ['CWE-787', 'CWE-120', 'CWE-121', 'CWE-122', 'CWE-416', 'CWE-415', 'CWE-190', 'CWE-191', 'CWE-119'], 'words' => ['buffer overflow', 'use-after-free', 'use after free', 'heap overflow', 'out-of-bounds write', 'integer overflow', 'memory corruption', 'double free']],
            'Security Bypass' => ['cwes' => ['CWE-287', 'CWE-290', 'CWE-863', 'CWE-639', 'CWE-1390'], 'words' => ['bypass']],
            'Information Disclosure' => ['cwes' => ['CWE-200', 'CWE-201', 'CWE-209', 'CWE-522', 'CWE-319'], 'words' => ['credential leak', 'information disclosure', 'leaks']],
        ];
        // A title that names the impact outright ("RCE via …") outranks the
        // weakness class (a memory-corruption CWE is only the mechanism).
        foreach (['RCE', 'SQL Injection', 'XSS', 'Privilege Escalation'] as $type) {
            if (self::titleMentions($title, $rules[$type]['words'])) {
                return $type;
            }
        }
        foreach ($rules as $type => $rule) {
            if (array_intersect($cwes, $rule['cwes']) !== []) {
                return $type;
            }
        }
        foreach ($rules as $type => $rule) {
            if (self::titleMentions($title, $rule['words'])) {
                return $type;
            }
        }

        return null;
    }

    /** @param list<string> $words */
    private static function titleMentions(string $title, array $words): bool
    {
        foreach ($words as $word) {
            if (preg_match('/(?<![a-z])' . preg_quote($word, '/') . '(?![a-z])/i', $title) === 1) {
                return true;
            }
        }

        return false;
    }

    /** `major.minor` of a version string. */
    public static function minor(string $version): string
    {
        $parts = explode('.', $version);

        return $parts[0] . '.' . ($parts[1] ?? '0');
    }

    /** @return array{ghsa: list<string>, cve: list<string>} */
    private static function subjectIds(string $text): array
    {
        $open = strpos($text, '(');
        $head = $open === false ? $text : substr($text, 0, $open);
        preg_match_all('/' . self::GHSA . '/', $head, $ghsa);
        preg_match_all('/' . self::CVE . '/', $head, $leadCves);
        $trailing = [];
        if (preg_match('/\(\s*((?:' . self::CVE . '(?:\s*(?:,|and)\s*)?)+)\)\.?\s*$/', $text, $m) === 1) {
            preg_match_all('/' . self::CVE . '/', $m[1], $found);
            $trailing = $found[0];
        }

        return [
            'ghsa' => array_values(array_unique($ghsa[0])),
            'cve' => array_values(array_unique([...$leadCves[0], ...$trailing])),
        ];
    }

    private static function plain(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    private static function fullVersion(string $version): string
    {
        return substr_count($version, '.') === 1 ? $version . '.0' : $version;
    }

    /**
     * @param Range $range
     * @return array<string, Range>
     */
    private static function splitByMinor(array $range): array
    {
        $lowOp = self::firstOperator($range, ['>=', '>']);
        $highOp = self::firstOperator($range, ['<', '<=']);
        if ($lowOp === null || $highOp === null || self::minor($range[$lowOp]) === self::minor($range[$highOp])) {
            $anchor = $range[$highOp ?? $lowOp ?? '='] ?? (string) reset($range);

            return [self::minor($anchor) => $range];
        }
        [$lowMajor, $lowMinor] = array_map('intval', explode('.', self::minor($range[$lowOp])));
        [$highMajor, $highMinor] = array_map('intval', explode('.', self::minor($range[$highOp])));
        if ($lowMajor !== $highMajor) {
            return [
                self::minor($range[$lowOp]) => [$lowOp => $range[$lowOp]],
                self::minor($range[$highOp]) => [$highOp => $range[$highOp]],
            ];
        }
        $split = [self::minor($range[$lowOp]) => [$lowOp => $range[$lowOp]]];
        for ($minor = $lowMinor + 1; $minor < $highMinor; $minor++) {
            $split["{$lowMajor}.{$minor}"] = ['>=' => "{$lowMajor}.{$minor}.0"];
        }
        $split[self::minor($range[$highOp])] = [$highOp => $range[$highOp]];

        return $split;
    }

    /**
     * The first of `$operators` the range carries, or null when it has none.
     *
     * @param Range $range
     * @param list<string> $operators in order of preference
     */
    private static function firstOperator(array $range, array $operators): ?string
    {
        foreach ($operators as $operator) {
            if (isset($range[$operator])) {
                return $operator;
            }
        }

        return null;
    }
}
