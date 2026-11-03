<?php

declare(strict_types=1);

/*
 * Port of src/report/audit-json-providers.test.ts — JSON serialization of
 * the versioned report's provider-evidence area (SPEC §6.6, §16.6).
 *
 * JSON is the wire artifact: `renderAuditJson` emits exactly the schema
 * 1.2.0 report, and the serialize → load round trip through
 * `Trellis\Compare\Load::loadReportArtifact` preserves provider provenance,
 * statuses and evidence without loss — while 1.0.0 artifacts still load with
 * their original interpretation, unsupported versions fail clearly, and
 * malformed provider evidence is rejected at the schema boundary.
 *
 * As upstream, the reports are audits of a real clone-pair repository through
 * the core with a provider selection (CoreReports::audit) wherever the
 * phase-1 core can produce them: requested gated/undelivered providers, the
 * unrequested round trip, two equivalent provider-requesting audits, the
 * native-only default and the versioned-reading cases. Phase 1 delivers no
 * adapter, so the analyses only a delivered adapter emits (upstream's
 * binary-gated complete jscpd/knip cases) are the contract-validated entries
 * of tests/Report/Fixtures/RenderReports.php over its native clone-pair
 * stand-in (PHP provider ids: jscpd, dead-code-detector for knip, sonarphp
 * for sonarjs).
 */

use Trellis\Compare\Load;
use Trellis\Compare\ReportArtifactError;
use Trellis\Contract\Report;
use Trellis\Contract\Schema\SchemaError;
use Trellis\Report\AuditJson;
use Trellis\Support\Json;
use Trellis\Tests\Audit\Fixtures\ProviderFixtures;
use Trellis\Tests\Report\Fixtures\CoreReports;
use Trellis\Tests\Report\Fixtures\RenderReports;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->dir = TempDir::create('trellis-json-providers-');
    $this->repo = TempDir::create('trellis-json-providers-repo-');
    ProviderFixtures::seedClonePair($this->repo);
});

afterEach(function () {
    TempDir::remove($this->dir);
    TempDir::remove($this->repo);
});

/**
 * Persist a report exactly as the renderer emits it and load it back through the artifact boundary.
 *
 * @param array<string, mixed> $report
 * @return array<string, mixed>
 */
function reportRoundTrip(string $dir, string $name, array $report): array
{
    $path = $dir . '/' . $name;
    file_put_contents($path, AuditJson::renderAuditJson($report));

    return Load::loadReportArtifact($path);
}

/** Write raw JSON text as an artifact and load it (tampering goes through the same boundary). */
function reportLoadRaw(string $dir, string $name, string $text): array
{
    $path = $dir . '/' . $name;
    file_put_contents($path, $text);

    return Load::loadReportArtifact($path);
}

/**
 * The carried external analyses of a report.
 *
 * @param array<string, mixed> $report
 * @return list<array<string, mixed>>
 */
function reportExternalAnalyses(array $report): array
{
    return array_values(array_filter(
        Report::carriedAnalyses($report),
        static fn(array $analysis): bool => $analysis['provider']['kind'] === 'external',
    ));
}

/** The clone-pair stand-in carrying `$analyses` beside its native evidence (delivered-adapter evidence). */
function reportWithProviders(array ...$analyses): array
{
    return RenderReports::withAnalyses(RenderReports::clonePair(), $analyses);
}

describe('renderAuditJson round-trips provider evidence through the artifact boundary', function () {
    test("preserves a complete analysis's provenance, statuses and evidence without loss", function () {
        $report = reportWithProviders(RenderReports::jscpdComplete());
        $loaded = reportRoundTrip($this->dir, 'complete.json', $report);
        expect($loaded)->toEqual($report);
        $entry = reportExternalAnalyses($loaded)[0];
        expect($entry['provider']['kind'])->toBe('external')
            ->and($entry['provider']['id'])->toBe('jscpd')
            ->and($entry['provider']['toolVersion'])->toBe('5.2.1')
            ->and($entry['provider']['adapterVersion'])->toBe('0.1.0')
            ->and($entry['provider']['mode'])->toBe('exact');
        // The exact pinned option set travels with the entry.
        $optionKeys = array_keys($entry['provider']['options']);
        sort($optionKeys, SORT_STRING);
        expect($optionKeys)->toBe([
            'max-size', 'min-lines', 'min-tokens', 'no-gitignore', 'reporters', 'skip-comments', 'workers',
        ])->and($entry['provider']['options']['min-tokens'])->toBe(50)
            ->and($entry['state'])->toBe('complete')
            ->and($entry['scoring'])->toBe('advisory')
            ->and($entry['metricIds'])->toBe([])
            // Asserted coverage — never inferred from an exit status.
            ->and($entry['observedCoverage']['analyzedFiles'])->toBe(['src/CloneA.php', 'src/CloneB.php'])
            // Analysis identity: selection, parser and options survive intact.
            ->and($entry['analysis']['selection']['sourceSets'])->toBe(['production'])
            ->and($entry['analysis']['parser'])->toBe(['engine' => 'jscpd.tokenizer', 'version' => '5.2.1']);
        // Namespaced metrics and findings survive without loss.
        foreach ($entry['metrics'] as $metric) {
            expect($metric['id'])->toStartWith('provider.jscpd.');
        }
        foreach ($entry['findings'] as $finding) {
            expect($finding['kind'])->toStartWith('provider.jscpd.');
        }
        expect(array_column($entry['cloneEvidence'][0]['members'], 'path'))->toBe(['src/CloneA.php', 'src/CloneB.php']);
    });

    test('preserves mixed complete, incomplete and unsupported evidence with located reasons', function () {
        $report = reportWithProviders(RenderReports::jscpdIncomplete(), RenderReports::sonarphpUnsupported());
        $loaded = reportRoundTrip($this->dir, 'mixed.json', $report);
        expect($loaded)->toEqual($report)
            ->and($loaded['evidence']['completeness'])->toBe('incomplete')
            // Evidence incompleteness never flips the native score partial.
            ->and($loaded['score']['partial'])->toBeFalse();
        $byId = [];
        foreach (reportExternalAnalyses($loaded) as $entry) {
            $byId[$entry['provider']['id']] = $entry;
        }
        expect($byId['jscpd']['state'])->toBe('incomplete')
            ->and($byId['jscpd'])->toHaveKey('reason')
            ->and($byId['jscpd']['observedCoverage']['analyzedFiles'])->toBe([])
            ->and($byId['sonarphp']['state'])->toBe('unsupported')
            ->and($byId['sonarphp']['reason'])->toContain('deferred by docs/parity/contract.md');
    });

    test('preserves requested gated providers as located unsupported evidence', function () {
        $report = CoreReports::audit($this->repo, ['sonarphp' => []]);
        $loaded = reportRoundTrip($this->dir, 'undelivered.json', $report);
        expect($loaded)->toEqual($report)
            ->and($loaded['schemaVersion'])->toBe('1.2.0')
            ->and(array_map(static fn(array $e): string => $e['provider']['id'], reportExternalAnalyses($loaded)))->toBe(['sonarphp']);
        foreach (reportExternalAnalyses($loaded) as $entry) {
            expect($entry['state'])->toBe('unsupported')
                ->and($entry)->toHaveKey('reason')
                ->and($entry['scoring'])->toBe('advisory');
        }
        expect($loaded['evidence']['completeness'])->toBe('incomplete')
            ->and($loaded['score']['partial'])->toBeFalse();
    });

    test("preserves a complete reachability entry's candidates, assumptions and coverage", function () {
        $report = reportWithProviders(RenderReports::deadCodeComplete());
        $loaded = reportRoundTrip($this->dir, 'dead-code.json', $report);
        expect($loaded)->toEqual($report);
        $entry = array_values(array_filter(
            reportExternalAnalyses($loaded),
            static fn(array $e): bool => $e['provider']['id'] === 'dead-code-detector',
        ))[0];
        expect($entry['state'])->toBe('complete')
            ->and($entry['provider']['mode'])->toBe('contextual')
            ->and($entry['scoring'])->toBe('advisory')
            ->and($entry['observedCoverage']['analyzedFiles'])->toBe(['src/CloneA.php', 'src/CloneB.php']);
        foreach ($entry['metrics'] as $metric) {
            expect($metric['id'])->toStartWith('provider.dead-code-detector.');
        }
        $assumptions = array_values(array_filter(
            $entry['metrics'],
            static fn(array $m): bool => $m['id'] === 'provider.dead-code-detector.context.assumptions',
        ))[0];
        expect($assumptions['detail'])->toMatchArray(['ids' => [
            'dependency-context-unverified',
            'no-entries-declared',
            'no-public-surfaces-declared',
            'plugin-discovery-disabled',
        ]])->and(array_column($entry['findings'], 'kind'))->toBe([
            'provider.dead-code-detector.unused-file',
            'provider.dead-code-detector.unused-file',
        ])
            // The native score stays untouched by the advisory evidence.
            ->and($loaded['score']['partial'])->toBeFalse();
    });

    test('round-trips a contract-valid unrequested entry as an explicit absence', function () {
        // A contract-valid `unrequested` external entry appended to a core report.
        $carried = RenderReports::withAnalyses(CoreReports::audit($this->repo, ['sonarphp' => []]), [RenderReports::unrequested()]);
        expect(Report::auditReport()->parse($carried))->toEqual($carried);
        $loaded = reportRoundTrip($this->dir, 'unrequested.json', $carried);
        expect($loaded)->toEqual($carried);
        $zzz = array_values(array_filter(reportExternalAnalyses($loaded), static fn(array $e): bool => $e['provider']['id'] === 'zzz'));
        expect($zzz[0]['state'])->toBe('unrequested');
    });
});

describe('renderAuditJson determinism and stable fields', function () {
    test('serializes equivalent audits byte-identically apart from the volatile run block', function () {
        // Two provider-requesting audits of one repository (phase 1: located
        // unsupported entries; upstream: two complete jscpd runs).
        $providers = ['jscpd' => ['mode' => 'exact'], 'sonarphp' => []];
        $first = CoreReports::audit($this->repo, $providers);
        $second = CoreReports::audit($this->repo, $providers);
        expect(Report::measurementPayload($second))->toEqual(Report::measurementPayload($first));
        $stable = static fn(array $report): string => AuditJson::renderAuditJson(Report::measurementPayload($report));
        expect($stable($second))->toBe($stable($first));
        // The round trip is idempotent: loading the artifact and re-rendering it produces the same bytes.
        $loaded = reportRoundTrip($this->dir, 'stable.json', $first);
        expect($stable($loaded))->toBe($stable($first))
            ->and(AuditJson::renderAuditJson($loaded))->toBe(AuditJson::renderAuditJson($first));
    });

    test('keeps a default native-only audit native-only on the wire', function () {
        $parsed = Json::decode(AuditJson::renderAuditJson(CoreReports::audit($this->repo, [])));
        expect($parsed['schemaVersion'])->toBe('1.2.0');
        // The evidence area is mandatory — with native entries only.
        foreach (Report::carriedAnalyses($parsed) as $entry) {
            expect($entry['provider']['kind'])->toBe('native');
        }
        expect(reportExternalAnalyses($parsed))->toBe([]);
        foreach (array_keys($parsed['metrics']) as $metricId) {
            expect((string) $metricId)->not->toStartWith('provider.');
        }
        foreach ($parsed['findings'] as $finding) {
            expect($finding['kind'])->not->toStartWith('provider.');
        }
    });

    test('keeps native score contributions native: they sum to the index and reference no provider metric', function () {
        $report = reportWithProviders(RenderReports::jscpdComplete());
        $sum = array_sum(array_column($report['score']['contributions'], 'points'));
        expect($sum)->toEqualWithDelta($report['score']['index'], 1e-6);
        foreach ($report['score']['contributions'] as $contribution) {
            foreach ($contribution['metricIds'] as $metricId) {
                expect($report['metrics'])->toHaveKey($metricId)
                    ->and($metricId)->not->toStartWith('provider.');
            }
        }
    });
});

describe('renderAuditJson versioned reading and the schema boundary', function () {
    test('still renders and loads a pre-provider (1.0.0) artifact with its original interpretation', function () {
        $report = CoreReports::audit($this->repo, []);
        $legacy = $report;
        unset($legacy['evidence']);
        $legacy['schemaVersion'] = '1.0.0';
        $loaded = reportLoadRaw($this->dir, 'legacy.json', AuditJson::renderAuditJson($legacy));
        expect($loaded['schemaVersion'])->toBe('1.0.0')
            ->and(Report::carriedAnalyses($loaded))->toBe([])
            ->and($loaded['score']['index'])->toBe($report['score']['index']);
    });

    test('fails clearly on an unsupported schema version, naming the supported ones', function () {
        $report = CoreReports::audit($this->repo, []);
        $future = [...$report, 'schemaVersion' => '2.0.0'];
        // The renderer refuses it at the schema discriminator, naming the supported versions …
        expect(fn() => AuditJson::renderAuditJson($future))->toThrow("Expected '1.0.0' | '1.1.0' | '1.2.0'");
        // … and the artifact boundary refuses it actionably.
        $raw = Report::auditReport()->dump($report);
        $raw['schemaVersion'] = '2.0.0';
        $load = fn() => reportLoadRaw($this->dir, 'future.json', Json::encode($raw));
        expect($load)->toThrow(ReportArtifactError::class, 'unsupported report schema version "2.0.0"')
            ->and($load)->toThrow(ReportArtifactError::class, '1.0.0, 1.1.0');
    });

    test('rejects malformed provider evidence at the schema boundary before publishing', function () {
        $report = CoreReports::audit($this->repo, ['sonarphp' => []]);
        $entry = reportExternalAnalyses($report)[0];
        // Measured output without the analysis identity that produced it.
        $fabricated = $report;
        $fabricated['evidence']['analyses'] = [
            ...array_values(array_filter(
                $report['evidence']['analyses'],
                static fn(array $candidate): bool => $candidate['provider']['id'] !== $entry['provider']['id'],
            )),
            [
                ...array_diff_key($entry, ['analysis' => true]),
                'metrics' => [['id' => 'provider.sonarphp.pairs', 'state' => 'complete', 'value' => 0, 'unit' => 'count']],
            ],
        ];
        expect(fn() => AuditJson::renderAuditJson($fabricated))->toThrow(SchemaError::class)
            ->and(fn() => reportLoadRaw($this->dir, 'fabricated.json', Json::encode(Report::auditReport()->dump($fabricated))))
            ->toThrow(ReportArtifactError::class, 'invalid audit report');
    });

    test('rejects an external entry that claims a native metric id', function () {
        $report = CoreReports::audit($this->repo, ['sonarphp' => []]);
        $nativeMetricId = array_key_first($report['metrics']);
        $entry = reportExternalAnalyses($report)[0];
        $claiming = $report;
        $claiming['evidence']['analyses'][] = [
            ...$entry,
            'provider' => [...$entry['provider'], 'id' => 'zzz'],
            'metricIds' => [$nativeMetricId],
        ];
        expect(fn() => AuditJson::renderAuditJson($claiming))->toThrow(SchemaError::class);
    });
});
