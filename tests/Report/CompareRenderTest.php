<?php

declare(strict_types=1);

/*
 * Port of src/report/compare-render.test.ts — the comparison renderers
 * (SPEC §9, §12): terminal and Markdown views over real comparisons
 * (`Trellis\Compare\Compare::compareReports`) of the render fixtures. Both
 * views lead with comparability, carry the index delta with its direction
 * and scoring version, and bound their delta/finding lists while always
 * printing totals. The reports are the render fixtures the real core
 * produced (two fresh AuditFixtures::auditFixture repositories), as upstream's
 * audit-fixtures.ts; the literal comparisons behind the byte-parity goldens
 * (Fixtures/Comparisons.php) are still pinned to the real comparator below.
 */

use Trellis\Compare\Compare;
use Trellis\Report\CompareRender;
use Trellis\Tests\Audit\Fixtures\AuditFixtures;
use Trellis\Tests\Report\Fixtures\Comparisons;

/**
 * Compare two freshly audited render fixtures (two temp repositories, as
 * upstream) through the real comparator.
 *
 * @return array{baseline: array<string, mixed>, current: array<string, mixed>, comparison: array<string, mixed>}
 */
function reportComparePair(string $baselineKind, string $currentKind): array
{
    $audit = static function (string $kind): array {
        $fixture = AuditFixtures::auditFixture($kind);
        ($fixture->cleanup)();

        return $fixture->report;
    };
    $baseline = $audit($baselineKind);
    $current = $audit($currentKind);

    return ['baseline' => $baseline, 'current' => $current, 'comparison' => Compare::compareReports($baseline, $current)];
}

describe('renderComparisonTerminal', function () {
    test('renders comparability, the index delta with direction, and bounded deltas', function () {
        $pair = reportComparePair('clean', 'sloppy');
        $text = CompareRender::renderComparisonTerminal($pair['comparison'], $pair['baseline'], $pair['current']);
        expect($text)->toContain('trellis compare ·')
            ->and($text)->toContain('comparable: yes')
            ->and($text)->toMatch('/index: 0\/100 → \d+\/100 \(\+\d+\) · lower is better · scoring/')
            ->and($text)->toContain('metric deltas:')
            ->and($text)->toMatch('/findings: \d+ new · \d+ resolved · \d+ persistent/')
            ->and($text)->toContain('new:');
    });

    test('an incompatible pair leads with the refusal and shows no deltas', function () {
        $pair = reportComparePair('clean', 'sloppy');
        $tampered = [...$pair['current'], 'scoringVersion' => '0.0.0-tampered'];
        $comparison = Compare::compareReports($pair['baseline'], $tampered);
        $text = CompareRender::renderComparisonTerminal($comparison, $pair['baseline'], $tampered);
        expect($text)->toContain('comparable: NO')
            ->and($text)->toContain('scoring-version')
            ->and($text)->not->toContain('index:')
            ->and($text)->not->toContain('metric deltas:');
    });

    test('prints caveats for a proceeded comparison', function () {
        $pair = reportComparePair('clean', 'sloppy');
        // No configs supplied → the configuration-unverifiable caveat is explicit.
        expect(array_column($pair['comparison']['compatibility']['caveats'], 'code'))->toContain('configuration-unverifiable');
        $text = CompareRender::renderComparisonTerminal($pair['comparison'], $pair['baseline'], $pair['current']);
        expect($text)->toContain('caveat (configuration-unverifiable)');
    });

    test('bounds long metric and finding lists while printing totals', function () {
        $pair = reportComparePair('clean', 'sloppy');
        $text = CompareRender::renderComparisonTerminal(
            $pair['comparison'],
            $pair['baseline'],
            $pair['current'],
            ['metricLimit' => 1, 'findingLimit' => 1],
        );
        expect($text)->toContain('(+')
            ->and($text)->toContain('more');
    });

    test('renders plain text with no ANSI escapes', function () {
        $pair = reportComparePair('clean', 'sloppy');
        expect(CompareRender::renderComparisonTerminal($pair['comparison'], $pair['baseline'], $pair['current']))
            ->not->toContain("\x1b");
    });
});

describe('renderComparisonMarkdown', function () {
    test('renders the bounded markdown summary with tables', function () {
        $pair = reportComparePair('clean', 'sloppy');
        $md = CompareRender::renderComparisonMarkdown($pair['comparison'], $pair['baseline'], $pair['current']);
        expect($md)->toContain('# trellis compare —')
            ->and($md)->toContain('## Index')
            ->and($md)->toContain('| baseline | current | delta |')
            ->and($md)->toContain('Lower is better · scoring')
            ->and($md)->toContain('## Metric deltas')
            ->and($md)->toContain('| metric | baseline | current | delta |')
            ->and($md)->toContain('## Findings')
            ->and($md)->toContain('### New');
    });

    test('an incompatible pair renders the refusal without delta sections', function () {
        $pair = reportComparePair('clean', 'sloppy');
        $tampered = [...$pair['current'], 'scoringVersion' => '0.0.0-tampered'];
        $comparison = Compare::compareReports($pair['baseline'], $tampered);
        $md = CompareRender::renderComparisonMarkdown($comparison, $pair['baseline'], $tampered);
        expect($md)->toContain('comparable: NO')
            ->and($md)->not->toContain('## Index')
            ->and($md)->not->toContain('## Metric deltas');
    });

    test('renders empty delta sections honestly when nothing changed', function () {
        $pair = reportComparePair('sloppy', 'sloppy');
        $md = CompareRender::renderComparisonMarkdown($pair['comparison'], $pair['baseline'], $pair['current']);
        expect($md)->toContain('## Metric deltas (0 changed of')
            ->and($md)->not->toContain('| metric | baseline | current | delta |');
    });

    test('drops the terminal indentation from the compatibility lines', function () {
        $case = Comparisons::refusedWithCaveats();
        $md = CompareRender::renderComparisonMarkdown($case['comparison'], $case['baseline'], $case['current']);
        expect($md)->toContain("comparable: NO — the reports were not compared:\nconfiguration: ")
            ->and($md)->toContain("\ncaveat \\(source-scope-changed\\): ");
    });
});

describe('comparison fixtures', function () {
    test('the literal comparisons equal what the real comparator computes', function () {
        foreach (['cleanToSloppy', 'sloppyToSloppy', 'tampered'] as $name) {
            $case = Comparisons::$name();
            $real = Compare::compareReports($case['baseline'], $case['current']);
            foreach (['compatibility', 'score', 'metrics', 'findings'] as $key) {
                expect($real[$key] ?? null)->toEqual($case['comparison'][$key] ?? null, "{$name}.{$key}");
            }
        }
    });
});
