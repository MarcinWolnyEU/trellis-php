<?php

declare(strict_types=1);

/*
 * Port of src/fleet/report.test.ts + __snapshots__/report.test.ts.snap — the
 * fleet terminal and markdown renderers over a fixed aggregate report
 * exercising every entry shape (scored, policy-failed, drift-error, error),
 * plus per-target provider evidence. Snapshots → golden files under
 * __golden__/ (TRELLIS_UPDATE_FLEET_GOLDEN=1 rewrites them); reviewed
 * byte-for-byte against upstream's snapshot bodies (identical: the PHP
 * clean/sloppy fixtures score 0 and 54 with 0 and 4 findings, like upstream).
 * PHP addition: the JSON projection.
 */

use Trellis\Audit\Audit;
use Trellis\Fleet\Report;
use Trellis\Tests\Audit\Fixtures\AuditFixtures as F;
use Trellis\Tests\Audit\Fixtures\ProviderFixtures as P;

function fleetGolden(string $name, string $actual): void
{
    $path = __DIR__ . "/__golden__/{$name}";
    if (getenv('TRELLIS_UPDATE_FLEET_GOLDEN') === '1') {
        file_put_contents($path, $actual);
    }
    expect($actual)->toBe((string) file_get_contents($path));
}

/** A scored entry over a fixture report, with overridable policy/drift/delta. */
function fleetOkEntry(string $id, array $report, array $over = []): array
{
    return [
        'id' => $id,
        'path' => "/abs/{$id}",
        'ok' => true,
        'report' => $report,
        'policy' => ['failed' => false, 'results' => []],
        'drift' => ['match' => 6, 'allowed-delta' => 1, 'drift' => 0, 'missing' => 0, 'extra' => 0],
        'driftError' => null,
        'previousIndex' => null,
        'indexDelta' => null,
        ...$over,
    ];
}

beforeEach(function () {
    $this->clean = F::auditFixture('clean');
    $this->sloppy = F::auditFixture('sloppy');
    $this->report = [
        'auditedAt' => '2026-06-06T00:00:00.000Z',
        'entries' => [
            fleetOkEntry('warren', $this->clean->report, ['previousIndex' => 4, 'indexDelta' => -4]),
            fleetOkEntry('trellis', $this->sloppy->report, [
                'policy' => [
                    'failed' => true,
                    'results' => [[
                        'policy' => 'max-index',
                        'status' => 'fail',
                        'reasons' => [['code' => 'index-exceeds-max', 'message' => 'index exceeds max 0']],
                    ]],
                ],
                'drift' => ['match' => 3, 'allowed-delta' => 0, 'drift' => 2, 'missing' => 1, 'extra' => 0],
            ]),
            fleetOkEntry('drifty', $this->clean->report, [
                'drift' => null,
                'driftError' => 'canonical version 9.9.9 is not bundled (have 1.0.0)',
            ]),
            ['id' => 'gone', 'path' => '/abs/gone', 'ok' => false, 'error' => 'path not found or not a directory'],
        ],
        'summary' => ['ok' => 3, 'error' => 1, 'policyFailed' => 1],
    ];
});

afterEach(function () {
    ($this->clean->cleanup)();
    ($this->sloppy->cleanup)();
});

describe('fleet renderers', function () {
    describe('renderFleetTerminal', function () {
        test('renders the aggregate dashboard', function () {
            fleetGolden('report-terminal.txt', Report::renderFleetTerminal($this->report));
        });

        test('marks the index, policy failure, drift counts, delta, and errors inline', function () {
            $out = Report::renderFleetTerminal($this->report);
            expect($out)->toContain('trellis fleet')
                ->and($out)->toContain('lower is better')
                ->and($out)->toContain("{$this->clean->report['score']['index']}/100")
                ->and($out)->toContain('FAIL') // tripped declarative policy
                ->and($out)->toContain('drift 2 · miss 1')
                ->and($out)->toContain('-4') // improved vs previous run
                ->and($out)->toContain('new') // first run, no prior index
                ->and($out)->toContain('error: path not found or not a directory')
                ->and($out)->toContain('drift error: canonical version 9.9.9 is not bundled')
                ->and($out)->toContain('3 ok · 1 error · 1 policy failed');
        });

        test("projects each target's carried provider evidence per target, never aggregated", function () {
            // A real core audit of the fixture root with a requested-but-gated
            // provider — located unsupported evidence, never a clean zero.
            $report = Audit::auditWorkspace($this->clean->root, ['config' => P::providerAuditConfig(['sonarphp' => []])]);
            $out = Report::renderFleetTerminal([
                ...$this->report,
                'entries' => [fleetOkEntry('evidenced', $report), fleetOkEntry('native-only', $this->clean->report)],
            ]);
            expect($out)->toContain('sonarphp:unsupported');
            // A native-only target shows an explicit absence, not a zero or "complete".
            $row = array_values(array_filter(explode("\n", $out), static fn(string $l): bool => str_contains($l, 'native-only')))[0];
            expect(preg_split('/\s{2,}/', $row))->toContain('—');
        });
    });

    describe('renderFleetMarkdown', function () {
        test('renders a PR/issue-ready table', function () {
            fleetGolden('report-markdown.md', Report::renderFleetMarkdown($this->report));
        });

        test('keeps one row per target and carries the direction note', function () {
            $out = Report::renderFleetMarkdown($this->report);
            $rows = array_filter(explode("\n", $out), static fn(string $l): bool => str_starts_with($l, '| `'));
            expect($rows)->toHaveCount(4)
                ->and($out)->toContain('**lower is better**')
                ->and($out)->toContain("| `warren` | {$this->clean->report['score']['index']}/100 | complete |");
        });

        test('carries per-target provider evidence states in their own column', function () {
            $report = Audit::auditWorkspace($this->clean->root, ['config' => P::providerAuditConfig(['sonarphp' => []])]);
            $out = Report::renderFleetMarkdown([
                ...$this->report,
                'entries' => [fleetOkEntry('evidenced', $report), fleetOkEntry('native-only', $this->clean->report)],
            ]);
            expect($out)->toContain('| `evidenced` |')
                ->and($out)->toContain('| sonarphp:unsupported |')
                // A native-only target shows an explicit absence in the evidence column.
                ->and($out)->toContain('| — | 0 | ok |');
        });

        test('escapes pipes in notes (PHP addition)', function () {
            $out = Report::renderFleetMarkdown([
                ...$this->report,
                'entries' => [['id' => 'x', 'path' => '/abs/x', 'ok' => false, 'error' => 'a | b']],
            ]);
            expect($out)->toContain('| error: a \\| b |');
        });
    });

    describe('renderFleetJson (PHP addition)', function () {
        test('is the report itself, with each entry report encoded through the §6.4 contract', function () {
            $json = Report::renderFleetJson($this->report);
            expect(json_decode($json, true))->toEqual($this->report)
                ->and($json)->toContain(Trellis\Support\Json::pretty(['auditedAt' => '2026-06-06T00:00:00.000Z'])[0])
                // An entry report serializes exactly like the single-audit artifact.
                ->and($json)->toContain(str_replace("\n", "\n      ", Trellis\Report\AuditJson::renderAuditJson($this->clean->report)));
        });
    });
});
