<?php

declare(strict_types=1);

use Trellis\Scripts\UpdatePhpLifetimes;

require_once __DIR__ . '/../../scripts/security/update-php-lifetimes.php';

/** A supported-versions page: one table row per [branch, initial, active, security]. */
function supportedPage(array $rows): string
{
    $body = '';
    foreach ($rows as [$branch, $initial, $active, $security]) {
        $body .= "<tr class=\"security\"><td><a href=\"/downloads.php#v{$branch}.1\">{$branch}</a></td>"
            . "<td>{$initial}</td><td><em>2 years ago</em></td><td>{$active}</td><td><em>in 1 month</em></td><td>{$security}</td><td>in 2 years</td></tr>\n";
    }

    return "<h3>Currently Supported Versions</h3>\n<table class=\"standard\"><thead><tr><th>Branch</th></tr></thead><tbody>\n{$body}</tbody></table>\n"
        . '<table class="standard"><tbody><tr><td>Active support</td></tr></tbody></table>';
}

function eolPage(array $rows): string
{
    $body = '';
    foreach ($rows as [$branch, $date]) {
        $body .= "<tr><td>{$branch}</td><td>\n{$date}<br/><em>(10 months ago)</em></td><td><a href=\"/releases#{$branch}.9\">{$branch}.9</a></td></tr>\n";
    }

    return "<table class=\"standard\"><thead><tr><th>Branch</th></tr></thead><tbody>{$body}</tbody></table>";
}

describe('UpdatePhpLifetimes::parseSupported', function () {
    test('reads branch, initial release, active support and security support dates', function () {
        $page = supportedPage([['8.2', '8 Dec 2022', '31 Dec 2024', '31 Dec 2026'], ['5.6 *', '28 Aug 2014', '31 Dec 2016', '31 Dec 2018']]);

        expect(UpdatePhpLifetimes::parseSupported($page))->toBe([
            '8.2' => ['initialRelease' => '2022-12-08', 'activeSupport' => '2024-12-31', 'eol' => '2026-12-31'],
            '5.6' => ['initialRelease' => '2014-08-28', 'activeSupport' => '2016-12-31', 'eol' => '2018-12-31'],
        ]);
    });

    test('ignores the legend table and pages without the supported table', function () {
        expect(UpdatePhpLifetimes::parseSupported('<html>nothing</html>'))->toBe([])
            ->and(UpdatePhpLifetimes::parseSupported(supportedPage([])))->toBe([]);
    });
});

describe('UpdatePhpLifetimes::parseEol', function () {
    test('reads the end-of-life date per branch', function () {
        expect(UpdatePhpLifetimes::parseEol(eolPage([['8.1', '31 Dec 2025'], ['7.4', '28 Nov 2022']])))
            ->toBe(['8.1' => '2025-12-31', '7.4' => '2022-11-28']);
    });
});

describe('UpdatePhpLifetimes::build', function () {
    $life = static fn(string $initial, string $active, string $eol): array => ['initialRelease' => $initial, 'activeSupport' => $active, 'eol' => $eol];

    test('lets newer sources override older ones and eol.php override planned dates', function () use ($life) {
        $snapshot = ['8.1' => $life('2021-11-25', '2023-11-25', '2024-11-25')];
        $live = ['8.2' => $life('2022-12-08', '2024-12-31', '2026-12-31')];

        $versions = UpdatePhpLifetimes::build([], [$snapshot, $live], ['8.1' => '2025-12-31'])['versions'];

        expect($versions['8.1'])->toBe($life('2021-11-25', '2023-11-25', '2025-12-31'))
            ->and($versions['8.2']['eol'])->toBe('2026-12-31');
    });

    test('keeps cached branches that no source lists any more', function () use ($life) {
        $base = ['7.4' => $life('2019-11-28', '2021-11-28', '2022-11-28')];

        $versions = UpdatePhpLifetimes::build($base, [['8.2' => $life('2022-12-08', '2024-12-31', '2026-12-31')]], [])['versions'];

        expect(array_keys($versions))->toBe(['7.4', '8.2']);
    });

    test('drops branches older than 5.4 and branches missing a date, sorting naturally', function () use ($life) {
        $page = [
            '5.3' => $life('2009-06-30', '2011-06-30', '2014-08-14'),
            '8.10' => $life('2030-01-01', '2032-01-01', '2034-01-01'),
            '8.9' => $life('2029-01-01', '2031-01-01', '2033-01-01'),
            '5.4' => $life('2012-03-01', '2014-09-14', '2015-09-03'),
        ];

        $versions = UpdatePhpLifetimes::build([], [$page], ['4.4' => '2008-08-07', '9.9' => '2040-01-01'])['versions'];

        expect(array_keys($versions))->toBe(['5.4', '8.9', '8.10']);
    });

    test('stamps the schema version and sources', function () {
        $document = UpdatePhpLifetimes::build([], [], []);

        expect($document['schemaVersion'])->toBe(1)
            ->and($document['sources'])->toContain(UpdatePhpLifetimes::LIVE_URL)
            ->and($document['sources'])->toContain(UpdatePhpLifetimes::SNAPSHOT_URLS[0]);
    });
});
