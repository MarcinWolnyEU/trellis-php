<?php

declare(strict_types=1);

/*
 * Port of src/report/audit-format.test.ts — the shared presentation helpers.
 * The clean/sloppy/incomplete/mixed-language reports are the render fixtures
 * the real core audited (AuditFixtures::auditFixture, via CoreReports), as
 * upstream reads them from audit-fixtures.ts.
 */

use Trellis\Report\AuditFormat;
use Trellis\Tests\Report\Fixtures\CoreReports;

/**
 * A finding with the fields the helpers read, defaulted.
 *
 * @return array<string, mixed>
 */
function reportFormatFinding(string $kind, string $path, int $start, ?int $end = null): array
{
    return [
        'kind' => $kind,
        'path' => $path,
        'range' => ['start' => ['line' => $start], 'end' => ['line' => $end ?? $start]],
        'summary' => "{$kind} summary",
    ];
}

describe('formatNumber', function () {
    test('keeps integers as integers and trims decimals to four places', function () {
        expect(AuditFormat::formatNumber(0))->toBe('0')
            ->and(AuditFormat::formatNumber(42))->toBe('42')
            ->and(AuditFormat::formatNumber(0.854512))->toBe('0.8545')
            ->and(AuditFormat::formatNumber(72.993))->toBe('72.993')
            ->and(AuditFormat::formatNumber(0.031))->toBe('0.031');
    });

    test('follows JavaScript number text for integral floats, negatives and ties', function () {
        expect(AuditFormat::formatNumber(42.0))->toBe('42')
            ->and(AuditFormat::formatNumber(-12.75))->toBe('-12.75')
            ->and(AuditFormat::formatNumber(-0.00001))->toBe('0')
            ->and(AuditFormat::formatNumber(1.00005))->toBe('1.0001')
            ->and(AuditFormat::formatNumber(0.1 + 0.2))->toBe('0.3');
    });
});

describe('formatLocation', function () {
    test('renders a bare path without a range', function () {
        expect(AuditFormat::formatLocation('src/A.php'))->toBe('src/A.php');
    });

    test('renders path:line when start and end share a line', function () {
        expect(AuditFormat::formatLocation('src/A.php', ['start' => ['line' => 7], 'end' => ['line' => 7]]))
            ->toBe('src/A.php:7');
    });

    test('renders path:start-end for a multi-line range', function () {
        expect(AuditFormat::formatLocation('src/A.php', ['start' => ['line' => 41], 'end' => ['line' => 128]]))
            ->toBe('src/A.php:41-128');
    });
});

describe('findingLocation', function () {
    test('locates a finding at its relative path and line range', function () {
        expect(AuditFormat::findingLocation(reportFormatFinding('complexity.hotspot', 'src/Build.php', 41, 128)))
            ->toBe('src/Build.php:41-128');
    });
});

describe('formatMetric', function () {
    test('renders a complete metric with its unit and raw pair', function () {
        expect(AuditFormat::formatMetric([
            'id' => 'duplication.density.production',
            'state' => 'complete',
            'value' => 0.031,
            'unit' => 'ratio',
            'numerator' => 412,
            'denominator' => 13280,
        ]))->toBe('0.031 ratio (412/13280)');
    });

    test('renders a bare count without a unit suffix', function () {
        expect(AuditFormat::formatMetric([
            'id' => 'import-cycle.groups',
            'state' => 'complete',
            'value' => 2,
            'unit' => 'count',
        ]))->toBe('2');
    });

    test('renders an incomplete metric with its partial value and reason', function () {
        expect(AuditFormat::formatMetric([
            'id' => 'graph.edges.unresolved',
            'state' => 'incomplete',
            'value' => 1,
            'unit' => 'count',
            'reason' => '1 import(s) could not be resolved',
        ]))->toBe('1 · incomplete — 1 import(s) could not be resolved');
    });

    test('renders an incomplete metric without a value as reason only', function () {
        expect(AuditFormat::formatMetric([
            'id' => 'complexity.cc.p50.production',
            'state' => 'incomplete',
            'unit' => 'cc',
            'reason' => '2 production file(s) produced parse diagnostics',
        ]))->toBe('incomplete — 2 production file(s) produced parse diagnostics');
    });

    test('never invents a value for not-applicable or unsupported metrics', function () {
        $na = ['id' => 'complexity.cc.p50.production', 'state' => 'not-applicable', 'unit' => 'cc'];
        $unsupported = ['id' => 'complexity.cc.p50.production', 'state' => 'unsupported', 'unit' => 'cc'];
        expect(AuditFormat::formatMetric($na))->toBe('n/a')
            ->and(AuditFormat::formatMetric($unsupported))->toBe('unsupported');
    });
});

describe('sortedMetrics', function () {
    test('returns the report metrics sorted by id', function () {
        $clean = CoreReports::report('clean');
        $ids = array_column(AuditFormat::sortedMetrics($clean), 'id');
        $sorted = $ids;
        sort($sorted, SORT_STRING);
        expect($ids)->toBe($sorted)
            ->and(count($ids))->toBe(count($clean['metrics']));
    });

    test('sorts defensively when the map arrives unsorted', function () {
        $report = CoreReports::report('clean');
        $report['metrics'] = array_reverse($report['metrics'], true);
        expect(array_column(AuditFormat::sortedMetrics($report), 'id'))
            ->toBe(array_column(AuditFormat::sortedMetrics(CoreReports::report('clean')), 'id'));
    });
});

describe('hotspotFindings / otherFindings', function () {
    test('partitions ranked measurement findings from other located evidence', function () {
        $report = [...CoreReports::report('clean'), 'findings' => [
            reportFormatFinding('complexity.hotspot', 'src/A.php', 1, 10),
            reportFormatFinding('graph.unresolved-import', 'src/B.php', 2),
            reportFormatFinding('import-cycle', 'src/C.php', 3),
            reportFormatFinding('safeguard.broken-reference', 'composer.json', 4),
            reportFormatFinding('duplication.clone-group', 'src/D.php', 5, 9),
        ]];
        expect(array_column(AuditFormat::hotspotFindings($report), 'kind'))->toBe([
            'complexity.hotspot',
            'import-cycle',
            'duplication.clone-group',
        ])->and(array_column(AuditFormat::otherFindings($report), 'kind'))->toBe([
            'graph.unresolved-import',
            'safeguard.broken-reference',
        ]);
    });

    test("preserves the report's deterministic order within the partition", function () {
        $sloppy = CoreReports::report('sloppy');
        expect(array_column(AuditFormat::hotspotFindings($sloppy), 'kind'))
            ->toBe(array_column($sloppy['findings'], 'kind'));
    });
});

describe('boundFindings', function () {
    test('slices to the limit while reporting the full total', function () {
        $findings = CoreReports::report('sloppy')['findings'];
        $bounded = AuditFormat::boundFindings($findings, 1);
        expect($bounded['total'])->toBe(count($findings))
            ->and($bounded['shown'])->toBe(array_slice($findings, 0, 1));
    });

    test('shows everything when the limit exceeds the list', function () {
        $bounded = AuditFormat::boundFindings(CoreReports::report('sloppy')['findings'], 100);
        expect(count($bounded['shown']))->toBe($bounded['total']);
    });
});

describe('scoreHeadline', function () {
    test('carries the index, its direction, and the scoring version — never a percentage', function () {
        $sloppy = CoreReports::report('sloppy');
        $headline = AuditFormat::scoreHeadline($sloppy);
        expect($headline)->toBe(
            "sloppiness index {$sloppy['score']['index']}/100 · lower is better · scoring {$sloppy['scoringVersion']}",
        )->and($headline)->not->toContain('%');
    });

    test('flags a partial headline when analysis is missing', function () {
        expect(AuditFormat::scoreHeadline(CoreReports::report('incomplete')))
            ->toContain('PARTIAL (missing analysis is never zero debt)')
            ->and(AuditFormat::scoreHeadline(CoreReports::report('clean')))->not->toContain('PARTIAL');
    });
});

describe('coverageRows', function () {
    test('omits absent scopes and keeps the contract scope order', function () {
        expect(array_column(AuditFormat::coverageRows(CoreReports::report('clean')['sourceCoverage']), 'scope'))
            ->toBe(['production', 'test']);
    });

    test('carries sloc and notes when the scope has them', function () {
        $rows = AuditFormat::coverageRows(CoreReports::report('mixed-language')['sourceCoverage']);
        expect(array_column($rows, 'scope'))->toBe(['production', 'test', 'unsupported']);
        $unsupported = array_values(array_filter($rows, static fn(array $row): bool => $row['scope'] === 'unsupported'))[0];
        expect($unsupported)->toMatchArray(['files' => 2, 'note' => 'non-PHP sources, not analyzed'])
            ->and($unsupported)->not->toHaveKey('sloc')
            ->and($rows[0]['sloc'])->toBeGreaterThan(0);
    });

    test('orders every scope as the contract declares, whatever the input order', function () {
        $rows = AuditFormat::coverageRows([
            'unsupported' => ['files' => 1],
            'excluded' => ['files' => 2, 'note' => 'build outputs'],
            'test' => ['files' => 3],
            'declaration-only' => ['files' => 4],
            'production' => ['files' => 5, 'sloc' => 10],
            'vendored' => ['files' => 6],
            'generated' => ['files' => 7],
        ]);
        expect(array_column($rows, 'scope'))->toBe([
            'production', 'test', 'generated', 'vendored', 'declaration-only', 'excluded', 'unsupported',
        ]);
    });
});

describe('repoLabel', function () {
    test('prefers the manifest identity and falls back to the root path', function () {
        $clean = CoreReports::report('clean');
        expect(AuditFormat::repoLabel($clean))->toBe('fixture/clean')
            ->and(AuditFormat::repoLabel([...$clean, 'repo' => ['root' => '/abs/path']]))->toBe('/abs/path');
    });
});
