<?php

declare(strict_types=1);

/*
 * Port of src/client/fleet-provider-parity.test.ts — SDK fleet
 * provider-capable parity (SPEC §16.4, §13.1, §11, trellis-f3e5). The fleet is
 * a thin orchestrator over the same `runWorkspaceAudit` the single-repo
 * surfaces fold, so for the same workspaces and the same per-target provider
 * selections a fleet member's report and policy deep-equal a standalone SDK
 * `audit` of that workspace, and the CLI's `trellis fleet` folds the
 * identical aggregate. Only wall-clock run metadata is excluded.
 *
 * Phase 1 (conventions §6.7): every requested provider is located
 * `unsupported` evidence. Ported: the single-target and mixed fleets (gated
 * sonarphp), the jscpd member (phase-1 unsupported evidence instead of
 * complete) and the required-evidence rollup (unsupported instead of
 * unavailable). Deferred: "an unavailable pinned tool is located evidence per
 * member" — it needs a copied install without the pinned tool (no resolver
 * in phase 1).
 */

use Trellis\Client\Client;
use Trellis\Tests\Audit\Fixtures\ProviderFixtures as P;
use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Client\Support\Parity;
use Trellis\Tests\Support\TempDir;

function parityNow(): DateTimeImmutable
{
    return new DateTimeImmutable('2026-06-06T00:00:00.000Z');
}

beforeEach(function () {
    $this->dir = TempDir::create('trellis-fleet-parity-');
    $this->targetsFile = "{$this->dir}/targets.yaml";
    $this->seed = function (string $id, ?string $yaml = null): string {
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
    $this->member = static function (array $fleet, string $id): array {
        foreach ($fleet['entries'] as $entry) {
            if ($entry['id'] === $id && $entry['ok']) {
                return $entry;
            }
        }

        throw new RuntimeException("expected \"{$id}\" to audit");
    };
});

afterEach(function () {
    TempDir::remove($this->dir);
});

describe('client SDK fleet provider-capable parity (SPEC §16.4, §13.1, §11)', function () {
    test('a single-target fleet equals the standalone SDK and CLI audits for the same selection', function () {
        $repo = ($this->seed)('gated', "providers:\n  sonarphp: {}\n");
        ($this->declareFleet)(['gated' => $repo]);

        $fleet = Client::fleet($this->targetsFile, ['now' => parityNow()]);
        $standalone = Client::audit($repo, ['now' => parityNow()]);
        expect($fleet['summary'])->toBe(['ok' => 1, 'error' => 0, 'policyFailed' => 0]);
        $entry = ($this->member)($fleet, 'gated');
        expect(Parity::withoutRun($entry['report']))->toEqual(Parity::withoutRun($standalone['report']))
            ->and($entry['policy'])->toEqual($standalone['policy']);
        $analysis = P::providerEntry($entry['report'], 'sonarphp');
        expect($analysis['state'])->toBe('unsupported')
            ->and($analysis['reason'])->toMatch('/deferred/');

        // The CLI agrees on both surfaces.
        $cliFleet = Cli::run(['fleet', '--targets', $this->targetsFile, '--json'], ['TRELLIS_DB' => '']);
        expect($cliFleet['code'])->toBe(0)
            ->and(Parity::comparableFleet(Parity::json($cliFleet['stdout'])))->toEqual(Parity::comparableFleet($fleet));
        $cliAudit = Cli::run(['audit', $repo, '--json', '--quiet'], ['TRELLIS_DB' => '']);
        expect($cliAudit['code'])->toBe(0)
            ->and(Parity::withoutRun(Parity::json($cliAudit['stdout'])))->toEqual(Parity::withoutRun($standalone['report']));
    });

    test('a mixed fleet keeps per-target scope: each member equals its standalone audit', function () {
        $gated = ($this->seed)('gated', "providers:\n  sonarphp: {}\n");
        $native = ($this->seed)('native');
        ($this->declareFleet)(['gated' => $gated, 'native' => $native]);

        $fleet = Client::fleet($this->targetsFile, ['now' => parityNow()]);
        expect($fleet['summary'])->toBe(['ok' => 2, 'error' => 0, 'policyFailed' => 0]);
        foreach (['gated' => $gated, 'native' => $native] as $id => $root) {
            $entry = ($this->member)($fleet, $id);
            $standalone = Client::audit($root, ['now' => parityNow()]);
            // Nothing fleet-level was added, dropped or averaged, and the
            // neighbor's provider scope never leaked.
            expect(Parity::withoutRun($entry['report']))->toEqual(Parity::withoutRun($standalone['report']))
                ->and($entry['policy'])->toEqual($standalone['policy']);
        }
        expect(Parity::externalProviderIds(($this->member)($fleet, 'native')['report']))->toBe([]);
        $cliFleet = Cli::run(['fleet', '--targets', $this->targetsFile, '--json'], ['TRELLIS_DB' => '']);
        expect($cliFleet['code'])->toBe(0)
            ->and(Parity::comparableFleet(Parity::json($cliFleet['stdout'])))->toEqual(Parity::comparableFleet($fleet));
    });

    test('a jscpd member equals the standalone SDK and CLI audits (phase-1 unsupported evidence)', function () {
        $cloned = ($this->seed)('cloned', "providers:\n  jscpd:\n    mode: exact\n");
        $native = ($this->seed)('native');
        ($this->declareFleet)(['cloned' => $cloned, 'native' => $native]);

        $fleet = Client::fleet($this->targetsFile, ['now' => parityNow()]);
        $entry = ($this->member)($fleet, 'cloned');
        $analysis = P::providerEntry($entry['report'], 'jscpd');
        expect($analysis['state'])->toBe('unsupported')
            ->and($analysis['scoring'])->toBe('advisory');
        $standalone = Client::audit($cloned, ['now' => parityNow()]);
        expect(Parity::withoutRun($entry['report']))->toEqual(Parity::withoutRun($standalone['report']))
            ->and($entry['policy'])->toEqual($standalone['policy']);
        $cliFleet = Cli::run(['fleet', '--targets', $this->targetsFile, '--json'], ['TRELLIS_DB' => '']);
        expect($cliFleet['code'])->toBe(0)
            ->and(Parity::comparableFleet(Parity::json($cliFleet['stdout'])))->toEqual(Parity::comparableFleet($fleet))
            ->and(Parity::externalProviderIds(($this->member)($fleet, 'native')['report']))->toBe([]);
    });

    test('required-evidence failure trips the fleet exit contract identically', function () {
        $required = ($this->seed)('required', "policy:\n  requireEvidence: [jscpd]\nproviders:\n  jscpd:\n    mode: exact\n");
        $native = ($this->seed)('native');
        ($this->declareFleet)(['required' => $required, 'native' => $native]);

        $fleet = Client::fleet($this->targetsFile, ['now' => parityNow()]);
        $assessment = Client::assessFleet($fleet);
        expect($fleet['summary'])->toBe(['ok' => 2, 'error' => 0, 'policyFailed' => 1])
            ->and($assessment['failed'])->toBeTrue()
            ->and(implode(' ', $assessment['reasons']))->toContain('required analysis "jscpd" is unsupported');
        // The CLI maps the identical assessment onto exit 2 with the report still
        // emitted and the reason on stderr.
        $cliFleet = Cli::run(['fleet', '--targets', $this->targetsFile, '--json'], ['TRELLIS_DB' => '']);
        expect($cliFleet['code'])->toBe(2)
            ->and(Parity::comparableFleet(Parity::json($cliFleet['stdout'])))->toEqual(Parity::comparableFleet($fleet))
            ->and($cliFleet['stderr'])->toContain('required analysis "jscpd" is unsupported');
    });
});
