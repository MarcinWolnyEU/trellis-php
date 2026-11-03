<?php

declare(strict_types=1);

use Trellis\PhpSecurity\Advisory;
use Trellis\PhpSecurity\Matcher;

/** A minimal CVE entry; `$affected` maps a branch to its ranges. */
function advisoryCve(string $id, array $affected, array $extra = []): array
{
    $key = str_starts_with($id, 'GHSA') ? 'ghsa' : 'cve';

    return [$key => $id, 'affected' => $affected, 'name' => "name of {$id}", 'published' => '2026-01-01', ...$extra];
}

function advisoryLifetimes(): array
{
    return [
        '7.4' => ['initialRelease' => '2019-11-28', 'activeSupport' => '2021-11-28', 'eol' => '2022-11-28'],
        '8.2' => ['initialRelease' => '2022-12-08', 'activeSupport' => '2024-12-31', 'eol' => '2026-12-31'],
        '8.3' => ['initialRelease' => '2023-11-23', 'activeSupport' => '2025-12-31', 'eol' => '2027-12-31'],
        '8.4' => ['initialRelease' => '2024-11-21', 'activeSupport' => '2026-12-31', 'eol' => '2028-12-31'],
        '9.0' => ['initialRelease' => '2030-01-01', 'activeSupport' => '2032-01-01', 'eol' => '2034-01-01'],
    ];
}

function advisoryDay(string $date): DateTimeImmutable
{
    return new DateTimeImmutable("{$date} 12:00:00", new DateTimeZone('UTC'));
}

describe('Matcher', function () {
    test('selects only entries whose branch range contains the version', function () {
        $entries = [
            advisoryCve('CVE-2026-1', ['8.3' => [['<' => '8.3.20']]]),
            advisoryCve('CVE-2026-2', ['8.3' => [['<' => '8.3.10']]]),
            advisoryCve('CVE-2026-3', ['8.2' => [['<' => '8.2.99']]]),
        ];

        expect(array_column(Matcher::affecting($entries, '8.3.13'), 'cve'))->toBe(['CVE-2026-1'])
            ->and(Matcher::affecting($entries, 'garbage'))->toBe([]);
    });

    test('walks past chained fixes to the first unaffected release', function () {
        $entries = [
            advisoryCve('CVE-2026-1', ['8.3' => [['<' => '8.3.20']]]),
            advisoryCve('CVE-2026-2', ['8.3' => [['>=' => '8.3.20', '<=' => '8.3.22']]]),
        ];

        expect(Matcher::firstUnaffected($entries, '8.3.13'))->toBe('8.3.23');
    });

    test('reports no fix when an affecting range is open-ended', function () {
        expect(Matcher::firstUnaffected([advisoryCve('CVE-2026-1', ['8.3' => [['>=' => '8.3.0']]])], '8.3.13'))->toBeNull();
    });
});

describe('Advisory', function () {
    test('lists vulnerabilities grouped by severity, most severe first, with type and common name', function () {
        $fixed = ['8.3' => [['<' => '8.3.36']]];
        $cves = [
            advisoryCve('CVE-2026-10', $fixed, ['severity' => 5.3, 'name' => 'Redirect over-read', 'type' => 'Memory Leak']),
            advisoryCve('CVE-2026-11', $fixed, ['severity' => 9.2, 'name' => 'OOM corruption', 'commonName' => 'PHP2Shell', 'type' => 'RCE']),
            advisoryCve('GHSA-aaaa-bbbb-cccc', $fixed, ['severityRating' => 'High', 'name' => 'Header parser']),
            advisoryCve('CVE-2026-12', $fixed, ['severity' => 5.9, 'name' => 'Second medium']),
        ];

        $lines = Advisory::lines('8.3.13', advisoryDay('2026-11-03'), $cves, advisoryLifetimes());

        expect($lines)->toBe([
            'Found PHP 8.3.13 with security vulnerabilities:',
            '[Critical]',
            'CVE-2026-11 [RCE] PHP2Shell',
            '[High]',
            'GHSA-aaaa-bbbb-cccc Header parser',
            '[Medium]',
            'CVE-2026-12 Second medium, CVE-2026-10 [Memory Leak] Redirect over-read',
            '',
            'Update your version of PHP to 8.3.36',
        ]);
    });

    test('says nothing for a supported, unaffected version far from end of life', function () {
        $cves = [advisoryCve('CVE-2026-10', ['8.3' => [['<' => '8.3.10']]])];

        expect(Advisory::lines('8.3.13', advisoryDay('2026-11-03'), $cves, advisoryLifetimes()))->toBe([]);
    });

    test('recommends the oldest supported branch when the version is past end of life', function () {
        $cves = [advisoryCve('CVE-2026-10', ['8.2' => [['<' => '8.2.35']]], ['severity' => 7.5])];

        $lines = Advisory::lines('7.4.33', advisoryDay('2026-11-03'), $cves, advisoryLifetimes());

        expect($lines)->toBe([
            'Update your version of PHP to 8.2.35',
            'Your current version of PHP requires an update to 8.2 as 7.4 reached its end of life at 2022-11-28',
        ]);
    });

    test('combines vulnerabilities with the end-of-life recommendation', function () {
        $cves = [advisoryCve('CVE-2026-10', ['7.4' => [['<=' => '7.4.33']]], ['severity' => 9.8, 'name' => 'old bug'])];

        $lines = Advisory::lines('7.4.30', advisoryDay('2026-11-03'), $cves, advisoryLifetimes());

        expect($lines[0])->toBe('Found PHP 7.4.30 with security vulnerabilities:')
            ->and($lines[1])->toBe('[Critical]')
            ->and($lines)->toContain('Update your version of PHP to 8.2.0')
            ->and(end($lines))->toBe('Your current version of PHP requires an update to 8.2 as 7.4 reached its end of life at 2022-11-28');
    });

    test('warns when end of security support is under six months away', function () {
        $lines = Advisory::lines('8.2.20', advisoryDay('2026-11-03'), [], advisoryLifetimes());

        expect($lines)->toBe([
            'Please, prepare to update your PHP to 8.4 as your version 8.2 is about to reach its end of security updates in 58 days.',
        ]);
    });

    test('does not warn at exactly six months or beyond', function () {
        expect(Advisory::lines('8.2.20', advisoryDay('2026-06-30'), [], advisoryLifetimes()))->toBe([])
            ->and(Advisory::lines('8.2.20', advisoryDay('2026-07-01'), [], advisoryLifetimes()))->toHaveCount(1);
    });

    test('treats the end-of-life day itself as still supported', function () {
        $lines = Advisory::lines('8.2.20', advisoryDay('2026-12-31'), [], advisoryLifetimes());

        expect($lines[0])->toContain('in 0 days');
    });

    test('flags the day after end of life', function () {
        $lines = Advisory::lines('8.2.20', advisoryDay('2027-01-01'), [], advisoryLifetimes());

        expect($lines)->toBe([
            'Update your version of PHP to 8.3.0',
            'Your current version of PHP requires an update to 8.3 as 8.2 reached its end of life at 2026-12-31',
        ]);
    });

    test('points at the newest branch when no fixed release exists yet', function () {
        $cves = [advisoryCve('CVE-2026-10', ['8.4' => [['>=' => '8.4.0']]], ['severity' => 6.0])];

        $lines = Advisory::lines('8.4.1', advisoryDay('2026-11-03'), $cves, advisoryLifetimes());

        expect(end($lines))->toBe('No fixed 8.4 release is available yet; update your version of PHP to 8.4');
    });

    test('ignores unreleased branches and unknown versions', function () {
        expect(Advisory::lines('not-a-version', advisoryDay('2026-11-03'), [], advisoryLifetimes()))->toBe([])
            ->and(Advisory::lines('9.0.1', advisoryDay('2026-11-03'), [], advisoryLifetimes()))->toBe([]);
    });

    test('reads the bundled databases for the running PHP without failing the audit', function () {
        $lines = Advisory::forRuntime('7.4.33', advisoryDay('2026-11-03'));

        expect($lines)->not->toBe([])
            ->and(implode("\n", $lines))->toContain('reached its end of life at 2022-11-28');
    });
});
