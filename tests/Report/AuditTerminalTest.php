<?php

declare(strict_types=1);

/*
 * Port of src/report/audit-terminal.test.ts — the default terminal summary
 * across the five render fixtures: reports the real core produced for five
 * temp repositories (AuditFixtures::auditFixture, via CoreReports), with PHP
 * paths and composer identities (`src/Tangled.php`, `fixture/sloppy`; upstream
 * `src/tangled.ts`, `fixture-sloppy`).
 */

use Trellis\Report\AuditTerminal;
use Trellis\Tests\Audit\Fixtures\AuditFixtures;
use Trellis\Tests\Report\Fixtures\CoreReports;

/** The ranked hotspot rows of a rendered terminal section. */
function reportTerminalHotspotRows(string $section): array
{
    return array_values(array_filter(
        explode("\n", $section),
        static fn(string $line): bool => preg_match(
            '/^(complexity\.hotspot|duplication\.clone-group|import-cycle)\s/',
            ltrim($line),
        ) === 1,
    ));
}

describe('renderAuditTerminal across the render fixtures', function () {
    test('renders clean, sloppy, mixed-language, incomplete and function-free repositories', function () {
        foreach (AuditFixtures::FIXTURE_KINDS as $kind) {
            $output = AuditTerminal::renderAuditTerminal(CoreReports::report($kind));
            expect($output)->toContain("trellis audit · fixture/{$kind}")
                ->and($output)->toContain('source coverage')
                ->and($output)->toContain('score contributions (traceable to raw metrics)')
                ->and($output)->toContain('metrics')
                ->and($output)->toContain('safeguards (configuration evidence');
        }
    });

    test('displays every score with its direction and scoring version, never a percentage', function () {
        foreach (AuditFixtures::FIXTURE_KINDS as $kind) {
            $report = CoreReports::report($kind);
            $output = AuditTerminal::renderAuditTerminal($report);
            $scoreLines = array_filter(explode("\n", $output), static fn(string $line): bool => str_contains($line, 'sloppiness index'));
            expect(count($scoreLines))->toBeGreaterThan(0);
            foreach ($scoreLines as $line) {
                expect($line)->toContain("{$report['score']['index']}/100")
                    ->and($line)->toContain('lower is better')
                    ->and($line)->toContain("scoring {$report['scoringVersion']}");
            }
            // The index is 0–100 lower-is-better — output never implies a % of bad code (§3.4).
            expect($output)->not->toMatch('/\d+%/');
        }
    });

    test('points hotspots at usable relative paths with line locations', function () {
        $fixture = CoreReports::fixture('sloppy');
        $output = AuditTerminal::renderAuditTerminal($fixture->report);
        $hotspotSection = substr($output, (int) strpos($output, 'hotspots ('));
        $hotspotLines = reportTerminalHotspotRows($hotspotSection);
        expect($hotspotLines)->toHaveCount(4);
        foreach ($hotspotLines as $line) {
            expect($line)->toMatch('/src\/[A-Za-z]+\.php:\d+(-\d+)?/')
                ->and($line)->not->toContain($fixture->root);
        }
        expect($hotspotSection)->toContain('complexity.hotspot')
            ->and($hotspotSection)->toContain('duplication.clone-group')
            ->and($hotspotSection)->toContain('import-cycle')
            ->and($hotspotSection)->toContain('src/Tangled.php:9-47');
    });
});

describe('renderAuditTerminal per-fixture content', function () {
    test('renders a clean repository with a zero index and no hotspots', function () {
        $output = AuditTerminal::renderAuditTerminal(CoreReports::report('clean'));
        expect($output)->toContain('sloppiness index 0/100')
            ->and($output)->toContain('completeness: complete')
            ->and($output)->toContain('hotspots: none')
            ->and($output)->not->toContain('PARTIAL');
    });

    test('renders a sloppy repository with ranked hotspots and traceable contributions', function () {
        $output = AuditTerminal::renderAuditTerminal(CoreReports::report('sloppy'));
        expect($output)->toContain('sloppiness index 54/100')
            ->and($output)->toContain('hotspots (top 4 of 4)')
            ->and($output)->toContain('complexity-erosion')
            ->and($output)->toContain('pts · erosion.eroded-count.production');
    });

    test('renders mixed-language surface as unsupported coverage, never cleanliness', function () {
        $output = AuditTerminal::renderAuditTerminal(CoreReports::report('mixed-language'));
        expect($output)->toContain('unsupported  2 files · non-PHP sources, not analyzed')
            ->and($output)->toContain('sloppiness index 0/100');
    });

    test('renders an incomplete repository with a flagged partial headline and reasons', function () {
        $output = AuditTerminal::renderAuditTerminal(CoreReports::report('incomplete'));
        expect($output)->toContain('PARTIAL (missing analysis is never zero debt)')
            ->and($output)->toContain('completeness: incomplete')
            ->and($output)->toContain('incomplete — 1 production file(s) produced parse diagnostics');
    });

    test('renders a function-free repository with honest not-applicable ratios', function () {
        $output = AuditTerminal::renderAuditTerminal(CoreReports::report('function-free'));
        expect($output)->toContain('sloppiness index 0/100')
            ->and($output)->toContain('declaration-only  1 file')
            ->and($output)->toContain('n/a')
            ->and($output)->not->toContain('PARTIAL');
    });
});

describe('renderAuditTerminal bounding and determinism', function () {
    test('bounds the hotspot list while always printing the total', function () {
        $output = AuditTerminal::renderAuditTerminal(CoreReports::report('sloppy'), ['hotspotLimit' => 2]);
        expect($output)->toContain('hotspots (top 2 of 4)');
        $start = (int) strpos($output, 'hotspots (');
        $section = substr($output, $start, (int) strpos($output, 'safeguards') - $start);
        expect(reportTerminalHotspotRows($section))->toHaveCount(2);
    });

    test('renders byte-identical output for the same report', function () {
        expect(AuditTerminal::renderAuditTerminal(CoreReports::report('sloppy')))
            ->toBe(AuditTerminal::renderAuditTerminal(CoreReports::report('sloppy')));
    });

    test('renders plain text: no ANSI escapes, whatever the output stream', function () {
        foreach (AuditFixtures::FIXTURE_KINDS as $kind) {
            expect(AuditTerminal::renderAuditTerminal(CoreReports::report($kind)))->not->toContain("\x1b");
        }
    });

    test('prints the run metadata line only when the audit time is recorded', function () {
        $clean = CoreReports::report('clean');
        $undurated = $clean;
        unset($undurated['run']['durationMs']);
        expect(AuditTerminal::renderAuditTerminal($clean))
            ->toMatch('/audited 2026-01-01T00:00:00\.000Z · \d+(\.\d+)?ms\n/')
            ->and(AuditTerminal::renderAuditTerminal($undurated))
            ->toContain('audited ' . AuditFixtures::FIXTURE_NOW . "\n")
            ->and(AuditTerminal::renderAuditTerminal(array_diff_key($clean, ['run' => true])))
            ->not->toContain('audited');
    });
});
