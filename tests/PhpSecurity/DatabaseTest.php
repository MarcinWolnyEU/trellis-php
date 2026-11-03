<?php

declare(strict_types=1);

use Trellis\PhpSecurity\Database;

describe('bundled php-cves.json', function () {
    test('loads and carries a valid, identifiable entry for every vulnerability', function () {
        $entries = Database::cves();

        expect($entries)->not->toBeEmpty();
        foreach ($entries as $entry) {
            $id = $entry['cve'] ?? $entry['ghsa'] ?? null;
            expect($id)->not->toBeNull()
                ->and($entry['name'])->not->toBe('', "{$id} has no name")
                ->and($entry['published'])->toMatch('/^\d{4}-\d{2}-\d{2}$/')
                ->and($entry['cve'] ?? 'CVE-0000-0000')->toMatch('/^CVE-\d{4}-\d{4,}$/')
                ->and($entry['ghsa'] ?? 'GHSA-aaaa-aaaa-aaaa')->toMatch('/^GHSA-[0-9a-z]{4}-[0-9a-z]{4}-[0-9a-z]{4}$/');
        }
    });

    test('has unique identifiers', function () {
        $ids = [];
        foreach (Database::cves() as $entry) {
            foreach (array_filter([$entry['cve'] ?? null, $entry['ghsa'] ?? null]) as $id) {
                $ids[] = $id;
            }
        }

        expect($ids)->toBe(array_values(array_unique($ids)));
    });

    test('describes affected versions as per-branch ranges with known operators and in-branch bounds', function () {
        foreach (Database::cves() as $entry) {
            $id = $entry['cve'] ?? $entry['ghsa'];
            foreach ($entry['affected'] as $minor => $ranges) {
                expect((string) $minor)->toMatch('/^\d+\.\d+$/');
                foreach ($ranges as $range) {
                    expect($range)->not->toBeEmpty();
                    foreach ($range as $operator => $version) {
                        expect($operator)->toBeIn(['<', '<=', '>', '>=', '='], "{$id}: operator")
                            ->and($version)->toMatch('/^\d+\.\d+\.\d+$/')
                            ->and(str_starts_with($version, "{$minor}."))->toBeTrue("{$id}: {$version} is outside branch {$minor}");
                    }
                }
            }
        }
    });

    test('keeps severity numeric and types inside the closed vocabulary', function () {
        foreach (Database::cves() as $entry) {
            if (isset($entry['severity'])) {
                expect($entry['severity'])->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(10);
            }
            if (isset($entry['type'])) {
                expect($entry['type'])->toBeIn(Database::TYPES)
                    ->and($entry['classification'] ?? null)->toBeIn(['curated', 'heuristic']);
            }
            if (isset($entry['severityRating'])) {
                expect($entry)->not->toHaveKey('severity');
            }
        }
    });

    test('lists the PHP2Shell pair as curated critical RCEs', function () {
        $byCve = array_column(Database::cves(), null, 'cve');

        foreach (['CVE-2026-109618', 'CVE-2026-109619'] as $cve) {
            expect($byCve[$cve]['commonName'] ?? null)->toBe('PHP2Shell')
                ->and($byCve[$cve]['type'])->toBe('RCE')
                ->and($byCve[$cve]['severity'])->toBeGreaterThanOrEqual(9.0);
        }
    });

    test('includes CVEs that only the php.net changelog knows', function () {
        $byCve = array_column(Database::cves(), null, 'cve');

        expect($byCve['CVE-2020-7071'])->not->toHaveKey('ghsa');
    });
});

describe('bundled php-lifetimes.json', function () {
    test('covers every branch from 5.4 with ordered dates', function () {
        $lifetimes = Database::lifetimes();

        expect(array_key_first($lifetimes))->toBe('5.4')
            ->and($lifetimes)->toHaveKeys(['5.6', '7.0', '7.4', '8.0', '8.1', '8.5']);
        foreach ($lifetimes as $branch => $life) {
            expect($life['initialRelease'])->toMatch('/^\d{4}-\d{2}-\d{2}$/')
                ->and($life['initialRelease'] < $life['activeSupport'])->toBeTrue("{$branch}: active support precedes release")
                ->and($life['activeSupport'] <= $life['eol'])->toBeTrue("{$branch}: end of life precedes active support end");
        }
    });

    test('records the known historical dates', function () {
        $lifetimes = Database::lifetimes();

        expect($lifetimes['5.4'])->toBe(['initialRelease' => '2012-03-01', 'activeSupport' => '2014-09-14', 'eol' => '2015-09-03'])
            ->and($lifetimes['7.4']['eol'])->toBe('2022-11-28')
            ->and($lifetimes['8.1']['eol'])->toBe('2025-12-31');
    });
});

describe('Database loading', function () {
    test('rejects a missing or foreign-schema file', function () {
        $dir = sys_get_temp_dir() . '/trellis-phpsec-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("{$dir}/other.json", '{"schemaVersion": 99, "entries": []}');

        expect(fn() => Database::cves("{$dir}/missing.json"))->toThrow(RuntimeException::class, 'not found')
            ->and(fn() => Database::cves("{$dir}/other.json"))->toThrow(RuntimeException::class, 'schemaVersion');

        unlink("{$dir}/other.json");
        rmdir($dir);
    });
});
