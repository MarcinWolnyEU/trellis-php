<?php

declare(strict_types=1);

/*
 * Port of src/compare/policy-evidence.test.ts — the provider-evidence policy
 * family (SPEC §16.3, §16.5 — plan `pl-43c5` step 7, trellis-68b9):
 * requirements demand provider evidence without ever changing scoring,
 * budgets and new-finding checks route over a provider's namespaced
 * evidence, an unmet requirement fails closed even beside a clean native
 * score, and an absent optional provider with no requirement never violates
 * policy. Reports come from the shared builders (schema-validated).
 *
 * trellis-php phase 1 (conventions §6.7) delivers no provider adapter: every
 * supported provider (`jscpd`, `deptrac`, `dead-code-detector`, `sonarphp`)
 * resolves to `unsupported`, so a required provider that a report does not
 * carry fails with `requirement-evidence-unsupported` citing the phase-1
 * reason, where upstream's delivered providers read
 * `requirement-analysis-unrequested`. The upstream exit-contract cases run
 * through the real audit service (`Audit\Run::runWorkspaceAudit` over the
 * clean render fixture, beside the exit status of the same `trellis audit
 * --config` process), and again through the comparison service.
 */

use Trellis\Audit\Run as AuditRun;
use Trellis\Cli\ExitCodes;
use Trellis\Compare\Policy;
use Trellis\Compare\Run;
use Trellis\Config\ConfigError;
use Trellis\Providers\Capabilities;
use Trellis\Report\AuditJson;
use Trellis\Tests\Audit\Fixtures\AuditFixtures;
use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Compare\Fixtures\CompareFixtures as F;
use Trellis\Tests\Compare\Fixtures\LegacyReports as L;
use Trellis\Tests\Support\TempDir;

/** A namespaced jscpd clone-pair finding at an arbitrary line. */
function policyEvidenceClonePair(int $line, string $summary = 'normalized clone pair with src/B.php:5'): array
{
    return [
        'kind' => 'provider.jscpd.clone-pair',
        'path' => 'src/A.php',
        'range' => ['start' => ['line' => $line], 'end' => ['line' => $line + 14]],
        'summary' => $summary,
    ];
}

/** A clean native report carrying the optional analyses passed in. */
function policyEvidenceReport(array ...$analyses): array
{
    return F::evidenceReport([F::nativeComplexityAnalysis(), ...$analyses]);
}

describe('assessPolicy evidence requirements', function () {
    test('passes when the required analysis is carried complete', function () {
        $assessment = Policy::assessPolicy(policyEvidenceReport(F::jscpdAnalysis()), L::policy(['requireEvidence' => ['jscpd']]));
        expect($assessment['failed'])->toBeFalse();
        expect($assessment['results'])->toHaveCount(1);
        expect($assessment['results'][0])->toMatchArray([
            'policy' => 'evidence-requirement',
            'subject' => 'jscpd',
            'status' => 'pass',
        ]);
    });

    test('fails closed on every gap state with the entry\'s located reason', function () {
        foreach ([
            ['incomplete', 'requirement-evidence-incomplete', 'one file'],
            ['unavailable', 'requirement-evidence-unavailable', 'not installed'],
            ['unsupported', 'requirement-evidence-unsupported', 'not installed'],
        ] as [$state, $code, $reason]) {
            $assessment = Policy::assessPolicy(
                policyEvidenceReport(F::jscpdAnalysis(['state' => $state])),
                L::policy(['requireEvidence' => ['jscpd']]),
            );
            expect($assessment['failed'])->toBeTrue();
            expect($assessment['results'][0]['status'])->toBe('fail');
            expect($assessment['results'][0]['reasons'][0]['code'])->toBe($code);
            expect($assessment['results'][0]['reasons'][0]['message'])->toContain($reason);
        }
    });

    test('fails closed when a required analysis is carried unrequested', function () {
        // Upstream exercises this code through a delivered-but-unselected
        // provider (knip); phase 1 has none, so the carried-unrequested entry
        // is the route that reads as unrequested.
        $assessment = Policy::assessPolicy(
            policyEvidenceReport(F::jscpdAnalysis(['state' => 'unrequested'])),
            L::policy(['requireEvidence' => ['jscpd']]),
        );
        expect($assessment['failed'])->toBeTrue();
        expect($assessment['results'][0]['reasons'][0])->toBe([
            'code' => 'requirement-analysis-unrequested',
            'message' => 'required analysis "jscpd" is carried unrequested: the run did not enable it',
        ]);
    });

    test('a required phase-1 provider the report does not carry is a located unsupported violation', function () {
        $assessment = Policy::assessPolicy(policyEvidenceReport(), L::policy(['requireEvidence' => ['dead-code-detector']]));
        expect($assessment['failed'])->toBeTrue();
        expect($assessment['results'][0]['reasons'][0])->toBe([
            'code' => 'requirement-evidence-unsupported',
            'message' => 'required analysis "dead-code-detector" is not carried and its capability resolves to unsupported: '
                . Capabilities::PHASE1_REASON,
        ]);
    });

    test('requiring the deferred sonarphp capability is a located unsupported violation', function () {
        // Never a crash, never a silent pass: the recorded deferral decision is
        // the located reason (SPEC §16.7, docs/parity/contract.md §6).
        $assessment = Policy::assessPolicy(policyEvidenceReport(), L::policy(['requireEvidence' => ['sonarphp']]));
        expect($assessment['failed'])->toBeTrue();
        $reason = $assessment['results'][0]['reasons'][0];
        expect($reason['code'])->toBe('requirement-evidence-unsupported');
        expect($reason['message'])->toContain('docs/parity/contract.md')
            ->and($reason['message'])->toContain('trellis-7f5d')
            ->and($reason['message'])->toEndWith(' (deferred by docs/parity/contract.md, issue trellis-db3e; prerequisite trellis-7f5d)');
    });

    test('fails closed on a required id naming no supported provider analysis', function () {
        $assessment = Policy::assessPolicy(policyEvidenceReport(), L::policy(['requireEvidence' => ['not-a-tool']]));
        expect($assessment['failed'])->toBeTrue();
        expect($assessment['results'][0]['reasons'][0])->toBe([
            'code' => 'requirement-analysis-unknown',
            'message' => 'required analysis "not-a-tool" names no supported provider analysis — supported: '
                . 'dead-code-detector, deptrac, jscpd, sonarphp',
        ]);
    });

    test('an unmet requirement fails even beside a complete clean native score', function () {
        // The index is 10 with maxIndex 40 and every metric complete: only the
        // requirement trips, and nothing suppresses it (policies are independent).
        $assessment = Policy::assessPolicy(policyEvidenceReport(), L::policy(['maxIndex' => 40, 'requireEvidence' => ['jscpd']]));
        expect($assessment['failed'])->toBeTrue();
        $byPolicy = array_column($assessment['results'], null, 'policy');
        expect($byPolicy['max-index']['status'])->toBe('pass');
        expect($byPolicy['evidence-requirement']['status'])->toBe('fail');
    });

    test('an absent optional provider with no requirement never violates policy', function () {
        $assessment = Policy::assessPolicy(
            policyEvidenceReport(F::jscpdAnalysis(['state' => 'unavailable'])),
            L::policy(['maxIndex' => 40]),
        );
        expect($assessment['failed'])->toBeFalse();
        expect(array_column($assessment['results'], 'policy'))->toBe(['max-index']);
    });

    test('evaluates requirements in sorted order, collapsing duplicates', function () {
        $assessment = Policy::assessPolicy(
            policyEvidenceReport(),
            L::policy(['requireEvidence' => ['sonarphp', 'jscpd', 'jscpd']]),
        );
        expect(array_column($assessment['results'], 'subject'))->toBe(['jscpd', 'sonarphp']);
    });

    test('fails closed on a pre-provider report that cannot carry the analysis', function () {
        // A schema 1.0.0 report predates the evidence area: the required
        // analysis reads as not carried, never as satisfied (§16.6) — and a
        // capability that cannot be requested stays an unsupported violation.
        $gated = Policy::assessPolicy(F::preProviderReport(), L::policy(['requireEvidence' => ['sonarphp']]));
        expect($gated['failed'])->toBeTrue();
        expect($gated['results'][0]['reasons'][0]['code'])->toBe('requirement-evidence-unsupported');
        // Upstream's delivered `knip` reads as unrequested here; the phase-1
        // `deptrac` capability resolves to unsupported — still fail closed.
        $pending = Policy::assessPolicy(F::preProviderReport(), L::policy(['requireEvidence' => ['deptrac']]));
        expect($pending['failed'])->toBeTrue();
        expect($pending['results'][0]['reasons'][0]['code'])->toBe('requirement-evidence-unsupported');
        expect($pending['results'][0]['reasons'][0]['message'])->toContain(Capabilities::PHASE1_REASON);
    });
});

describe('assessPolicy budgets over provider evidence', function () {
    test('evaluates a budget over a complete analysis\'s emitted evidence metric', function () {
        $within = Policy::assessPolicy(
            policyEvidenceReport(F::jscpdAnalysis()),
            L::policy(['budgets' => ['provider.jscpd.pairs' => ['max' => 5]]]),
        );
        expect($within['failed'])->toBeFalse();
        expect($within['results'][0])->toMatchArray(['policy' => 'metric-budget', 'status' => 'pass']);
        $over = Policy::assessPolicy(
            policyEvidenceReport(F::jscpdAnalysis()),
            L::policy(['budgets' => ['provider.jscpd.pairs' => ['max' => 0]]]),
        );
        expect($over['failed'])->toBeTrue();
        expect($over['results'][0])->toMatchArray([
            'policy' => 'metric-budget',
            'subject' => 'provider.jscpd.pairs',
            'status' => 'fail',
        ]);
        expect($over['results'][0]['reasons'][0])->toBe([
            'code' => 'budget-exceeded',
            'message' => 'metric "provider.jscpd.pairs" is 1 count, over the budgeted max 0',
        ]);
    });

    test('skips a budget whose optional analysis is absent — never a fabricated zero pass', function () {
        $assessment = Policy::assessPolicy(
            policyEvidenceReport(),
            L::policy(['budgets' => ['provider.jscpd.pairs' => ['max' => 0]]]),
        );
        expect($assessment['failed'])->toBeFalse();
        expect($assessment['results'][0])->toMatchArray(['status' => 'skipped']);
        expect($assessment['results'][0]['reasons'][0]['code'])->toBe('budget-evidence-absent');
        expect($assessment['results'][0]['reasons'][0]['message'])->toBe(
            'budgeted metric "provider.jscpd.pairs" was not evaluated: the "jscpd" analysis is not carried by this report — '
                . 'its capability resolves to unsupported (' . Capabilities::PHASE1_REASON
                . ') and no requirement demands it — no zero value was fabricated',
        );
    });

    test('fails closed when the budgeted analysis is required and its value is missing', function () {
        $assessment = Policy::assessPolicy(
            policyEvidenceReport(),
            L::policy(['requireEvidence' => ['jscpd'], 'budgets' => ['provider.jscpd.pairs' => ['max' => 0]]]),
        );
        expect($assessment['failed'])->toBeTrue();
        $codes = array_map(static fn(array $result): string => $result['reasons'][0]['code'], $assessment['results']);
        // Upstream (delivered jscpd): requirement-analysis-unrequested.
        expect($codes)->toContain('requirement-evidence-unsupported')
            ->and($codes)->toContain('budget-evidence-missing');
    });

    test('never budgets an incomplete analysis\'s partial value', function () {
        // The incomplete fixture still carries its pairs metric — partial
        // evidence must not pass as a smaller measured value (§16.2).
        $skipped = Policy::assessPolicy(
            policyEvidenceReport(F::jscpdAnalysis(['state' => 'incomplete'])),
            L::policy(['budgets' => ['provider.jscpd.pairs' => ['max' => 0]]]),
        );
        expect($skipped['failed'])->toBeFalse();
        expect($skipped['results'][0]['status'])->toBe('skipped');
        expect($skipped['results'][0]['reasons'][0]['code'])->toBe('budget-evidence-absent');
        expect($skipped['results'][0]['reasons'][0]['message'])->toContain('the "jscpd" analysis is incomplete — one file could not be parsed');
        $failed = Policy::assessPolicy(
            policyEvidenceReport(F::jscpdAnalysis(['state' => 'incomplete'])),
            L::policy(['requireEvidence' => ['jscpd'], 'budgets' => ['provider.jscpd.pairs' => ['max' => 0]]]),
        );
        expect($failed['failed'])->toBeTrue();
        expect(array_map(static fn(array $result): string => $result['reasons'][0]['code'], $failed['results']))
            ->toContain('budget-evidence-missing');
    });

    test('fails a budget naming a metric the complete analysis does not emit', function () {
        $assessment = Policy::assessPolicy(
            policyEvidenceReport(F::jscpdAnalysis()),
            L::policy(['budgets' => ['provider.jscpd.clone-ratio' => ['max' => 1]]]),
        );
        expect($assessment['failed'])->toBeTrue();
        expect($assessment['results'][0]['reasons'][0]['code'])->toBe('budget-metric-unknown');
    });

    test('fails a budget naming an unknown provider\'s evidence', function () {
        $assessment = Policy::assessPolicy(
            policyEvidenceReport(),
            L::policy(['budgets' => ['provider.not-a-tool.pairs' => ['max' => 1]]]),
        );
        expect($assessment['failed'])->toBeTrue();
        $reason = $assessment['results'][0]['reasons'][0];
        expect($reason['code'])->toBe('budget-metric-unknown');
        expect($reason['message'])->toContain('supported:');
    });

    test('routes a budget to the longest matching provider id', function () {
        // Not in upstream's suite: `provider.dead-code-detector.*` must not be
        // claimed by a shorter id prefix, and resolves to the phase-1 capability.
        $assessment = Policy::assessPolicy(
            policyEvidenceReport(),
            L::policy(['budgets' => ['provider.dead-code-detector.unused-exports' => ['max' => 0]]]),
        );
        expect($assessment['results'][0]['reasons'][0]['message'])->toContain('the "dead-code-detector" analysis');
    });
});

describe('assessPolicy new findings over provider evidence', function () {
    test('fails on a new provider finding of a listed kind', function () {
        $baseline = policyEvidenceReport(F::jscpdAnalysis(['findings' => []]));
        $current = policyEvidenceReport(F::jscpdAnalysis(['findings' => [policyEvidenceClonePair(3)]]));
        $assessment = Policy::assessPolicy($current, L::policy(['failOnNew' => ['provider.jscpd.clone-pair']]), [
            'baseline' => $baseline,
        ]);
        expect($assessment['failed'])->toBeTrue();
        expect($assessment['results'][0])->toMatchArray([
            'policy' => 'new-findings',
            'subject' => 'provider.jscpd.clone-pair',
            'status' => 'fail',
        ]);
        expect($assessment['results'][0]['reasons'][0]['code'])->toBe('new-finding');
        expect($assessment['results'][0]['reasons'][0]['message'])->toContain('src/A.php:3');
    });

    test('passes on persistent provider findings (line shifts tolerated)', function () {
        $baseline = policyEvidenceReport(F::jscpdAnalysis(['findings' => [policyEvidenceClonePair(3)]]));
        $current = policyEvidenceReport(F::jscpdAnalysis(['findings' => [policyEvidenceClonePair(12)]]));
        $assessment = Policy::assessPolicy($current, L::policy(['failOnNew' => ['provider.jscpd.clone-pair']]), [
            'baseline' => $baseline,
        ]);
        expect($assessment['failed'])->toBeFalse();
        expect($assessment['results'][0]['status'])->toBe('pass');
    });

    test('skips the check when the evidence basis is not comparable (step 6)', function () {
        $baseline = policyEvidenceReport(F::jscpdAnalysis(['toolVersion' => '5.2.1', 'findings' => []]));
        $current = policyEvidenceReport(F::jscpdAnalysis(['toolVersion' => '5.2.2', 'findings' => [policyEvidenceClonePair(3)]]));
        $assessment = Policy::assessPolicy($current, L::policy(['failOnNew' => ['provider.jscpd.clone-pair']]), [
            'baseline' => $baseline,
        ]);
        expect($assessment['failed'])->toBeFalse();
        expect($assessment['results'][0]['status'])->toBe('skipped');
        expect($assessment['results'][0]['reasons'][0]['code'])->toBe('evidence-noncomparable');
    });

    test('never treats a provider absent on the baseline as new-finding churn (§16.6)', function () {
        $baseline = policyEvidenceReport(); // no jscpd carried: unrequested there
        $current = policyEvidenceReport(F::jscpdAnalysis(['findings' => [policyEvidenceClonePair(3)]]));
        $assessment = Policy::assessPolicy($current, L::policy(['failOnNew' => ['provider.jscpd.clone-pair']]), [
            'baseline' => $baseline,
        ]);
        expect($assessment['failed'])->toBeFalse();
        expect($assessment['results'][0]['status'])->toBe('pass');
    });
});

describe('evidence-requirement exit contract through the audit service', function () {
    beforeEach(function () {
        $this->root = TempDir::create('trellis-policy-ev-');
        $this->configDir = TempDir::create('trellis-policy-cfg-');
        // A clean non-Git workspace: index 0, complete — the native side of the
        // run cannot mask the provider-evidence requirement.
        AuditFixtures::seedFixtureRepo($this->root, 'clean');
        $this->config = function (string $yaml): string {
            TempDir::write($this->configDir, ['trellis.yaml' => $yaml]);

            return "{$this->configDir}/trellis.yaml";
        };
        // The exit status of the CLI run over the same workspace and configuration.
        $this->exitCode = fn(string $configPath): int => Cli::spawn(
            ['audit', $this->root, '--config', $configPath, '--json', '--quiet'],
            ['TRELLIS_DB' => "{$this->configDir}/unexpected.db"],
        )['code'];
    });

    afterEach(function () {
        TempDir::remove($this->root);
        TempDir::remove($this->configDir);
    });

    test('an unmet requirement trips policy (exit 2) while the report is still produced', function () {
        $configPath = ($this->config)("policy:\n  requireEvidence:\n    - jscpd\n");
        $result = AuditRun::runWorkspaceAudit($this->root, ['configPath' => $configPath]);
        expect($result['report']['score']['index'])->toBe(0); // a complete clean native score…
        expect($result['policy']['failed'])->toBeTrue(); // …that the requirement fails anyway
        expect(($this->exitCode)($configPath))->toBe(ExitCodes::FAIL);
        $failed = array_values(array_filter($result['policy']['results'], static fn(array $r): bool => $r['status'] === 'fail'));
        expect($failed[0]['policy'])->toBe('evidence-requirement');
        // Phase 1: jscpd resolves to unsupported (upstream: unrequested) — still exit 2.
        expect($failed[0]['reasons'][0]['code'])->toBe('requirement-evidence-unsupported');
    });

    test('an invalid requirement configuration is an operational error (exit 1)', function () {
        $configPath = ($this->config)("policy:\n  requireEvidence:\n    - trellis.duplication\n");
        try {
            AuditRun::runWorkspaceAudit($this->root, ['configPath' => $configPath]);
            $this->fail('expected a ConfigError');
        } catch (ConfigError $error) {
            expect($error->getMessage())->toContain('policy.requireEvidence')
                ->and(ExitCodes::isOperational($error))->toBeTrue();
        }
        expect(($this->exitCode)($configPath))->toBe(ExitCodes::ERROR);
    });

    test('a default audit without requirements stays clean (exit 0)', function () {
        $configPath = ($this->config)("policy:\n  maxIndex: 40\n");
        $result = AuditRun::runWorkspaceAudit($this->root, ['configPath' => $configPath]);
        expect($result['policy']['failed'])->toBeFalse();
        expect(($this->exitCode)($configPath))->toBe(ExitCodes::OK);
        expect(array_column($result['policy']['results'], 'policy'))->toBe(['max-index']);
    });
});

describe('evidence-requirement exit contract through the comparison service', function () {
    beforeEach(function () {
        $this->dir = TempDir::create('trellis-policy-ev-');
        // A clean native artifact pair: the native side cannot mask the
        // provider-evidence requirement.
        $report = AuditJson::renderAuditJson(policyEvidenceReport());
        TempDir::write($this->dir, ['a.json' => $report, 'b.json' => $report]);
    });

    afterEach(function () {
        TempDir::remove($this->dir);
    });

    test('an unmet requirement trips policy (exit 2) while the comparison is still produced', function () {
        TempDir::write($this->dir, ['trellis.yaml' => "policy:\n  requireEvidence:\n    - jscpd\n"]);
        $result = Run::runComparison("{$this->dir}/a.json", "{$this->dir}/b.json", ['configPath' => "{$this->dir}/trellis.yaml"]);
        expect($result['comparison']['compatibility']['comparable'])->toBeTrue(); // the comparison is produced…
        expect($result['policy']['failed'])->toBeTrue(); // …and the requirement fails anyway
        $failed = array_values(array_filter($result['policy']['results'], static fn(array $r): bool => $r['status'] === 'fail'));
        expect($failed[0]['policy'])->toBe('evidence-requirement');
        // Phase 1: jscpd resolves to unsupported (upstream: unrequested) — still exit 2.
        expect($failed[0]['reasons'][0]['code'])->toBe('requirement-evidence-unsupported');
    });

    test('an invalid requirement configuration is an operational error (exit 1)', function () {
        TempDir::write($this->dir, ['trellis.yaml' => "policy:\n  requireEvidence:\n    - trellis.duplication\n"]);
        expect(fn() => Run::runComparison("{$this->dir}/a.json", "{$this->dir}/b.json", ['configPath' => "{$this->dir}/trellis.yaml"]))
            ->toThrow(ConfigError::class, 'policy.requireEvidence');
    });

    test('a default configuration without requirements stays clean (exit 0)', function () {
        TempDir::write($this->dir, ['trellis.yaml' => "policy:\n  maxIndex: 40\n"]);
        $result = Run::runComparison("{$this->dir}/a.json", "{$this->dir}/b.json", ['configPath' => "{$this->dir}/trellis.yaml"]);
        expect($result['policy']['failed'])->toBeFalse();
        expect(array_column($result['policy']['results'], 'policy'))->toBe(['max-index']);
    });
});
