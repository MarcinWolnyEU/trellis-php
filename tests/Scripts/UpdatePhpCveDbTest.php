<?php

declare(strict_types=1);

use Trellis\Scripts\HttpFetch;
use Trellis\Scripts\PhpCveParsers;
use Trellis\Scripts\UpdatePhpCveDb;
use Trellis\Support\Json;

require_once __DIR__ . '/../../scripts/security/update-php-cve-db.php';

/** A ChangeLog-8 fragment shaped like php.net's (closing </li> is optional there). */
function cveChangelog(): string
{
    $release = static fn(string $version, string $date, string $items): string => "<section class=\"version\" id=\"{$version}\"><!-- {{{ {$version} -->\n"
        . "<h3>Version {$version}</h3>\n<b><time class='releasedate' datetime='{$date}'>x</time></b>\n<ul><li>Core:\n<ul>\n{$items}</ul></li>\n<!-- }}} --></section>\n";

    return '<h1>PHP 8 ChangeLog</h1>'
        . $release('8.5.12', '2026-10-22', '  <li>Fixed <a href="https://github.com/php/php-src/security/advisories/GHSA-w8hw-w9fx-j79w">GHSA-w8hw-w9fx-j79w</a>, <a href="x">GHSA-6wmf-4rv5-p3rp</a> (Avoid state corruption via bailout).' . "\n"
            . '  <li>Fixed bug GH-1 (not security).</li>' . "\n"
            . '  <li>Fixed <a href="x">GHSA-7875-c8px-7q5f</a> (Out-of-bounds read in the HTTP stream wrapper). (CVE-2026-93682)</li>' . "\n")
        . $release('8.5.0RC1', '2025-10-01', '  <li>Fixed CVE-2025-99999 (RC only).</li>' . "\n")
        . $release('8.3.36', '2026-10-22', '  <li>Fixed <a href="x">GHSA-w8hw-w9fx-j79w</a>, <a href="x">GHSA-6wmf-4rv5-p3rp</a> (Avoid state corruption via bailout).</li>' . "\n"
            . '  <li>Fixed CVE-2026-44927 (In uriparser before 1.0.2, pointer difference truncation).</li>' . "\n"
            . '  <li>Fixed bug GHSA-wpj3-hf5j-x4v4 (cookie bypass due to partial CVE-2022-31629 fix). (CVE-2024-2756)</li>' . "\n")
        . $release('8.0.1', '2021-01-07', '  <li>Fixed bug <a href="https://bugs.php.net/77423">#77423</a> (FILTER_VALIDATE_URL accepts URLs with invalid userinfo). (CVE-2020-7071)</li>' . "\n"
            . '  <li>Fixed bug #81026 (PHP-FPM oob R/W) (CVE-2021-21703).</li>' . "\n");
}

/** A GitHub advisory as the REST API returns it. */
function cveAdvisory(string $ghsa, ?string $cve, array $ranges, array $extra = []): array
{
    return [
        'ghsa_id' => $ghsa,
        'cve_id' => $cve,
        'summary' => "summary of {$ghsa}",
        'severity' => 'medium',
        'published_at' => '2026-09-24T10:07:25Z',
        'html_url' => "https://github.com/php/php-src/security/advisories/{$ghsa}",
        'vulnerabilities' => array_map(static fn(string $r): array => ['vulnerable_version_range' => $r], $ranges),
        'cvss_severities' => ['cvss_v3' => ['score' => 5.3], 'cvss_v4' => ['score' => null]],
        'cwe_ids' => ['CWE-125'],
        ...$extra,
    ];
}

function cveByKey(array $document, string $key): array
{
    foreach ($document['entries'] as $entry) {
        if (($entry['cve'] ?? $entry['ghsa']) === $key) {
            return $entry;
        }
    }

    throw new RuntimeException("no entry {$key}");
}

describe('PhpCveParsers::changelogFixes', function () {
    test('finds GHSA and CVE subjects, skipping non-security bullets and pre-releases', function () {
        $fixes = PhpCveParsers::changelogFixes(cveChangelog());
        $summary = array_map(static fn(array $f): string => $f['version'] . ' ' . implode('+', [...$f['ghsa'], ...$f['cve']]), $fixes);

        expect($summary)->toContain('8.5.12 GHSA-w8hw-w9fx-j79w+GHSA-6wmf-4rv5-p3rp')
            ->and($summary)->toContain('8.5.12 GHSA-7875-c8px-7q5f+CVE-2026-93682')
            ->and($summary)->toContain('8.3.36 CVE-2026-44927')
            ->and($summary)->toContain('8.0.1 CVE-2020-7071')
            ->and($summary)->toContain('8.0.1 CVE-2021-21703')
            ->and(implode("\n", $summary))->not->toContain('CVE-2025-99999');
    });

    test('ignores a CVE that is merely mentioned in a description', function () {
        $fixes = PhpCveParsers::changelogFixes(cveChangelog());
        $cookie = array_values(array_filter($fixes, static fn(array $f): bool => in_array('GHSA-wpj3-hf5j-x4v4', $f['ghsa'], true)));

        expect($cookie[0]['cve'])->toBe(['CVE-2024-2756']);
    });

    test('reads release dates', function () {
        expect(PhpCveParsers::changelogFixes(cveChangelog())[0]['date'])->toBe('2026-10-22');
    });

    test('derives a readable name from the bullet', function () {
        expect(PhpCveParsers::changelogName('Fixed GHSA-7875-c8px-7q5f (Out-of-bounds read in the HTTP wrapper). (CVE-2026-93682)'))->toBe('Out-of-bounds read in the HTTP wrapper')
            ->and(PhpCveParsers::changelogName('Fixed CVE-2026-44927 (In uriparser before 1.0.2, pointer truncation).'))->toBe('In uriparser before 1.0.2, pointer truncation')
            ->and(PhpCveParsers::changelogName('Fixed bug #77423 (FILTER_VALIDATE_URL accepts invalid userinfo). (CVE-2020-7071)'))->toBe('FILTER_VALIDATE_URL accepts invalid userinfo')
            ->and(PhpCveParsers::changelogName('Upgrade libgd. (CVE-2026-9672)'))->toBe('Upgrade libgd');
    });
});

describe('PhpCveParsers::normalizeRange', function () {
    test('keeps single bounds with or without a space', function () {
        expect(PhpCveParsers::normalizeRange('< 8.2.35'))->toBe(['8.2' => [['<' => '8.2.35']]])
            ->and(PhpCveParsers::normalizeRange('<8.4.26'))->toBe(['8.4' => [['<' => '8.4.26']]])
            ->and(PhpCveParsers::normalizeRange('<=8.0.27'))->toBe(['8.0' => [['<=' => '8.0.27']]])
            ->and(PhpCveParsers::normalizeRange('8.3.6'))->toBe(['8.3' => [['=' => '8.3.6']]]);
    });

    test('joins a lower and upper bound into one range', function () {
        expect(PhpCveParsers::normalizeRange('> 8.1.11, < 8.1.28'))->toBe(['8.1' => [['>' => '8.1.11', '<' => '8.1.28']]])
            ->and(PhpCveParsers::normalizeRange('>=8.2.0, <=8.2.2'))->toBe(['8.2' => [['>=' => '8.2.0', '<=' => '8.2.2']]]);
    });

    test('splits comma-separated spans per branch', function () {
        $ranges = PhpCveParsers::normalizeRange('7.3.27 - 7.3.33, 7.4.15 - 7.4.33, 8.3.0 - 8.3.7');

        expect($ranges)->toBe([
            '7.3' => [['>=' => '7.3.27', '<=' => '7.3.33']],
            '7.4' => [['>=' => '7.4.15', '<=' => '7.4.33']],
            '8.3' => [['>=' => '8.3.0', '<=' => '8.3.7']],
        ]);
    });

    test('splits a range that crosses branches', function () {
        expect(PhpCveParsers::normalizeRange('>= 8.0.5, < 8.2.3'))->toBe([
            '8.0' => [['>=' => '8.0.5']],
            '8.1' => [['>=' => '8.1.0']],
            '8.2' => [['<' => '8.2.3']],
        ]);
    });

    test('ignores text it cannot read', function () {
        expect(PhpCveParsers::normalizeRange(''))->toBe([])
            ->and(PhpCveParsers::normalizeRange('all versions'))->toBe([]);
    });
});

describe('PhpCveParsers helpers', function () {
    test('treats every release before the latest fix in a branch as affected', function () {
        expect(PhpCveParsers::rangesFromFixes(['8.3.36', '8.2.35', '8.3.40', '8.0.1']))->toBe([
            '8.0' => [['<' => '8.0.1']],
            '8.2' => [['<' => '8.2.35']],
            '8.3' => [['<' => '8.3.40']],
        ]);
    });

    test('prefers the NVD primary v3.1 score, then v4.0', function () {
        $metric = static fn(string $type, float $score): array => [['type' => $type, 'cvssData' => ['baseScore' => $score]]];
        $both = ['vulnerabilities' => [['cve' => ['metrics' => [
            'cvssMetricV40' => $metric('Primary', 9.2),
            'cvssMetricV31' => [...$metric('Secondary', 6.0), ...$metric('Primary', 5.3)],
        ]]]]];
        $only40 = ['vulnerabilities' => [['cve' => ['metrics' => ['cvssMetricV40' => $metric('Secondary', 9.2)]]]]];

        expect(PhpCveParsers::nvdScore($both))->toBe(5.3)
            ->and(PhpCveParsers::nvdScore($only40))->toBe(9.2)
            ->and(PhpCveParsers::nvdScore(['vulnerabilities' => []]))->toBeNull();
    });

    test('classifies by CWE first, then by title keywords', function () {
        expect(PhpCveParsers::classify(['CWE-125'], 'whatever'))->toBe('Memory Leak')
            ->and(PhpCveParsers::classify(['CWE-476'], 'whatever'))->toBe('DoS')
            ->and(PhpCveParsers::classify([], 'Heap buffer overflow in foo()'))->toBe('Memory Corruption')
            ->and(PhpCveParsers::classify([], 'SQL injection via backslash'))->toBe('SQL Injection')
            ->and(PhpCveParsers::classify(['CWE-416'], 'RCE via OOM corruption'))->toBe('RCE')
            ->and(PhpCveParsers::classify([], 'Resource handling cleanup'))->toBeNull();
    });
});

describe('UpdatePhpCveDb::build', function () {
    $advisories = fn(): array => [
        cveAdvisory('GHSA-7875-c8px-7q5f', 'CVE-2026-93682', ['< 8.3.35', '< 8.5.11'], ['summary' => 'Out-of-bounds read in the HTTP stream wrapper']),
        cveAdvisory('GHSA-w8hw-w9fx-j79w', null, ['< 8.3.36'], ['severity' => 'critical', 'cvss_severities' => ['cvss_v3' => ['score' => null], 'cvss_v4' => ['score' => null]]]),
    ];
    $noScore = static fn(string $cve): ?float => null;

    test('merges advisories with the changelog into one entry per vulnerability', function () use ($advisories, $noScore) {
        $document = UpdatePhpCveDb::build([], $advisories(), cveChangelog(), [], $noScore)['document'];
        $http = cveByKey($document, 'CVE-2026-93682');

        expect($document['count'])->toBe(count($document['entries']))
            ->and($http['ghsa'])->toBe('GHSA-7875-c8px-7q5f')
            ->and($http['severity'])->toBe(5.3)
            ->and($http['affected'])->toBe([
                '8.3' => [['<' => '8.3.35']],
                '8.5' => [['<' => '8.5.11']],
            ])
            ->and($document['latestPublished'])->toBe('2026-10-22');
    });

    test('adds changelog-only CVEs with their fix releases as upper bounds', function () use ($advisories, $noScore) {
        $document = UpdatePhpCveDb::build([], $advisories(), cveChangelog(), [], $noScore)['document'];

        expect(cveByKey($document, 'CVE-2020-7071')['affected'])->toBe(['8.0' => [['<' => '8.0.1']]])
            ->and(cveByKey($document, 'CVE-2020-7071')['published'])->toBe('2021-01-07')
            ->and(cveByKey($document, 'CVE-2026-44927')['name'])->toBe('In uriparser before 1.0.2, pointer difference truncation');
    });

    test('lets the advisory win per branch but fills in branches it omits from the changelog', function () use ($advisories, $noScore) {
        $document = UpdatePhpCveDb::build([], $advisories(), cveChangelog(), [], $noScore)['document'];

        // The advisory says <8.3.36; the changelog adds 8.5 (fixed in 8.5.12).
        expect(cveByKey($document, 'GHSA-w8hw-w9fx-j79w')['affected'])->toBe([
            '8.3' => [['<' => '8.3.36']],
            '8.5' => [['<' => '8.5.12']],
        ]);
    });

    test('drops the advisory severity bucket once a score exists', function () use ($advisories, $noScore) {
        $entry = cveByKey(UpdatePhpCveDb::build([], $advisories(), cveChangelog(), [], $noScore)['document'], 'CVE-2026-93682');

        expect($entry['severity'])->toBe(5.3)
            ->and($entry)->not->toHaveKey('severityRating');
    });

    test('falls back to the advisory severity bucket when nothing is scored', function () use ($advisories, $noScore) {
        $entry = cveByKey(UpdatePhpCveDb::build([], $advisories(), cveChangelog(), [], $noScore)['document'], 'GHSA-w8hw-w9fx-j79w');

        expect($entry)->not->toHaveKey('severity')
            ->and($entry['severityRating'])->toBe('Critical');
    });

    test('scores unscored CVEs via NVD and drops the bucket once a number exists', function () use ($advisories) {
        $asked = [];
        $score = function (string $cve) use (&$asked): ?float {
            $asked[] = $cve;

            return 9.2;
        };
        $document = UpdatePhpCveDb::build([], $advisories(), cveChangelog(), [], $score)['document'];

        expect($asked)->not->toContain('CVE-2026-93682')
            ->and($asked)->toContain('CVE-2020-7071')
            ->and(cveByKey($document, 'CVE-2020-7071')['severity'])->toBe(9.2);
    });

    test('keeps previously fetched scores without asking NVD again', function () use ($advisories) {
        $first = UpdatePhpCveDb::build([], $advisories(), cveChangelog(), [], static fn(string $cve): ?float => 7.5);
        $asked = [];
        $second = UpdatePhpCveDb::build($first['document'], [], cveChangelog(), [], function (string $cve) use (&$asked): ?float {
            $asked[] = $cve;

            return 1.0;
        });

        expect($asked)->toBe([])
            ->and(cveByKey($second['document'], 'CVE-2020-7071')['severity'])->toBe(7.5)
            ->and($second['added'])->toBe([]);
    });

    test('keeps a cached NVD score when the advisory is re-fetched without one', function () {
        $bare = [cveAdvisory('GHSA-aaaa-bbbb-cccc', 'CVE-2026-1', ['< 8.3.1'], ['cvss_severities' => ['cvss_v3' => ['score' => null], 'cvss_v4' => ['score' => null]]])];
        $first = UpdatePhpCveDb::build([], $bare, cveChangelog(), [], static fn(string $cve): ?float => 8.1);
        $asked = [];
        $second = UpdatePhpCveDb::build($first['document'], $bare, cveChangelog(), [], function (string $cve) use (&$asked): ?float {
            $asked[] = $cve;

            return 1.0;
        });

        expect($asked)->not->toContain('CVE-2026-1')
            ->and(cveByKey($second['document'], 'CVE-2026-1')['severity'])->toBe(8.1);
    });

    test('is idempotent: rebuilding from its own output changes nothing', function () use ($advisories, $noScore) {
        $first = UpdatePhpCveDb::build([], $advisories(), cveChangelog(), [], $noScore)['document'];
        $second = UpdatePhpCveDb::build(Json::decode(Json::encode($first)), [], cveChangelog(), [], $noScore)['document'];

        expect(Json::pretty($second))->toBe(Json::pretty($first));
    });

    test('prefers curated type and common name over the heuristic', function () use ($advisories, $noScore) {
        $curation = ['CVE-2026-93682' => ['type' => 'RCE', 'commonName' => 'Redirect Reaper']];
        $document = UpdatePhpCveDb::build([], $advisories(), cveChangelog(), $curation, $noScore)['document'];
        $curated = cveByKey($document, 'CVE-2026-93682');
        $other = cveByKey($document, 'CVE-2020-7071');

        expect($curated['type'])->toBe('RCE')
            ->and($curated['commonName'])->toBe('Redirect Reaper')
            ->and($curated['classification'])->toBe('curated')
            ->and($other)->not->toHaveKey('commonName');
    });

    test('lists new uncurated entries so a reviewer can curate them', function () use ($advisories, $noScore) {
        $result = UpdatePhpCveDb::build([], $advisories(), cveChangelog(), ['CVE-2020-7071' => ['commonName' => 'x']], $noScore);

        expect($result['needsCuration'])->not->toContain('CVE-2020-7071')
            ->and($result['needsCuration'])->toContain('CVE-2021-21703');
    });

    test('orders entries newest first and encodes empty ranges as an object', function () use ($noScore) {
        $document = UpdatePhpCveDb::build([], [cveAdvisory('GHSA-aaaa-bbbb-cccc', null, ['unreadable'])], cveChangelog(), [], $noScore)['document'];

        $dates = array_column($document['entries'], 'published');
        $sorted = $dates;
        rsort($sorted);

        expect($dates)->toBe($sorted)
            ->and($document['entries'][0]['published'])->toBe('2026-10-22')
            ->and(Json::encode(cveByKey($document, 'GHSA-aaaa-bbbb-cccc')['affected']))->toBe('{}');
    });

    test('refuses to wipe the database when the changelog parses to nothing', function () use ($advisories, $noScore) {
        expect(fn() => UpdatePhpCveDb::build([], $advisories(), '<html>redesigned</html>', [], $noScore))
            ->toThrow(RuntimeException::class, 'ChangeLog-8 yielded no security fixes');
    });
});

describe('UpdatePhpCveDb::fetchAdvisories', function () {
    test('follows pagination and stops once a page is older than the cut-off', function () {
        $pages = [
            UpdatePhpCveDb::ADVISORIES_URL => [[['published_at' => '2026-09-01T00:00:00Z']], ['Link: <https://api.github.com/p2>; rel="next"']],
            'https://api.github.com/p2' => [[['published_at' => '2026-03-01T00:00:00Z']], ['Link: <https://api.github.com/p3>; rel="next"']],
            'https://api.github.com/p3' => [[['published_at' => '2020-01-01T00:00:00Z']], []],
        ];
        $seen = [];
        $fetch = function (string $url, array $headers) use ($pages, &$seen): array {
            $seen[] = $url;

            return ['body' => Json::encode($pages[$url][0]), 'headers' => $pages[$url][1]];
        };

        $incremental = UpdatePhpCveDb::fetchAdvisories($fetch, '2026-06-01', 'token');
        $everything = UpdatePhpCveDb::fetchAdvisories($fetch, null, null);

        expect($incremental)->toHaveCount(2)
            ->and($everything)->toHaveCount(3)
            ->and(count($seen))->toBe(5);
    });

    test('sends the token only when one is given', function () {
        $sent = [];
        $fetch = function (string $url, array $headers) use (&$sent): array {
            $sent[] = $headers;

            return ['body' => '[]', 'headers' => []];
        };
        UpdatePhpCveDb::fetchAdvisories($fetch, null, 'secret');
        UpdatePhpCveDb::fetchAdvisories($fetch, null, null);

        expect($sent[0]['Authorization'])->toBe('Bearer secret')
            ->and($sent[1])->not->toHaveKey('Authorization');
    });

    test('refuses a pagination link on another host before sending the token there (hardening)', function () {
        $sent = [];
        $fetch = function (string $url, array $headers) use (&$sent): array {
            $sent[] = $url;

            return ['body' => Json::encode([['published_at' => '2026-09-01T00:00:00Z']]), 'headers' => ['Link: <https://evil.example/p2>; rel="next"']];
        };
        expect(fn() => UpdatePhpCveDb::fetchAdvisories($fetch, null, 'secret'))
            ->toThrow(RuntimeException::class, 'refusing a pagination link outside https://api.github.com/');
        expect($sent)->toBe([UpdatePhpCveDb::ADVISORIES_URL]);
    });

    test('sends an Authorization header only to the GitHub API and follows no redirect with a credential (hardening)', function () {
        [$api, $apiCredentialed] = HttpFetch::headerLines('https://api.github.com/repos/x', ['Authorization' => 'Bearer s', 'Accept' => 'a']);
        [$other, $otherCredentialed] = HttpFetch::headerLines('https://www.php.net/ChangeLog-8.php', ['Authorization' => 'Bearer s', 'Accept' => 'a']);
        [$nvd, $nvdCredentialed] = HttpFetch::headerLines('https://services.nvd.nist.gov/rest/json/cves/2.0', ['apiKey' => 'k']);
        expect($api)->toContain('Authorization: Bearer s')
            ->and($apiCredentialed)->toBeTrue()
            ->and(implode("\n", $other))->not->toContain('Authorization')
            ->and($other)->toContain('Accept: a')
            ->and($otherCredentialed)->toBeFalse()
            ->and($nvd)->toContain('apiKey: k')
            ->and($nvdCredentialed)->toBeTrue();
    });

    test('accepts only CVE and GHSA ids before anything is written or printed (hardening)', function () {
        UpdatePhpCveDb::assertIds(['CVE-2024-4577', 'GHSA-3qgc-jrrr-25jv']);
        expect(fn() => UpdatePhpCveDb::assertIds(["CVE-2024-1\nEOF\nevil=1"]))->toThrow(RuntimeException::class, 'not a CVE or GHSA id')
            ->and(fn() => UpdatePhpCveDb::assertIds(["CVE-2024-12345\n"]))->toThrow(RuntimeException::class)
            ->and(fn() => UpdatePhpCveDb::assertIds(['GHSA-xxxx-yyyy-zzzz <!--']))->toThrow(RuntimeException::class);
    });

    test('derives the incremental cut-off from the newest entry with an overlap', function () {
        expect(UpdatePhpCveDb::sinceDate(['latestPublished' => '2026-10-22']))->toBe('2026-08-23')
            ->and(UpdatePhpCveDb::sinceDate([]))->toBeNull();
    });

    test('reads the next page link from response headers', function () {
        expect(HttpFetch::nextLink(['HTTP/2 200', 'link: <https://x/2>; rel="next", <https://x/9>; rel="last"']))->toBe('https://x/2')
            ->and(HttpFetch::nextLink(['HTTP/2 200']))->toBeNull();
    });
});

describe('UpdatePhpCveDb::nvdScorer', function () {
    test('returns the score and tolerates a failing lookup', function () {
        $fetch = static fn(string $url, array $headers): array => str_contains($url, 'CVE-2020-1')
            ? ['body' => Json::encode(['vulnerabilities' => [['cve' => ['metrics' => ['cvssMetricV31' => [['type' => 'Primary', 'cvssData' => ['baseScore' => 7.5]]]]]]]]), 'headers' => []]
            : throw new RuntimeException('HTTP 503');
        $warnings = [];
        $score = UpdatePhpCveDb::nvdScorer($fetch, 'key', function (string $message) use (&$warnings): void {
            $warnings[] = $message;
        });
        // The documented 0.7 s keyed pause applies between lookups.
        $first = $score('CVE-2020-1');
        $second = $score('CVE-2020-2');

        expect($first)->toBe(7.5)
            ->and($second)->toBeNull()
            ->and($warnings)->toBe(['nvd: CVE-2020-2 skipped (HTTP 503)']);
    });
});
