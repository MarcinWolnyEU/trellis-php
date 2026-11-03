<?php

declare(strict_types=1);

namespace Trellis\Tests\Standards\DriftReportTest;

use Trellis\Standards\DriftReport;
use Trellis\Support\Json;

/** Port of src/standards/drift-report.test.ts, with PHP canonical paths. */

/** A synthetic drift report exercising every state and note shape. */
function report(): array
{
    return [
        'repo' => 'acme-ledger',
        'canonicalVersion' => '1.0.1',
        'files' => [
            [
                'path' => 'phpstan.neon.dist',
                'matcher' => 'text',
                'version' => '1.0.0',
                'state' => 'match',
                'divergences' => [],
                'allowedBy' => [],
            ],
            [
                'path' => '.jscpd.json',
                'matcher' => 'json-subset',
                'version' => '1.0.0',
                'state' => 'extra',
                'divergences' => [['path' => 'output', 'kind' => 'added', 'detail' => 'target-only key']],
                'allowedBy' => [],
            ],
            [
                'path' => '.github/workflows/ci.yml',
                'matcher' => 'text',
                'version' => '1.0.1',
                'state' => 'drift',
                'divergences' => [
                    ['path' => '', 'kind' => 'changed', 'detail' => 'normalized text differs from canonical'],
                ],
                'allowedBy' => [],
            ],
            [
                'path' => 'scripts/hooks/pre-commit',
                'matcher' => 'exact',
                'version' => '1.0.0',
                'state' => 'missing',
                'divergences' => [],
                'allowedBy' => [],
            ],
            [
                'path' => 'AGENTS.md',
                'matcher' => 'template',
                'version' => '1.0.0',
                'state' => 'allowed-delta',
                'divergences' => [
                    ['path' => 'section:conventions', 'kind' => 'missing', 'detail' => 'required section absent'],
                ],
                'allowedBy' => [
                    ['file' => 'AGENTS.md', 'paths' => ['section:conventions'], 'reason' => 'merged into README'],
                ],
            ],
        ],
        'summary' => ['match' => 1, 'allowed-delta' => 1, 'drift' => 1, 'missing' => 1, 'extra' => 1],
    ];
}

/**
 * Golden-snapshot the drift JSON shape (SPEC §11, §12 sync enforcement) — the
 * machine contract `trellis drift --json` and the SDK's `drift()` both emit,
 * so a surface change turns CI red. Set `TRELLIS_UPDATE_DRIFT_GOLDEN=1` to
 * regenerate after an intentional shape change.
 */
describe('drift JSON shape', function () {
    $golden = __DIR__ . '/__golden__/drift.json';

    test('matches the golden §10 document', function () use ($golden) {
        $actual = Json::pretty(report());
        if (getenv('TRELLIS_UPDATE_DRIFT_GOLDEN') === '1') {
            file_put_contents($golden, $actual);
        }
        expect($actual)->toBe(file_get_contents($golden));
    });

    test('is byte-identical across repeated serializations (determinism)', function () {
        expect(Json::pretty(report()))->toBe(Json::pretty(report()));
    });
});

describe('renderDriftTerminal', function () {
    test('headlines the repo and canonical version', function () {
        $out = DriftReport::renderDriftTerminal(report());
        expect($out)->toContain('acme-ledger')
            ->and($out)->toContain('canonical 1.0.1');
    });

    test('lists every file path', function () {
        $out = DriftReport::renderDriftTerminal(report());
        foreach (report()['files'] as $file) {
            expect($out)->toContain($file['path']);
        }
    });

    test('surfaces drift divergence detail and allowed-delta reason', function () {
        $out = DriftReport::renderDriftTerminal(report());
        expect($out)->toContain('normalized text differs from canonical')
            ->and($out)->toContain('merged into README')
            ->and($out)->toContain('output: target-only key');
    });

    test('renders the summary line with every state count', function () {
        $out = DriftReport::renderDriftTerminal(report());
        foreach (['match 1', 'drift 1', 'missing 1', 'extra 1', 'allowed 1'] as $needle) {
            expect($out)->toContain($needle);
        }
    });

    test('lays out fixed-width columns exactly as upstream', function () {
        expect(DriftReport::renderDriftTerminal(report()))->toBe(implode("\n", [
            'trellis drift · acme-ledger · canonical 1.0.1',
            '',
            '  file                      state   matcher      note',
            '  phpstan.neon.dist         ok      text',
            '  .jscpd.json               extra   json-subset  output: target-only key',
            '  .github/workflows/ci.yml  DRIFT   text         normalized text differs from canonical',
            '  scripts/hooks/pre-commit  MISS    exact',
            '  AGENTS.md                 allow   template     merged into README',
            '',
            'match 1 · extra 1 · drift 1 · missing 1 · allowed 1',
        ]));
    });
});

describe('renderDriftMarkdown', function () {
    test('renders a table header and a row per file', function () {
        $out = DriftReport::renderDriftMarkdown(report());
        expect($out)->toContain('| File | State | Matcher | Note |');
        foreach (report()['files'] as $file) {
            expect($out)->toContain('`' . $file['path'] . '`');
        }
        expect($out)->toStartWith("# Canonical drift — `acme-ledger`\n\nCanonical `1.0.1` · match 1 · extra 1")
            ->and($out)->toEndWith("| `AGENTS.md` | allowed-delta | template | merged into README |\n");
    });

    test('escapes pipes inside notes', function () {
        $piped = report();
        $piped['files'] = [[
            'path' => 'x.json',
            'matcher' => 'json-subset',
            'version' => '1.0.0',
            'state' => 'drift',
            'divergences' => [['path' => 'a', 'kind' => 'changed', 'detail' => 'has | pipe']],
            'allowedBy' => [],
        ]];
        expect(DriftReport::renderDriftMarkdown($piped))->toContain('has \\| pipe');
    });
});
