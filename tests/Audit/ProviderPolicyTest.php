<?php

declare(strict_types=1);

/*
 * Port of src/audit/provider-policy.test.ts — declarative requirements over
 * provider evidence through the audit service (SPEC §16.3, §6.5
 * `policy.requireEvidence`): an unmet requirement trips policy (the CLI's
 * exit 2) while the full native report is still produced, and a gated
 * capability cites its recorded decision.
 *
 * Phase 1 (conventions §6.7): every provider resolves to `unsupported`, so
 * upstream's "required jscpd runs incomplete" case (real pinned binary)
 * becomes "required provider resolves unsupported", and the unrequested
 * requirement fails with `requirement-evidence-unsupported` (the capability
 * cannot be requested at all) instead of `requirement-analysis-unrequested`.
 */

use Trellis\Audit\Run;
use Trellis\Providers\Capabilities;
use Trellis\Tests\Audit\Fixtures\ProviderFixtures as P;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->repo = TempDir::create('trellis-provider-policy-');
    P::seedClonePair($this->repo);
    $this->requirementConfig = fn(array $providers, array $requireEvidence): array => P::providerAuditConfig(
        $providers,
        ['budgets' => [], 'failOnNew' => [], 'requireEvidence' => $requireEvidence],
    );
    $this->requirement = fn(array $policy, string $subject): ?array => array_values(array_filter(
        $policy['results'],
        static fn(array $result): bool => ($result['subject'] ?? null) === $subject,
    ))[0] ?? null;
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('declarative requirements trip policy over provider evidence (step 7)', function () {
    test('a required provider that resolves unsupported fails the policy closed, report still emitted', function () {
        $result = Run::runWorkspaceAudit($this->repo, [
            'config' => ($this->requirementConfig)(['jscpd' => ['mode' => 'exact']], ['jscpd']),
            'now' => P::pinned(),
        ]);
        expect($result['policy']['failed'])->toBeTrue();
        $requirement = ($this->requirement)($result['policy'], 'jscpd');
        expect($requirement['status'])->toBe('fail')
            ->and($requirement['reasons'][0]['code'])->toBe('requirement-evidence-unsupported')
            ->and($requirement['reasons'][0]['message'])->toContain(Capabilities::PHASE1_REASON)
            // The report is still emitted with the full native result.
            ->and(P::providerEntry($result['report'], 'jscpd')['state'])->toBe('unsupported')
            ->and($result['report']['score']['partial'])->toBeFalse()
            ->and($result['report']['score']['index'])->toBeGreaterThan(0);
    });

    test('a required analysis the run did not request fails closed as unsupported in phase 1', function () {
        $result = Run::runWorkspaceAudit($this->repo, [
            'config' => ($this->requirementConfig)([], ['jscpd']),
            'now' => P::pinned(),
        ]);
        expect($result['policy']['failed'])->toBeTrue();
        $requirement = ($this->requirement)($result['policy'], 'jscpd');
        expect($requirement['reasons'][0]['code'])->toBe('requirement-evidence-unsupported')
            ->and($requirement['reasons'][0]['message'])->toContain('is not carried')
            ->and(P::carriedProviderIds($result['report']))->not->toContain('jscpd');
    });

    test('requiring the deferred sonarphp capability cites the recorded decision', function () {
        $result = Run::runWorkspaceAudit($this->repo, [
            'config' => ($this->requirementConfig)(['sonarphp' => []], ['sonarphp']),
            'now' => P::pinned(),
        ]);
        expect($result['policy']['failed'])->toBeTrue();
        $requirement = ($this->requirement)($result['policy'], 'sonarphp');
        expect($requirement['reasons'][0]['code'])->toBe('requirement-evidence-unsupported')
            ->and($requirement['reasons'][0]['message'])->toMatch('/docs\/parity\/contract\.md/');
        // The located unsupported entry carries the same recorded reason.
        $entry = P::providerEntry($result['report'], 'sonarphp');
        expect($entry['state'])->toBe('unsupported')
            ->and($entry['reason'])->toContain('docs/parity/contract.md')
            ->and($result['report']['score']['partial'])->toBeFalse();
    });

    test('an absent optional provider with no requirement never violates policy', function () {
        $result = Run::runWorkspaceAudit($this->repo, [
            'config' => ($this->requirementConfig)(['deptrac' => []], []),
            'now' => P::pinned(),
        ]);
        expect($result['policy']['failed'])->toBeFalse()
            ->and(P::providerEntry($result['report'], 'deptrac')['state'])->toBe('unsupported');
    });
});
