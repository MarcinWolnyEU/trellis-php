<?php

declare(strict_types=1);

/*
 * Port of src/history/render.test.ts — the terminal and Markdown history
 * dashboards. Upstream's bun snapshots (`__snapshots__/render.test.ts.snap`)
 * are golden files here (`__golden__/render-terminal.txt`,
 * `__golden__/render-markdown.md`), byte-identical to upstream's snapshot
 * bodies. Set `TRELLIS_UPDATE_HISTORY_GOLDEN=1` to rewrite them after a
 * reviewed layout change.
 */

use Trellis\History\Render;

/** A fixed history report exercising both sections and every cell shape. */
function renderTestReport(): array
{
    return [
        'scope' => ['repo' => null, 'since' => null],
        'audits' => [
            'snapshot' => [
                [
                    'repo' => 'fixture#abc123def456',
                    'index' => 14,
                    'partial' => false,
                    'completeness' => 'complete',
                    'scoringVersion' => '0.1.0-provisional',
                    'auditedAt' => '2026-06-06T00:00:00.000Z',
                    'runs' => 2,
                    'indexDelta' => 4,
                ],
                [
                    'repo' => 'partial#999888777666',
                    'index' => 41,
                    'partial' => true,
                    'completeness' => 'incomplete',
                    'scoringVersion' => '0.1.0-provisional',
                    'auditedAt' => '2026-06-05T00:00:00.000Z',
                    'runs' => 1,
                    'indexDelta' => null,
                ],
            ],
            'repos' => [
                [
                    'repo' => 'fixture#abc123def456',
                    'runs' => [
                        [
                            'auditedAt' => '2026-06-01T00:00:00.000Z',
                            'index' => 10,
                            'partial' => false,
                            'completeness' => 'complete',
                            'scoringVersion' => '0.1.0-provisional',
                        ],
                        [
                            'auditedAt' => '2026-06-06T00:00:00.000Z',
                            'index' => 14,
                            'partial' => false,
                            'completeness' => 'complete',
                            'scoringVersion' => '0.1.0-provisional',
                        ],
                    ],
                ],
            ],
        ],
    ];
}

/** An empty history report. */
function renderTestEmpty(): array
{
    return ['scope' => ['repo' => null, 'since' => null], 'audits' => ['snapshot' => [], 'repos' => []]];
}

/** Compare `$actual` with a golden file (rewritten when the update flag is set). */
function renderTestGolden(string $name, string $actual): void
{
    $golden = __DIR__ . "/__golden__/{$name}";
    if (getenv('TRELLIS_UPDATE_HISTORY_GOLDEN') === '1') {
        file_put_contents($golden, $actual);
    }
    expect($actual)->toBe(file_get_contents($golden));
}

describe('renderHistoryTerminal', function () {
    test('renders the dashboard', function () {
        renderTestGolden('render-terminal.txt', Render::renderHistoryTerminal(renderTestReport()));
    });

    test('marks the direction, delta, partial state, and per-repo trend', function () {
        $out = Render::renderHistoryTerminal(renderTestReport());
        expect($out)->toContain('trellis report · sloppiness history')
            ->and($out)->toContain('lower is better')
            ->and($out)->toContain('14/100')
            ->and($out)->toContain('+4') // worsened vs the previous compatible run
            ->and($out)->toContain('new') // first run, no prior index
            ->and($out)->toContain('partial')
            ->and($out)->toContain('trend: 10 → 14');
    });

    test('renders empty sections honestly', function () {
        expect(Render::renderHistoryTerminal(renderTestEmpty()))->toContain('(no audit runs recorded)');
    });

    test('echoes the scope filters and collapses repeated trend cells', function () {
        // Not in upstream's suite: the scope line and the trend path rules.
        $report = renderTestReport();
        $report['scope'] = ['repo' => 'fixture#abc123def456', 'since' => '2026-06-01T00:00:00.000Z'];
        $report['audits']['repos'][0]['runs'][] = [...$report['audits']['repos'][0]['runs'][1], 'auditedAt' => '2026-06-07T00:00:00.000Z'];
        $report['audits']['repos'][0]['runs'][] = [...$report['audits']['repos'][0]['runs'][1], 'index' => 9.5, 'partial' => true];
        $report['audits']['snapshot'][0]['indexDelta'] = -3;
        $out = Render::renderHistoryTerminal($report);
        expect($out)->toContain('scope: fixture#abc123def456 · since 2026-06-01T00:00:00.000Z')
            ->and($out)->toContain('trend: 10 → 14 → 9.5 (partial)')
            ->and($out)->toContain('  -3  ');
    });
});

describe('renderHistoryMarkdown', function () {
    test('renders the dashboard', function () {
        renderTestGolden('render-markdown.md', Render::renderHistoryMarkdown(renderTestReport()));
    });

    test('keeps the sections distinct and carries the direction note', function () {
        $out = Render::renderHistoryMarkdown(renderTestReport());
        expect($out)->toContain('## Sloppiness snapshot (2)')
            ->and($out)->toContain('**lower is better**')
            ->and($out)->toContain('## `fixture#abc123def456` · 2 runs')
            ->and($out)->toContain('Trend: 10 → 14');
    });

    test('escapes table pipes and renders empty sections honestly', function () {
        // Not in upstream's suite.
        $report = renderTestEmpty();
        expect(Render::renderHistoryMarkdown($report))->toContain('_no audit runs recorded_');
        $piped = renderTestReport();
        $piped['audits']['snapshot'][0]['repo'] = 'a|b#abc123def456';
        expect(Render::renderHistoryMarkdown($piped))->toContain('| `a\\|b#abc123def456` |');
    });
});
