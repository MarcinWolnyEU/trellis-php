<?php

declare(strict_types=1);

/*
 * Port of src/audit/assemble.test.ts — the pure report fold (SPEC §6.4,
 * trellis-ef85): metric collection, finding order, source coverage, and the
 * schema-validated assembly with its honesty invariants.
 */

use Trellis\Audit\Assemble;
use Trellis\Contract\Report;
use Trellis\Contract\Version;
use Trellis\Scoring\Sloppiness;
use Trellis\Tests\Audit\Fixtures\Fakes;
use Trellis\Tests\Contract\Fixtures\ReportFixtures;

/**
 * Minimal analysis stubs carrying only what assembly consumes: one measured
 * analysis (a complete native pass over the fake inventory) owning every
 * metric it emits, scored — the registry-derived declarations the real audit
 * supplies (Audit.php).
 *
 * @param list<array<string, mixed>> $metrics
 * @param list<array<string, mixed>> $findings
 * @return array<string, mixed>
 */
function auditFakeMeasurements(array $metrics, array $findings = []): array
{
    $ids = array_map(static fn(array $metric): string => $metric['id'], $metrics);
    sort($ids, SORT_STRING);

    return [
        'source' => Fakes::source(),
        'syntax' => Fakes::syntax([]),
        'analyses' => [[
            'metrics' => $metrics,
            'findings' => $findings,
            'result' => [
                'provider' => ReportFixtures::fixtureNativeProvider(),
                'state' => 'complete',
                'analysis' => ReportFixtures::fixtureNativeAnalysisIdentity(),
                'observedCoverage' => ['analyzedFiles' => [], 'diagnostics' => [], 'unsupported' => []],
            ],
            'scoring' => 'scored',
            'metricIds' => $ids,
        ]],
        'safeguards' => ['results' => [], 'findings' => []],
    ];
}

describe('collectMetrics', function () {
    test('sorts metrics by id across sources', function () {
        $collected = Assemble::collectMetrics([
            ['metrics' => [Fakes::metric('b.two', 2), Fakes::metric('a.one', 1)]],
            ['metrics' => [Fakes::metric('c.three', 3)]],
        ]);
        expect(array_column($collected, 'id'))->toBe(['a.one', 'b.two', 'c.three']);
    });

    test('throws on a duplicate metric id across analyzers', function () {
        expect(fn() => Assemble::collectMetrics([
            ['metrics' => [Fakes::metric('a.one', 1)]],
            ['metrics' => [Fakes::metric('a.one', 2)]],
        ]))->toThrow(LogicException::class, 'duplicate metric id "a.one"');
    });
});

describe('orderFindings', function () {
    test("groups kinds lexicographically while preserving each producer's internal order", function () {
        $ordered = Assemble::orderFindings([
            ['findings' => [Fakes::finding('import-cycle', 'b.php', 5), Fakes::finding('complexity.hotspot', 'z.php')]],
            ['findings' => [Fakes::finding('complexity.hotspot', 'a.php'), Fakes::finding('import-cycle', 'a.php', 2)]],
        ]);
        expect(array_map(static fn(array $f): string => "{$f['kind']}:{$f['path']}", $ordered))->toBe([
            'complexity.hotspot:z.php',
            'complexity.hotspot:a.php',
            'import-cycle:b.php',
            'import-cycle:a.php',
        ]);
    });

    test('returns an empty list when no producer has findings', function () {
        expect(Assemble::orderFindings([['findings' => []], ['findings' => []]]))->toBe([]);
    });
});

describe('reportCoverage', function () {
    test('pairs per-scope file counts with measured code lines', function () {
        $source = Fakes::source([
            ['path' => 'src/A.php', 'sourceSet' => 'production', 'packagePath' => '.', 'rule' => 'default'],
            ['path' => 'tests/ATest.php', 'sourceSet' => 'test', 'packagePath' => '.', 'rule' => 'test-basename'],
            ['path' => 'src/Types.stub.php', 'sourceSet' => 'declaration-only', 'packagePath' => '.', 'rule' => 'decl'],
        ]);
        $syntax = Fakes::syntax([
            Fakes::file('src/A.php', 'production', "<?php\n\$a = 1;\n\$b = 2;\n"),
            Fakes::file('tests/ATest.php', 'test', "<?php\n\$t = 1;\n"),
            Fakes::file('src/Types.stub.php', 'declaration-only', "<?php\n\ninterface D {}\n"),
        ]);
        $coverage = Assemble::reportCoverage($source, $syntax);
        // `<?php` alone is an open tag, never code (conventions §6.3).
        expect($coverage['production'])->toBe(['files' => 1, 'sloc' => 2])
            ->and($coverage['test'])->toBe(['files' => 1, 'sloc' => 1])
            ->and($coverage['declaration-only'])->toBe(['files' => 1, 'sloc' => 1])
            ->and(array_key_exists('generated', $coverage))->toBeFalse();
    });

    test('reports excluded and unsupported surface as counts only', function () {
        $source = Fakes::source(
            [['path' => 'src/A.php', 'sourceSet' => 'production', 'packagePath' => '.', 'rule' => 'default']],
            excluded: [['path' => 'dist/Out.php', 'reason' => 'build-output']],
            unsupported: ['files' => 2, 'byExtension' => ['.py' => 2]],
        );
        $syntax = Fakes::syntax([Fakes::file('src/A.php', 'production', "<?php\n\$a = 1;\n")]);
        $coverage = Assemble::reportCoverage($source, $syntax);
        expect($coverage['excluded']['files'])->toBe(1)
            ->and(array_key_exists('sloc', $coverage['excluded']))->toBeFalse()
            ->and($coverage['unsupported']['files'])->toBe(2)
            ->and(array_key_exists('sloc', $coverage['unsupported']))->toBeFalse();
    });

    test('omits sloc for a measured set with no parsed files', function () {
        $coverage = Assemble::reportCoverage(Fakes::source(), Fakes::syntax([]));
        expect($coverage)->toBe(['production' => ['files' => 0], 'test' => ['files' => 0]]);
    });
});

describe('assembleReport', function () {
    test('assembles a schema-valid report with sorted metrics and grouped findings', function () {
        $metrics = Fakes::requiredMetrics();
        $findings = [Fakes::finding('import-cycle', 'b.php'), Fakes::finding('complexity.hotspot', 'a.php')];
        $report = Assemble::assembleReport(auditFakeMeasurements($metrics, $findings), Sloppiness::scoreSloppiness($metrics));
        expect(Report::auditReport()->parse($report))->toEqual($report)
            ->and($report['schemaVersion'])->toBe(Version::SCHEMA_VERSION)
            ->and($report['completeness'])->toBe('complete')
            ->and($report['score']['partial'])->toBeFalse();
        $ids = array_keys($report['metrics']);
        $sorted = $ids;
        sort($sorted, SORT_STRING);
        expect($ids)->toBe($sorted)
            ->and(array_column($report['findings'], 'kind'))->toBe(['complexity.hotspot', 'import-cycle'])
            ->and($report['repo'])->toBe(['root' => '/fixture', 'identity' => 'fixture'])
            ->and(array_key_exists('run', $report))->toBeFalse();
    });

    test('attaches run metadata only when provided', function () {
        $metrics = Fakes::requiredMetrics();
        $report = Assemble::assembleReport(auditFakeMeasurements($metrics), Sloppiness::scoreSloppiness($metrics), [
            'auditedAt' => '2026-01-02T03:04:05.000Z',
            'durationMs' => 12,
        ]);
        expect($report['run'])->toBe(['auditedAt' => '2026-01-02T03:04:05.000Z', 'durationMs' => 12]);
    });

    test('rolls an incomplete metric up to an incomplete, partial report', function () {
        $metrics = [
            ...Fakes::requiredMetrics(),
            Fakes::metric('graph.edges.unresolved', 1, ['state' => 'incomplete', 'reason' => '1 unresolved']),
        ];
        $report = Assemble::assembleReport(auditFakeMeasurements($metrics), Sloppiness::scoreSloppiness($metrics));
        expect($report['completeness'])->toBe('incomplete')
            ->and($report['score']['partial'])->toBeTrue();
    });

    test('refuses to publish a report whose score disagrees with its metrics', function () {
        // scoreSloppiness([]) flags missing required metrics (partial), but the
        // fabricated complete metric set rolls up complete — the §6.4 invariant
        // must reject the mismatch rather than publish a misleading headline.
        $metrics = Fakes::requiredMetrics();
        expect(fn() => Assemble::assembleReport(auditFakeMeasurements($metrics), Sloppiness::scoreSloppiness([])))
            ->toThrow(RuntimeException::class);
    });

    test('omits repo identity when the root package has no manifest name', function () {
        $metrics = Fakes::requiredMetrics();
        $measurements = auditFakeMeasurements($metrics);
        $measurements['source'] = Fakes::source(packages: [['path' => '.', 'hasManifest' => false, 'declared' => false]]);
        $report = Assemble::assembleReport($measurements, Sloppiness::scoreSloppiness($metrics));
        expect($report['repo'])->toBe(['root' => '/fixture']);
    });

    test('renders an empty metrics map and options as JSON objects through the schema', function () {
        // PHP cannot tell `{}` from `[]`; the contract schema's dump restores
        // the object shape (conventions §3).
        $metrics = Fakes::requiredMetrics();
        $report = Assemble::assembleReport(auditFakeMeasurements($metrics), Sloppiness::scoreSloppiness($metrics));
        $json = json_encode(Report::auditReport()->dump($report), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        expect($json)->toContain('"options":{}');
    });
});
