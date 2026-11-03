<?php

declare(strict_types=1);

/*
 * Pins the five render-fixture repositories of AuditFixtures (port of
 * src/report/audit-fixtures.ts) to the presentation surface each one exists
 * to cover, as measured by the real core. Upstream has no test of its own for
 * the fixture module (its renderer suites consume it, as tests/Report does
 * through CoreReports); these assertions pin what each fixture measures, so a
 * core change that moves a renderer expectation fails here first.
 */

use Trellis\Contract\Report;
use Trellis\Report\AuditJson;
use Trellis\Tests\Audit\Fixtures\AuditFixtures as F;

/** @return array<string, mixed> */
function auditFixtureReport(string $kind): array
{
    $fixture = F::auditFixture($kind);
    try {
        expect(is_dir($fixture->root))->toBeTrue();

        return $fixture->report;
    } finally {
        ($fixture->cleanup)();
        expect(is_dir($fixture->root))->toBeFalse();
    }
}

describe('auditFixture', function () {
    test('audits every fixture kind through the core into a valid, pinned report', function () {
        foreach (F::FIXTURE_KINDS as $kind) {
            $report = auditFixtureReport($kind);
            expect(Report::auditReport()->parse($report))->toEqual($report)
                ->and($report['run']['auditedAt'])->toBe(F::FIXTURE_NOW)
                ->and($report['repo']['identity'])->toBe("fixture/{$kind}");
        }
    });

    test('clean is a healthy workspace: index 0, complete, no findings', function () {
        $report = auditFixtureReport('clean');
        expect($report['score']['index'])->toBe(0)
            ->and($report['completeness'])->toBe('complete')
            ->and($report['findings'])->toBe([])
            ->and($report['sourceCoverage']['production']['files'])->toBe(2)
            ->and($report['sourceCoverage']['test']['files'])->toBe(1);
    });

    test('sloppy carries every ranked finding kind and a non-zero index', function () {
        $report = auditFixtureReport('sloppy');
        $kinds = array_values(array_unique(array_column($report['findings'], 'kind')));
        expect($kinds)->toBe(['complexity.hotspot', 'duplication.clone-group', 'import-cycle'])
            ->and($report['score']['index'])->toBe(54)
            ->and($report['completeness'])->toBe('complete');
    });

    test('mixed-language reports the non-PHP sources as unsupported coverage', function () {
        $report = auditFixtureReport('mixed-language');
        expect($report['sourceCoverage']['unsupported'])->toBe(['files' => 2, 'note' => 'non-PHP sources, not analyzed'])
            ->and($report['score']['index'])->toBe(0)
            ->and($report['completeness'])->toBe('complete');
    });

    test('incomplete degrades to a partial headline with the cycle still reported', function () {
        $report = auditFixtureReport('incomplete');
        expect($report['completeness'])->toBe('incomplete')
            ->and($report['score']['partial'])->toBeTrue()
            ->and(array_column($report['findings'], 'kind'))->toBe(['import-cycle']);
    });

    test('function-free is declaration-only with not-applicable ratios and a zero index', function () {
        $report = auditFixtureReport('function-free');
        expect($report['sourceCoverage']['declaration-only']['files'])->toBe(1)
            ->and($report['score']['index'])->toBe(0)
            ->and($report['metrics']['erosion.eroded-share.production']['state'])->toBe('not-applicable')
            ->and($report['metrics']['duplication.density.production']['state'])->toBe('not-applicable');
    });

    test('renders byte-deterministically across fresh fixture repositories', function () {
        $first = auditFixtureReport('sloppy');
        $second = auditFixtureReport('sloppy');
        // Only the temp root (and the wall-clock duration) differ between two
        // fresh repositories.
        $normalize = static function (array $report): string {
            $report['repo']['root'] = '/fixture';
            unset($report['run']['durationMs']);

            return AuditJson::renderAuditJson($report);
        };
        expect($normalize($first))->toBe($normalize($second));
    });

    test('rejects an unknown fixture kind', function () {
        expect(fn() => F::auditFixture('mystery'))->toThrow(InvalidArgumentException::class, 'unknown fixture kind');
    });
});
