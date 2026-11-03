<?php

declare(strict_types=1);

/*
 * Port of src/fleet/providers.test.ts — fleet provider scope (SPEC §11 +
 * §16, trellis-f3e5). The fleet is a thin orchestrator: every target folds
 * its own `runWorkspaceAudit` call with its own configuration, so per-target
 * provider selection and evidence are isolated by construction. Proven
 * against the real core on real temp workspaces, with trellis-php's phase-1
 * provider behaviour (every requested provider is located `unsupported`
 * evidence, conventions §6.7):
 *
 * - a provider target carries its own evidence and still deep-equals an
 *   independent audit; a native-only neighbor stays native;
 * - required-evidence failures and provider configuration errors roll up
 *   through the fleet 0/1/2 contract (`assessFleet`);
 * - no target stages scratch (phase 1 stages nothing, so the count stays put
 *   even beside a failing neighbor);
 * - opt-in history keeps provider evidence advisory.
 *
 * Deferred: "a jscpd target keeps complete evidence and provenance" (no
 * delivered adapter). "scratch is cleaned for the provider target even when
 * another target fails" is ported with phase-1 (unsupported) jscpd evidence.
 */

use Trellis\Audit\Run as AuditRun;
use Trellis\Config\Load as ConfigLoad;
use Trellis\Contract\Report;
use Trellis\Fleet\Assess;
use Trellis\Fleet\Run;
use Trellis\Tests\Audit\Fixtures\ProviderFixtures as P;
use Trellis\Tests\Support\TempDir;

function providerFleetNow(): DateTimeImmutable
{
    return new DateTimeImmutable('2026-06-06T00:00:00.000Z');
}

beforeEach(function () {
    $this->dir = TempDir::create('trellis-fleet-providers-');
    $this->targetsFile = "{$this->dir}/targets.yaml";
    $this->dbPath = "{$this->dir}/trellis.db";
    $this->seedTarget = function (string $id, ?string $yaml = null): string {
        $root = "{$this->dir}/{$id}";
        P::seedClonePair($root);
        if ($yaml !== null) {
            file_put_contents("{$root}/trellis.yaml", $yaml);
        }

        return $root;
    };
    $this->declareFleet = function (array $targets): void {
        $lines = array_map(static fn(string $id, string $root): string => "  - id: {$id}\n    path: {$root}\n", array_keys($targets), $targets);
        file_put_contents($this->targetsFile, "targets:\n" . implode('', $lines));
    };
    $this->okEntry = static function (array $report, string $id): array {
        foreach ($report['entries'] as $entry) {
            if ($entry['id'] === $id && $entry['ok']) {
                return $entry;
            }
        }

        throw new RuntimeException("expected target \"{$id}\" to audit");
    };
});

afterEach(function () {
    TempDir::remove($this->dir);
});

describe('runFleetTargets (per-target provider scope, real core)', function () {
    test('a provider target keeps its own evidence; a native-only neighbor stays native', function () {
        $gated = ($this->seedTarget)('gated', "providers:\n  sonarphp: {}\n");
        $native = ($this->seedTarget)('native');
        ($this->declareFleet)(['gated' => $gated, 'native' => $native]);

        $before = P::stagedScratchCount();
        $report = Run::runFleetTargets($this->targetsFile, ['now' => providerFleetNow()]);
        expect($report['summary'])->toBe(['ok' => 2, 'error' => 0, 'policyFailed' => 0])
            // Optional absence is never a policy failure and never a fleet abort.
            ->and(Assess::assessFleet($report)['failed'])->toBeFalse();

        // The requesting target carries its own located unsupported evidence…
        $gatedEntry = ($this->okEntry)($report, 'gated');
        $analysis = P::providerEntry($gatedEntry['report'], 'sonarphp');
        expect($analysis['state'])->toBe('unsupported')
            ->and($analysis['reason'])->toMatch('/deferred/');
        // …and still deep-equals an independent audit of the same workspace.
        $standalone = AuditRun::runWorkspaceAudit($gated, ['now' => providerFleetNow()]);
        expect(Report::measurementPayload($gatedEntry['report']))->toEqual(Report::measurementPayload($standalone['report']))
            ->and($gatedEntry['policy'])->toEqual($standalone['policy']);
        // Provider evidence is unscored: the index is exactly a native-only audit.
        $base = ConfigLoad::loadAuditConfig($gated);
        $gatedNative = AuditRun::runWorkspaceAudit($gated, ['config' => [...$base, 'providers' => []], 'now' => providerFleetNow()]);
        expect($gatedEntry['report']['score']['index'])->toBe($gatedNative['report']['score']['index']);

        // The native-only neighbor carries no external analysis and equals a native-only audit.
        $nativeEntry = ($this->okEntry)($report, 'native');
        $nativeStandalone = AuditRun::runWorkspaceAudit($native, ['now' => providerFleetNow()]);
        expect(Report::measurementPayload($nativeEntry['report']))->toEqual(Report::measurementPayload($nativeStandalone['report']))
            ->and(array_filter(Report::carriedAnalyses($nativeEntry['report']), static fn(array $a): bool => $a['provider']['kind'] === 'external'))->toBe([])
            // No target staged anything.
            ->and(P::stagedScratchCount())->toBe($before);
    });

    test("required provider evidence fails the target's policy, not the fleet's scores", function () {
        $required = ($this->seedTarget)('required', "policy:\n  requireEvidence: [sonarphp]\nproviders:\n  sonarphp: {}\n");
        $native = ($this->seedTarget)('native');
        ($this->declareFleet)(['required' => $required, 'native' => $native]);

        $report = Run::runFleetTargets($this->targetsFile, ['now' => providerFleetNow()]);
        // The required target audited fine; its declarative policy tripped closed.
        expect($report['summary'])->toBe(['ok' => 2, 'error' => 0, 'policyFailed' => 1]);
        $requiredEntry = ($this->okEntry)($report, 'required');
        expect($requiredEntry['policy']['failed'])->toBeTrue();
        $failed = array_values(array_filter($requiredEntry['policy']['results'], static fn(array $r): bool => $r['status'] === 'fail'));
        expect($failed[0]['reasons'][0]['code'])->toBe('requirement-evidence-unsupported');
        // The rollup names the target and the tripped code (exit 2, SPEC §9).
        $assessment = Assess::assessFleet($report);
        expect($assessment['failed'])->toBeTrue()
            ->and(implode(' ', $assessment['reasons']))->toContain('required: policy failed')
            ->and(implode(' ', $assessment['reasons']))->toContain('required analysis "sonarphp" is unsupported');
        // The native neighbor is untouched.
        $nativeEntry = ($this->okEntry)($report, 'native');
        $nativeStandalone = AuditRun::runWorkspaceAudit($native, ['now' => providerFleetNow()]);
        expect($nativeEntry['policy']['failed'])->toBeFalse()
            ->and(Report::measurementPayload($nativeEntry['report']))->toEqual(Report::measurementPayload($nativeStandalone['report']));
    });

    test('a required analysis the run never requested fails closed per target', function () {
        $required = ($this->seedTarget)('required', "policy:\n  requireEvidence: [jscpd]\n");
        ($this->declareFleet)(['required' => $required]);
        $report = Run::runFleetTargets($this->targetsFile, ['now' => providerFleetNow()]);
        expect($report['summary'])->toBe(['ok' => 1, 'error' => 0, 'policyFailed' => 1]);
        $entry = ($this->okEntry)($report, 'required');
        $failed = array_values(array_filter($entry['policy']['results'], static fn(array $r): bool => $r['status'] === 'fail'));
        // Phase 1: jscpd's capability cannot be requested, so the requirement
        // fails as unsupported (upstream: requirement-analysis-unrequested).
        expect($failed[0]['reasons'][0]['code'])->toBe('requirement-evidence-unsupported')
            ->and($failed[0]['reasons'][0]['message'])->toContain('adapter not delivered in trellis-php phase 1');
    });

    test("one target's invalid provider configuration is an isolated operational error", function () {
        $broken = ($this->seedTarget)('broken', "providers:\n  frobnicator: {}\n");
        $native = ($this->seedTarget)('native');
        $gated = ($this->seedTarget)('gated', "providers:\n  sonarphp: {}\n");
        ($this->declareFleet)(['broken' => $broken, 'native' => $native, 'gated' => $gated]);

        $before = P::stagedScratchCount();
        $report = Run::runFleetTargets($this->targetsFile, ['now' => providerFleetNow()]);
        // The invalid config is a per-target error entry — never a fleet abort.
        expect($report['summary'])->toBe(['ok' => 2, 'error' => 1, 'policyFailed' => 0])
            ->and($report['entries'][0]['ok'])->toBeFalse()
            ->and($report['entries'][0]['error'])->toMatch('/frobnicator/');
        // The survivors still score and keep their own evidence scope.
        expect(P::providerEntry(($this->okEntry)($report, 'gated')['report'], 'sonarphp')['state'])->toBe('unsupported');
        $nativeStandalone = AuditRun::runWorkspaceAudit($native, ['now' => providerFleetNow()]);
        expect(Report::measurementPayload(($this->okEntry)($report, 'native')['report']))->toEqual(Report::measurementPayload($nativeStandalone['report']))
            ->and(P::stagedScratchCount())->toBe($before);
    });

    test('a provider target beside a failing neighbor stages no scratch (phase-1 jscpd)', function () {
        $broken = ($this->seedTarget)('broken', "providers:\n  frobnicator: {}\n");
        $cloned = ($this->seedTarget)('cloned', "providers:\n  jscpd:\n    mode: normalized\n");
        ($this->declareFleet)(['broken' => $broken, 'cloned' => $cloned]);
        $before = P::stagedScratchCount();
        $report = Run::runFleetTargets($this->targetsFile, ['now' => providerFleetNow()]);
        expect($report['summary'])->toBe(['ok' => 1, 'error' => 1, 'policyFailed' => 0])
            ->and(P::providerEntry(($this->okEntry)($report, 'cloned')['report'], 'jscpd')['state'])->toBe('unsupported')
            ->and(P::stagedScratchCount())->toBe($before);
    });

    test('history keeps provider evidence advisory: adding a provider never fragments the baseline', function () {
        $repo = ($this->seedTarget)('repo');
        ($this->declareFleet)(['repo' => $repo]);
        // First recorded run: native-only.
        $first = Run::runFleetTargets($this->targetsFile, ['now' => providerFleetNow(), 'history' => true, 'db' => $this->dbPath]);
        expect(($this->okEntry)($first, 'repo')['previousIndex'])->toBeNull();
        // Second recorded run: the same workspace now requests the deferred
        // capability — an advisory evidence change, never a scored-basis change.
        file_put_contents("{$repo}/trellis.yaml", "providers:\n  sonarphp: {}\n");
        $second = Run::runFleetTargets($this->targetsFile, ['now' => providerFleetNow(), 'history' => true, 'db' => $this->dbPath]);
        $entry = ($this->okEntry)($second, 'repo');
        expect(P::providerEntry($entry['report'], 'sonarphp')['state'])->toBe('unsupported')
            ->and($entry['previousIndex'])->toBe(($this->okEntry)($first, 'repo')['report']['score']['index'])
            ->and($entry['indexDelta'])->toBe(0);
    });
});
