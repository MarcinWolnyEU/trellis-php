<?php

declare(strict_types=1);

namespace Trellis\Scripts;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Trellis\Support\Json;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../lib/ScriptSupport.php';
require_once __DIR__ . '/lib/HttpFetch.php';

/**
 * Regenerates the bundled PHP branch-lifetime database
 * `src/PhpSecurity/data/php-lifetimes.json` (no upstream peer — see
 * docs/php-security.md): for every branch from 5.4 on, its initial release,
 * the end of active support and the end of life (= end of security support).
 *
 * Sources, lowest to highest precedence:
 *  1. the existing database file (the cache);
 *  2. four archived php.net `supported-versions.php` snapshots (2014, 2016,
 *     2019, 2022) that still list branches the live page has dropped — only
 *     read on a first run or with `--backfill`, because history never changes;
 *  3. the live https://www.php.net/supported-versions.php;
 *  4. https://www.php.net/eol.php, whose end-of-life dates are the actual
 *     ones and so override any earlier (planned) date.
 *
 * CLI: php scripts/security/update-php-lifetimes.php [--backfill] [--dry-run] [--out FILE]
 *
 * @phpstan-type Lifetime array{initialRelease: string, activeSupport: string, eol: string}
 * @phpstan-type Fetch callable(string, array<string, string>): array{body: string, headers: list<string>}
 */
final class UpdatePhpLifetimes
{
    public const SCHEMA_VERSION = 1;
    public const MIN_BRANCH = '5.4';
    public const LIVE_URL = 'https://www.php.net/supported-versions.php';
    public const EOL_URL = 'https://www.php.net/eol.php';
    /** Archived copies of the supported-versions page, oldest first. */
    public const SNAPSHOT_URLS = [
        'https://web.archive.org/web/20141101020641/https://www.php.net/supported-versions.php',
        'https://web.archive.org/web/20161121053402/https://www.php.net/supported-versions.php',
        'https://web.archive.org/web/20190326020934/https://www.php.net/supported-versions.php',
        'https://web.archive.org/web/20220401152130/https://www.php.net/supported-versions.php',
    ];

    /**
     * Parse a supported-versions page: the "Currently Supported Versions"
     * table of branch / initial release / active support / security support.
     *
     * @return array<string, Lifetime>
     */
    public static function parseSupported(string $html): array
    {
        if (preg_match('#Currently Supported Versions.*?<tbody>(.*?)</tbody>#s', $html, $table) !== 1) {
            return [];
        }
        $rows = [];
        foreach (self::rows($table[1]) as $text) {
            $dates = self::dates($text);
            if (preg_match('/^(\d+\.\d+)\b/', $text, $branch) === 1 && count($dates) >= 3) {
                $rows[$branch[1]] = ['initialRelease' => $dates[0], 'activeSupport' => $dates[1], 'eol' => $dates[2]];
            }
        }

        return $rows;
    }

    /**
     * Parse eol.php: branch → actual end-of-life date.
     *
     * @return array<string, string>
     */
    public static function parseEol(string $html): array
    {
        if (preg_match('#<tbody>(.*?)</tbody>#s', $html, $table) !== 1) {
            return [];
        }
        $eol = [];
        foreach (self::rows($table[1]) as $text) {
            $dates = self::dates($text);
            if (preg_match('/^(\d+\.\d+)\b/', $text, $branch) === 1 && $dates !== []) {
                $eol[$branch[1]] = $dates[0];
            }
        }

        return $eol;
    }

    /**
     * Merge sources in precedence order into a document (branches below the
     * floor are dropped; a branch missing any of the three dates is dropped).
     *
     * @param array<string, Lifetime> $base
     * @param list<array<string, Lifetime>> $supportedPages oldest first, live page last
     * @param array<string, string> $eol
     * @return array<string, mixed>
     */
    public static function build(array $base, array $supportedPages, array $eol): array
    {
        $merged = $base;
        foreach ($supportedPages as $page) {
            foreach ($page as $branch => $life) {
                $merged[$branch] = [...($merged[$branch] ?? []), ...$life];
            }
        }
        foreach ($eol as $branch => $date) {
            if (isset($merged[$branch])) {
                $merged[$branch]['eol'] = $date;
            }
        }
        $versions = [];
        foreach ($merged as $branch => $life) {
            if (version_compare($branch, self::MIN_BRANCH, '>=') && isset($life['initialRelease'], $life['activeSupport'], $life['eol'])) {
                $versions[$branch] = [
                    'initialRelease' => $life['initialRelease'],
                    'activeSupport' => $life['activeSupport'],
                    'eol' => $life['eol'],
                ];
            }
        }
        uksort($versions, static fn(string $a, string $b): int => version_compare($a, $b));

        return [
            'schemaVersion' => self::SCHEMA_VERSION,
            'sources' => [self::LIVE_URL, self::EOL_URL, ...self::SNAPSHOT_URLS],
            'versions' => $versions,
        ];
    }

    /**
     * CLI entry: fetch, merge and write the database.
     *
     * @param list<string> $argv
     */
    public static function main(array $argv): int
    {
        $args = ScriptSupport::parseArgs($argv, ['--backfill' => 'bool', '--dry-run' => 'bool', '--out' => 'value']);
        $out = ScriptSupport::value($args, '--out') ?? dirname(__DIR__, 2) . '/src/PhpSecurity/data/php-lifetimes.json';
        $previous = is_file($out) ? ScriptSupport::readJson($out) : [];
        /** @var array<string, Lifetime> $base */
        $base = $previous['versions'] ?? [];
        $fetch = HttpFetch::get(...);

        $pages = ($base === [] || isset($args['--backfill'])) ? self::fetchSnapshots($fetch) : [];
        $live = self::parseSupported($fetch(self::LIVE_URL)['body']);
        $eol = self::parseEol($fetch(self::EOL_URL)['body']);
        if ($live === [] || $eol === []) {
            throw new RuntimeException('php.net supported-versions/eol pages yielded no rows — the page layout probably changed');
        }
        $pages[] = $live;

        $text = Json::pretty(self::build($base, $pages, $eol)) . "\n";
        $verdict = ScriptSupport::writeIfChanged($out, $text, isset($args['--dry-run']));
        fwrite(STDOUT, sprintf("php-lifetimes: %d branches, %s\n", count(Json::decode($text)['versions']), $verdict));

        return 0;
    }

    /**
     * The archived supported-versions pages, oldest first.
     *
     * @param callable(string): array{body: string, headers: list<string>} $fetch
     * @return list<array<string, Lifetime>>
     */
    private static function fetchSnapshots(callable $fetch): array
    {
        $pages = [];
        foreach (self::SNAPSHOT_URLS as $url) {
            $pages[] = self::parseSupported($fetch($url)['body']);
        }

        return $pages;
    }

    /** @return list<string> plain text of each table row */
    private static function rows(string $tbody): array
    {
        preg_match_all('#<tr\b[^>]*>(.*?)</tr>#s', $tbody, $matches);

        return array_map(
            static fn(string $row): string => trim((string) preg_replace(
                '/\s+/',
                ' ',
                html_entity_decode(strip_tags((string) preg_replace('#</t[dh]>|<br\s*/?>#i', ' ', $row)), ENT_QUOTES | ENT_HTML5),
            )),
            $matches[1],
        );
    }

    /** @return list<string> every `d Mon yyyy` date in the text, as `Y-m-d` */
    private static function dates(string $text): array
    {
        preg_match_all('/\b(\d{1,2} [A-Z][a-z]{2} \d{4})\b/', $text, $matches);
        $utc = new DateTimeZone('UTC');
        $dates = [];
        foreach ($matches[1] as $raw) {
            $date = DateTimeImmutable::createFromFormat('!j M Y', $raw, $utc);
            if ($date !== false) {
                $dates[] = $date->format('Y-m-d');
            }
        }

        return $dates;
    }
}

if (ScriptSupport::isMain(__FILE__)) {
    exit(UpdatePhpLifetimes::main(ScriptSupport::argv()));
}
