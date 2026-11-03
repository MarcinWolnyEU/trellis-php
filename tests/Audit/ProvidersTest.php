<?php

declare(strict_types=1);

/*
 * Port of src/audit/providers.test.ts — declarative provider selection
 * through the core (SPEC §16.3–16.5, trellis-15e3) at the trellis-php
 * phase-1 seam (conventions §6.7): the default selects only native analyses
 * and stays byte-identical; every requested PHP provider (jscpd, deptrac,
 * dead-code-detector, the gated sonarphp) resolves to located `unsupported`
 * evidence with the capability table's recorded reason — advisory, unscored,
 * never displacing native results — and nothing is staged or launched.
 *
 * Not ported (no delivered adapter in phase 1; see docs/parity/audit.md):
 * the real-binary jscpd and dependency-cruiser cases, the pinned-tool
 * resolution failures (unresolvable / incompatible pin), the below-threshold
 * incomplete jscpd case, staging failures and cancellation propagation.
 */

use Trellis\Audit\Audit;
use Trellis\Audit\Providers;
use Trellis\Contract\AnalysisResult;
use Trellis\Contract\Config;
use Trellis\Contract\Report;
use Trellis\Discovery\Inventory as Discovery;
use Trellis\Providers\Capabilities;
use Trellis\Tests\Audit\Fixtures\ProviderFixtures as P;
use Trellis\Tests\Audit\Fixtures\Snapshot;
use Trellis\Tests\Support\TempDir;

/** A small declarative architecture request (one runtime cycle rule, one unresolved rule). */
const AUDIT_ARCHITECTURE_RULES = [
    ['kind' => 'cycle', 'name' => 'no-runtime-cycles', 'edges' => ['runtime']],
    ['kind' => 'unresolved', 'name' => 'no-unresolved-references'],
];

beforeEach(function () {
    $this->repo = TempDir::create('trellis-providers-');
    $this->inventory = fn() => Discovery::discoverSourceInventory($this->repo);
    $this->everyProvider = fn() => Config::auditConfig()->parse([
        'providers' => [
            'jscpd' => ['mode' => 'exact'],
            'deptrac' => ['rules' => AUDIT_ARCHITECTURE_RULES],
            'dead-code-detector' => ['entries' => ['src/CloneA.php'], 'tests' => 'excluded'],
            'sonarphp' => [],
        ],
    ]);
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('providerExecutionPlan', function () {
    test('translates the declarative selection deterministically, sorted by provider id', function () {
        $plan = Providers::providerExecutionPlan(P::providerAuditConfig([
            'jscpd' => ['mode' => 'near'],
            'sonarphp' => [],
            'dead-code-detector' => [],
        ]));
        expect($plan)->toBe([
            ['providerId' => 'dead-code-detector', 'request' => []],
            ['providerId' => 'jscpd', 'mode' => 'near'],
            ['providerId' => 'sonarphp'],
        ])->and(Providers::providerExecutionPlan(P::providerAuditConfig([])))->toBe([]);
        $near = P::providerAuditConfig(['jscpd' => ['mode' => 'near']]);
        expect(Providers::providerExecutionPlan($near))->toBe(Providers::providerExecutionPlan($near));
    });

    test('translates the declarative architecture request into one plan entry', function () {
        $request = ['rules' => AUDIT_ARCHITECTURE_RULES];
        expect(Providers::providerExecutionPlan(P::providerAuditConfig(['deptrac' => $request])))
            ->toBe([['providerId' => 'deptrac', 'request' => $request]])
            ->and(Providers::providerExecutionPlan(P::providerAuditConfig(['jscpd' => ['mode' => 'exact'], 'deptrac' => $request])))
            ->toBe([
                ['providerId' => 'deptrac', 'request' => $request],
                ['providerId' => 'jscpd', 'mode' => 'exact'],
            ]);
    });

    test('plans every PHP provider id of the parsed configuration', function () {
        $plan = Providers::providerExecutionPlan(($this->everyProvider)());
        expect(array_column($plan, 'providerId'))->toBe(['dead-code-detector', 'deptrac', 'jscpd', 'sonarphp']);
        $ids = Capabilities::supportedProviderIds();
        sort($ids, SORT_STRING);
        expect(array_column($plan, 'providerId'))->toBe($ids);
    });
});

describe('default configuration selects only native analyses', function () {
    test('an absent and an empty providers block produce byte-identical native reports', function () {
        P::seedClonePair($this->repo);
        $absent = Audit::auditWorkspace($this->repo, ['now' => P::pinned()]);
        $empty = Audit::auditWorkspace($this->repo, ['config' => P::providerAuditConfig([]), 'now' => P::pinned()]);
        expect(Report::measurementPayload($empty))->toBe(Report::measurementPayload($absent))
            // No provider is carried: absence reads as unrequested (§6.6).
            ->and(P::carriedProviderIds($absent))->toBe([
                'trellis.complexity',
                'trellis.dependency-graph',
                'trellis.duplication',
                'trellis.import-cycles',
            ])
            ->and(P::evidenceArea($absent)['completeness'])->toBe('complete');
    });

    test('a default audit creates no scratch and launches nothing', function () {
        P::seedClonePair($this->repo);
        $before = P::stagedScratchCount();
        $report = Audit::auditWorkspace($this->repo, ['now' => P::pinned()]);
        expect(P::carriedProviderIds($report))->toHaveCount(4)
            ->and(P::stagedScratchCount())->toBe($before);
    });
});

describe('a requested provider is located unsupported evidence in phase 1', function () {
    test('every PHP provider joins the evidence area as advisory unsupported evidence, native results untouched', function () {
        P::seedClonePair($this->repo);
        $native = Audit::auditWorkspace($this->repo, ['now' => P::pinned()]);
        $files = Snapshot::files($this->repo);
        $before = P::stagedScratchCount();
        $enriched = Audit::auditWorkspace($this->repo, ['config' => ($this->everyProvider)(), 'now' => P::pinned()]);
        // The report validates; nothing was staged or written.
        expect(Report::auditReport()->parse($enriched))->toEqual($enriched)
            ->and(P::stagedScratchCount())->toBe($before)
            ->and(Snapshot::files($this->repo))->toBe($files)
            // Native measurement, score and findings are identical (§16.5).
            ->and($enriched['score'])->toBe($native['score'])
            ->and($enriched['metrics'])->toBe($native['metrics'])
            ->and($enriched['findings'])->toBe($native['findings'])
            ->and($enriched['completeness'])->toBe('complete')
            ->and($enriched['score']['partial'])->toBeFalse()
            // The unsupported entries are evidence gaps, never a clean result.
            ->and(P::evidenceArea($enriched)['completeness'])->toBe('incomplete')
            ->and(P::carriedProviderIds($enriched))->toBe([
                'dead-code-detector',
                'deptrac',
                'jscpd',
                'sonarphp',
                'trellis.complexity',
                'trellis.dependency-graph',
                'trellis.duplication',
                'trellis.import-cycles',
            ]);
        foreach (['dead-code-detector', 'deptrac', 'jscpd', 'sonarphp'] as $providerId) {
            $entry = P::providerEntry($enriched, $providerId);
            expect($entry['scoring'])->toBe('advisory')
                ->and($entry['metricIds'])->toBe([])
                ->and($entry['state'])->toBe('unsupported')
                ->and($entry['provider'])->toBe([
                    'kind' => 'external',
                    'id' => $providerId,
                    'toolVersion' => '0.0.0',
                    'adapterVersion' => '0.0.0',
                    'mode' => 'capability-request',
                    'options' => [],
                ])
                ->and($entry['reason'])->toStartWith(Capabilities::PHASE1_REASON);
            foreach (['analysis', 'observedCoverage', 'metrics', 'findings', 'cloneEvidence'] as $field) {
                expect(array_key_exists($field, $entry))->toBeFalse();
            }
        }
        foreach (array_keys($enriched['metrics']) as $id) {
            expect(str_starts_with((string) $id, 'provider.'))->toBeFalse();
        }
    });

    test('folds deterministically across runs', function () {
        P::seedClonePair($this->repo);
        $config = P::providerAuditConfig(['jscpd' => ['mode' => 'exact']]);
        $first = Providers::runProviderAnalyses($this->repo, ($this->inventory)(), $config);
        $second = Providers::runProviderAnalyses($this->repo, ($this->inventory)(), $config);
        expect($second)->toBe($first)
            ->and($first[0]['provider']['mode'])->toBe('capability-request')
            ->and($first[0]['reason'])->toBe(Capabilities::PHASE1_REASON);
        AnalysisResult::analysisResult()->parse($first[0]);
    });

    test('a requested gated capability is located unsupported evidence', function () {
        P::seedClonePair($this->repo);
        $results = Providers::runProviderAnalyses($this->repo, ($this->inventory)(), P::providerAuditConfig(['sonarphp' => []]));
        expect(array_map(static fn(array $r): string => $r['provider']['id'], $results))->toBe(['sonarphp']);
        foreach ($results as $result) {
            expect($result['state'])->toBe('unsupported')
                ->and($result['provider']['kind'])->toBe('external');
            AnalysisResult::analysisResult()->parse($result);
        }
        expect($results[0]['reason'])->toContain(Capabilities::PHASE1_REASON)
            ->and($results[0]['reason'])->toContain('gated like upstream SonarJS')
            ->and($results[0]['reason'])->toContain('(deferred by docs/parity/contract.md, issue trellis-db3e; prerequisite trellis-7f5d)');
    });

    test('an empty measured selection is still located unsupported evidence, never staged', function () {
        TempDir::write($this->repo, ['README.md' => "no php here\n"]);
        $results = Providers::runProviderAnalyses($this->repo, ($this->inventory)(), P::providerAuditConfig(['jscpd' => ['mode' => 'near']]));
        expect($results)->toHaveCount(1)
            ->and($results[0]['state'])->toBe('unsupported')
            ->and($results[0]['reason'])->toBe(Capabilities::PHASE1_REASON);
    });

    test('a vanished workspace never aborts the provider fold (nothing is staged in phase 1)', function () {
        P::seedClonePair($this->repo);
        $source = ($this->inventory)();
        TempDir::remove($this->repo);
        $results = Providers::runProviderAnalyses($this->repo, $source, P::providerAuditConfig(['jscpd' => ['mode' => 'exact']]));
        expect($results[0]['state'])->toBe('unsupported');
        mkdir($this->repo);
    });

    test('a default plan returns no results without touching the filesystem', function () {
        $missing = "{$this->repo}/absent";
        $source = ($this->inventory)();
        expect(Providers::runProviderAnalyses($missing, $source, P::providerAuditConfig([])))->toBe([]);
    });
});

describe('undeliveredProviderEvidence', function () {
    test('cites every phase-1 provider with the capability table reason', function () {
        foreach (Capabilities::supportedProviderIds() as $providerId) {
            $evidence = Providers::undeliveredProviderEvidence($providerId);
            $status = Capabilities::providerCapabilityStatus($providerId);
            expect($evidence['state'])->toBe('unsupported')
                ->and($evidence['reason'])->toStartWith($status['reason']);
            AnalysisResult::analysisResult()->parse($evidence);
        }
    });

    test('throws on an id with no capability record (a drifted table)', function () {
        expect(fn() => Providers::undeliveredProviderEvidence('sonarjs'))
            ->toThrow(LogicException::class, 'provider "sonarjs" has no capability record');
    });
});

describe('measuredSelection', function () {
    test('selects the measured production/test files with their boundaries', function () {
        P::seedClonePair($this->repo);
        TempDir::write($this->repo, [
            'tests/CloneTest.php' => "<?php\n\nfinal class CloneTest {}\n",
            'src/Value.stub.php' => "<?php\n\ninterface Value {}\n",
        ]);
        expect(Providers::measuredSelection(($this->inventory)()))->toBe([
            ['path' => 'src/CloneA.php', 'sourceSet' => 'production', 'packagePath' => '.'],
            ['path' => 'src/CloneB.php', 'sourceSet' => 'production', 'packagePath' => '.'],
            ['path' => 'tests/CloneTest.php', 'sourceSet' => 'test', 'packagePath' => '.'],
        ]);
    });
});
