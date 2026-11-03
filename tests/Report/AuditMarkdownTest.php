<?php

declare(strict_types=1);

/*
 * Port of src/report/audit-markdown.test.ts — the bounded Markdown summary
 * across the five render fixtures: reports the real core produced
 * (AuditFixtures::auditFixture, via CoreReports). The function-free stub is
 * five SLOC of PHP (upstream's one-line `.d.ts`).
 */

use Trellis\Report\AuditMarkdown;
use Trellis\Tests\Audit\Fixtures\AuditFixtures;
use Trellis\Tests\Report\Fixtures\CoreReports;

describe('renderAuditMarkdown across the render fixtures', function () {
    test('renders clean, sloppy, mixed-language, incomplete and function-free repositories', function () {
        foreach (AuditFixtures::FIXTURE_KINDS as $kind) {
            $output = AuditMarkdown::renderAuditMarkdown(CoreReports::report($kind));
            expect($output)->toContain("# trellis audit — fixture/{$kind}")
                ->and($output)->toContain('## Source coverage')
                ->and($output)->toContain('## Score contributions')
                ->and($output)->toContain('## Metrics')
                ->and($output)->toContain('## Hotspots')
                ->and($output)->toContain('## Safeguards');
        }
    });

    test('displays every score with its direction and scoring version, never a percentage', function () {
        foreach (AuditFixtures::FIXTURE_KINDS as $kind) {
            $report = CoreReports::report($kind);
            $output = AuditMarkdown::renderAuditMarkdown($report);
            $scoreLines = array_filter(
                explode("\n", $output),
                static fn(string $line): bool => preg_match('/sloppiness index \d/', $line) === 1,
            );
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
        $output = AuditMarkdown::renderAuditMarkdown($fixture->report);
        $rows = array_values(array_filter(
            explode("\n", $output),
            static fn(string $line): bool => preg_match(
                '/^\| (complexity\.hotspot|duplication\.clone-group|import-cycle) \| src\//',
                $line,
            ) === 1,
        ));
        expect($rows)->toHaveCount(4);
        foreach ($rows as $row) {
            expect($row)->toMatch('/src\/[A-Za-z]+\.php:\d+(-\d+)?/')
                ->and($row)->not->toContain($fixture->root);
        }
        expect($output)->toContain('| complexity.hotspot | src/Tangled.php:9-47 |');
    });
});

describe('renderAuditMarkdown per-fixture content', function () {
    test('renders a clean repository with a zero index and an empty hotspot table', function () {
        $output = AuditMarkdown::renderAuditMarkdown(CoreReports::report('clean'));
        expect($output)->toContain('sloppiness index 0/100')
            ->and($output)->toContain('## Hotspots (top 0 of 0)')
            ->and($output)->toContain('No ranked hotspots.');
    });

    test('renders a sloppy repository with ranked hotspots and traceable contributions', function () {
        $output = AuditMarkdown::renderAuditMarkdown(CoreReports::report('sloppy'));
        expect($output)->toContain('sloppiness index 54/100')
            ->and($output)->toContain('## Hotspots (top 4 of 4)')
            ->and($output)->toContain(
                '| complexity-erosion | 26 | erosion.eroded-count.production, erosion.eroded-share.production |',
            );
    });

    test('renders mixed-language surface as unsupported coverage, never cleanliness', function () {
        $output = AuditMarkdown::renderAuditMarkdown(CoreReports::report('mixed-language'));
        expect($output)->toContain('| unsupported | 2 |  | non-PHP sources, not analyzed |')
            ->and($output)->toContain('sloppiness index 0/100');
    });

    test('renders an incomplete repository with a flagged partial headline and reasons', function () {
        $output = AuditMarkdown::renderAuditMarkdown(CoreReports::report('incomplete'));
        expect($output)->toContain('PARTIAL (missing analysis is never zero debt)')
            ->and($output)->toContain('completeness: incomplete')
            ->and($output)->toContain('incomplete — 1 production file\\(s\\) produced parse diagnostics');
    });

    test('renders a function-free repository with honest not-applicable ratios', function () {
        $output = AuditMarkdown::renderAuditMarkdown(CoreReports::report('function-free'));
        expect($output)->toContain('sloppiness index 0/100')
            ->and($output)->toContain('| declaration-only | 1 | 5 |  |')
            ->and($output)->toContain('| duplication.density.production | n/a |');
    });
});

describe('renderAuditMarkdown bounding, escaping, and determinism', function () {
    test('bounds the hotspot list while always printing the total', function () {
        expect(AuditMarkdown::renderAuditMarkdown(CoreReports::report('sloppy'), ['hotspotLimit' => 1]))
            ->toContain('## Hotspots (top 1 of 4)');
    });

    test('escapes pipes, newlines and markup so summaries cannot break the tables', function () {
        $report = [...CoreReports::report('clean'), 'findings' => [[
            'kind' => 'graph.unresolved-import',
            'path' => 'src/A.php',
            'range' => ['start' => ['line' => 1], 'end' => ['line' => 1]],
            'summary' => "cannot resolve \"App\\Missing\" | injected\nsecond line",
        ]]];
        $output = AuditMarkdown::renderAuditMarkdown($report);
        expect($output)->toContain('## Findings (1 of 1)')
            ->and($output)->toContain('| graph.unresolved-import | src/A.php:1 | cannot resolve "App\\\\Missing" \\| injected\\\\nsecond line |');
    });

    test('renders byte-identical output for the same report', function () {
        expect(AuditMarkdown::renderAuditMarkdown(CoreReports::report('incomplete')))
            ->toBe(AuditMarkdown::renderAuditMarkdown(CoreReports::report('incomplete')));
    });

    test('carries no run metadata, so audits that differ only in run time render identically', function () {
        $later = [...CoreReports::report('clean'), 'run' => ['auditedAt' => '2026-06-01T00:00:00.000Z', 'durationMs' => 999]];
        expect(AuditMarkdown::renderAuditMarkdown($later))->toBe(AuditMarkdown::renderAuditMarkdown(CoreReports::report('clean')));
    });
});
