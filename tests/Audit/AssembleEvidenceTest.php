<?php

declare(strict_types=1);

/*
 * Port of src/audit/assemble-evidence.test.ts — evidence-area assembly (SPEC
 * §6.6, trellis-a24d): the report fold carries per-analysis provenance/status
 * with the declared scoring roles and metric ownership, keeps overall
 * evidence completeness independent from score completeness, and never
 * duplicates native measured output per entry.
 */

use Trellis\Audit\Assemble;
use Trellis\Audit\Providers;
use Trellis\Contract\Version;
use Trellis\Scoring\Sloppiness;
use Trellis\Tests\Audit\Fixtures\Fakes;
use Trellis\Tests\Contract\Fixtures\ReportFixtures;

/** @return array<string, mixed> */
function auditEmptyMeasurements(): array
{
    return [
        'source' => Fakes::source(),
        'syntax' => Fakes::syntax([]),
        'analyses' => [],
        'safeguards' => ['results' => [], 'findings' => []],
    ];
}

/**
 * One measured analysis's evidence contribution over the fixture identity.
 *
 * @param list<array<string, mixed>> $metrics
 * @param array{findings?: list<array<string, mixed>>, providerId?: string, scoring?: string, state?: string, metricIds?: list<string>} $overrides
 * @return array<string, mixed>
 */
function auditContribution(array $metrics, array $overrides = []): array
{
    $providerId = $overrides['providerId'] ?? 'trellis.duplication';
    $scoring = $overrides['scoring'] ?? 'scored';
    $state = $overrides['state'] ?? 'complete';
    $findings = $overrides['findings'] ?? [];
    $result = ['provider' => [...ReportFixtures::fixtureNativeProvider(), 'id' => $providerId], 'state' => $state];
    if ($state === 'complete') {
        $result['analysis'] = ReportFixtures::fixtureNativeAnalysisIdentity();
        $result['observedCoverage'] = ['analyzedFiles' => [], 'diagnostics' => [], 'unsupported' => []];
    } else {
        // A native analysis identity over a two-file selection with a parse-diagnostic gap.
        $result['reason'] = '1 selected file produced parse diagnostics';
        $result['analysis'] = [
            'selection' => [
                'sourceSets' => ['production'],
                'files' => [
                    ['path' => 'src/A.php', 'fingerprint' => str_repeat('a', 64)],
                    ['path' => 'src/B.php', 'fingerprint' => str_repeat('b', 64)],
                ],
            ],
            'parser' => ['engine' => 'trellis.php-parser', 'version' => '5.9.0'],
            'options' => [],
        ];
        $result['observedCoverage'] = [
            'analyzedFiles' => ['src/A.php'],
            'diagnostics' => [['path' => 'src/B.php', 'message' => 'parse error']],
            'unsupported' => [],
        ];
    }
    // The real wrapped runs carry their measured output on the result too —
    // assembly must never duplicate it per entry.
    $result['metrics'] = $metrics;
    $result['findings'] = $findings;
    $ids = array_map(static fn(array $metric): string => $metric['id'], $metrics);
    sort($ids, SORT_STRING);

    return [
        'metrics' => $metrics,
        'findings' => $findings,
        'result' => $result,
        'scoring' => $scoring,
        'metricIds' => $overrides['metricIds'] ?? $ids,
    ];
}

describe('assembleReport evidence area', function () {
    test('carries per-analysis provenance, roles and ownership, ordered by provider id', function () {
        $metrics = Fakes::requiredMetrics();
        $inputs = [
            auditContribution(array_slice($metrics, 0, 3), ['providerId' => 'trellis.duplication']),
            auditContribution(array_slice($metrics, 3), ['providerId' => 'trellis.complexity']),
        ];
        $report = Assemble::assembleReport(['analyses' => $inputs] + auditEmptyMeasurements(), Sloppiness::scoreSloppiness($metrics));
        expect($report['schemaVersion'])->toBe(Version::SCHEMA_VERSION);
        $analyses = $report['evidence']['analyses'];
        expect(array_map(static fn(array $a): string => $a['provider']['id'], $analyses))
            ->toBe(['trellis.complexity', 'trellis.duplication']);
        $owned = [];
        foreach ($analyses as $analysis) {
            expect($analysis['scoring'])->toBe('scored')
                // Native evidence lives in the report's areas, never duplicated per entry.
                ->and(array_key_exists('metrics', $analysis))->toBeFalse()
                ->and(array_key_exists('findings', $analysis))->toBeFalse()
                ->and(array_key_exists('cloneEvidence', $analysis))->toBeFalse();
            foreach ($analysis['metricIds'] as $metricId) {
                expect(array_key_exists($metricId, $report['metrics']))->toBeTrue();
                $owned[] = $metricId;
            }
        }
        sort($owned, SORT_STRING);
        $keys = array_keys($report['metrics']);
        sort($keys, SORT_STRING);
        expect($owned)->toBe($keys);
    });

    test('an incomplete advisory analysis degrades the evidence without flipping the score (AC1)', function () {
        $scored = auditContribution(Fakes::requiredMetrics(), ['providerId' => 'trellis.duplication']);
        $advisory = auditContribution([Fakes::metric('complexity.cc.p50.test', 3)], [
            'providerId' => 'trellis.complexity',
            'scoring' => 'advisory',
            'state' => 'incomplete',
        ]);
        $metrics = [...$scored['metrics'], ...$advisory['metrics']];
        $report = Assemble::assembleReport(
            ['analyses' => [$scored, $advisory]] + auditEmptyMeasurements(),
            Sloppiness::scoreSloppiness($metrics),
        );
        expect($report['evidence']['completeness'])->toBe('incomplete')
            ->and($report['score']['partial'])->toBeFalse()
            ->and($report['completeness'])->toBe('complete');
    });

    test('a scored analysis gap keeps the headline partial (AC1)', function () {
        $metrics = array_map(
            static fn(array $metric): array => [...$metric, 'state' => 'incomplete', 'reason' => '1 selected file produced parse diagnostics'],
            Fakes::requiredMetrics(),
        );
        $scored = auditContribution($metrics, ['providerId' => 'trellis.duplication', 'state' => 'incomplete']);
        // The scorer flags the incomplete metrics partial; the declared scored
        // input agrees — the assembled headline stays honest.
        $report = Assemble::assembleReport(['analyses' => [$scored]] + auditEmptyMeasurements(), Sloppiness::scoreSloppiness($metrics));
        expect($report['score']['partial'])->toBeTrue()
            ->and($report['evidence']['completeness'])->toBe('incomplete');
    });

    test('refuses a score that disagrees with the declared scored inputs', function () {
        // A scored analysis that shows a gap demands a partial headline; a
        // scorer that saw only complete metrics says otherwise — assembly must
        // reject the mismatch rather than publish either lie.
        $scored = auditContribution(Fakes::requiredMetrics(), ['providerId' => 'trellis.duplication', 'state' => 'incomplete']);
        expect(fn() => Assemble::assembleReport(
            ['analyses' => [$scored]] + auditEmptyMeasurements(),
            Sloppiness::scoreSloppiness($scored['metrics']),
        ))->toThrow(RuntimeException::class, 'partial');
    });

    test('folds provider results as advisory entries in provider-id order, outside the native areas', function () {
        // PHP-only: the phase-1 provider seam's located unsupported evidence
        // joins the area without metrics, findings or score influence (§16.5).
        $metrics = Fakes::requiredMetrics();
        $native = auditContribution($metrics, ['providerId' => 'trellis.duplication']);
        $report = Assemble::assembleReport(
            [
                'analyses' => [$native],
                'providers' => [Providers::undeliveredProviderEvidence('sonarphp'), Providers::undeliveredProviderEvidence('jscpd')],
            ] + auditEmptyMeasurements(),
            Sloppiness::scoreSloppiness($metrics),
        );
        $analyses = $report['evidence']['analyses'];
        expect(array_map(static fn(array $a): string => $a['provider']['id'], $analyses))
            ->toBe(['jscpd', 'sonarphp', 'trellis.duplication'])
            ->and($analyses[0]['scoring'])->toBe('advisory')
            ->and($analyses[0]['metricIds'])->toBe([])
            ->and($analyses[0]['state'])->toBe('unsupported')
            ->and($report['evidence']['completeness'])->toBe('incomplete')
            ->and($report['score']['partial'])->toBeFalse()
            ->and($report['completeness'])->toBe('complete')
            ->and(array_keys($report['metrics']))->toBe(array_column($metrics, 'id'));
    });
});
