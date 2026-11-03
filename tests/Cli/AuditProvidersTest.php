<?php

declare(strict_types=1);

/*
 * Port of src/cli/audit-providers.test.ts — `trellis audit --provider`
 * (SPEC §16.4, trellis-5ee9): the CLI's minimal provider-selection surface
 * over the same core service, phase 1 (conventions §6.7).
 *
 * Ported: fail-fast rejection of unknown, duplicate/conflicting and
 * malformed selections (exit 1, no report); per-provider precedence of flags
 * over the trellis.yaml providers block; located `unsupported` evidence for
 * every requested provider (exit 0, score untouched, stderr clean); the
 * exit-code contract for required evidence (exit 2, report still on stdout);
 * `--out` with the provider-aware report; the help text.
 *
 * Deferred (no adapter delivered in trellis-php phase 1 — docs/parity/
 * cli-client-fleet.md): "adds complete advisory evidence", "the trellis.yaml
 * providers block configures the same core path" (complete jscpd), the
 * delivered knip adapter, "a missing pinned tool is located unavailable
 * evidence" and "a required unavailable provider trips policy" (both need a
 * pinned-tool resolver), "writes the provider-aware report to --out" with
 * complete evidence (ported here with unsupported evidence).
 */

use Trellis\Tests\Audit\Fixtures\ProviderFixtures as P;
use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->dir = TempDir::create('trellis-cli-providers-');
    P::seedClonePair($this->dir);
    $this->dbDir = TempDir::create('trellis-cli-db-');
    $this->env = ['TRELLIS_DB' => "{$this->dbDir}/trellis.db"];
});

afterEach(function () {
    TempDir::remove($this->dir);
    TempDir::remove($this->dbDir);
});

/** @return list<array<string, mixed>> */
function externalEntries(array $report): array
{
    return array_values(array_filter(
        $report['evidence']['analyses'],
        static fn(array $entry): bool => $entry['provider']['kind'] === 'external',
    ));
}

describe('trellis audit --provider (provider selection, SPEC §16.4)', function () {
    test('rejects unknown, conflicting and malformed selections fast (exit 1)', function () {
        $cases = [
            [['--provider', 'foo'], 'unknown provider "foo" in --provider foo'],
            [['--provider', 'jscpd'], 'provider "jscpd" needs a match mode'],
            [['--provider', 'jscpd:fuzzy'], 'unknown jscpd match mode "fuzzy"'],
            [['--provider', 'dead-code-detector', '--provider', 'dead-code-detector'], 'provider "dead-code-detector" is selected more than once'],
            [['--provider', 'jscpd:exact', '--provider', 'jscpd:near'], 'conflicting --provider selections for "jscpd"'],
            [['--provider', 'sonarphp:rules'], 'provider "sonarphp" takes no flag options'],
        ];
        foreach ($cases as [$args, $fragment]) {
            $run = Cli::run(['audit', $this->dir, '--quiet', ...$args], $this->env);
            expect($run['code'])->toBe(1)
                ->and($run['stdout'])->toBe('')
                ->and($run['stderr'])->toContain($fragment);
        }
    });

    test('requests the gated provider as located unsupported evidence (exit 0)', function () {
        $sonar = Cli::run(['audit', $this->dir, '--json', '--quiet', '--provider', 'sonarphp'], $this->env);
        expect($sonar['code'])->toBe(0);
        $entry = P::providerEntry(json_decode($sonar['stdout'], true), 'sonarphp');
        expect($entry['state'])->toBe('unsupported')
            ->and($entry['reason'])->toContain('deferred')
            // Provider diagnostics ride inside the report's evidence area (stdout
            // stays machine-clean JSON) and never on stderr.
            ->and($sonar['stderr'])->toBe('')
            // The contract encoding keeps the empty options map an object.
            ->and($sonar['stdout'])->toContain('"options": {}');
    });

    test('every phase-1 provider is located unsupported evidence that never touches the score', function () {
        $native = json_decode(Cli::run(['audit', $this->dir, '--json', '--quiet'], $this->env)['stdout'], true);
        expect(externalEntries($native))->toBe([]);
        $run = Cli::run([
            'audit', $this->dir, '--json', '--quiet',
            '--provider', 'jscpd:exact', '--provider', 'deptrac', '--provider', 'dead-code-detector',
        ], $this->env);
        expect($run['code'])->toBe(0)
            ->and($run['stderr'])->toBe('');
        $report = json_decode($run['stdout'], true);
        expect(array_map(static fn(array $e): string => $e['provider']['id'], externalEntries($report)))
            ->toBe(['dead-code-detector', 'deptrac', 'jscpd']);
        foreach (externalEntries($report) as $entry) {
            expect($entry['state'])->toBe('unsupported')
                ->and($entry['reason'])->toContain('adapter not delivered in trellis-php phase 1');
        }
        expect($report['score']['index'])->toBe($native['score']['index'])
            ->and($report['score']['partial'])->toBeFalse()
            ->and(array_filter(array_keys($report['metrics']), static fn(string $id): bool => str_starts_with($id, 'provider.')))->toBe([]);
    });

    test('flag selections apply per provider over the trellis.yaml providers block', function () {
        file_put_contents("{$this->dir}/trellis.yaml", "providers:\n  jscpd:\n    mode: exact\n  dead-code-detector: {}\n");
        $run = Cli::run(['audit', $this->dir, '--json', '--quiet', '--provider', 'jscpd:near'], $this->env);
        expect($run['code'])->toBe(0);
        // The flag's jscpd request replaces the file's; the file's
        // dead-code-detector entry is kept. (Phase-1 evidence does not carry the
        // request mode, so the precedence shows as the merged provider set.)
        expect(array_map(static fn(array $e): string => $e['provider']['id'], externalEntries(json_decode($run['stdout'], true))))
            ->toBe(['dead-code-detector', 'jscpd']);
    });

    test('an invalid trellis.yaml under --provider stays the same operational error (exit 1)', function () {
        file_put_contents("{$this->dir}/trellis.yaml", "providers:\n  frobnicator: {}\n");
        $run = Cli::run(['audit', $this->dir, '--quiet', '--provider', 'sonarphp'], $this->env);
        expect($run['code'])->toBe(1)
            ->and($run['stdout'])->toBe('')
            ->and($run['stderr'])->toContain('frobnicator');
    });

    test('an unrequested required provider fails closed (exit 2)', function () {
        file_put_contents("{$this->dir}/trellis.yaml", "policy:\n  requireEvidence: [jscpd]\n");
        $run = Cli::run(['audit', $this->dir, '--json', '--quiet'], $this->env);
        expect($run['code'])->toBe(2)
            ->and($run['stderr'])->toContain('policy evidence-requirement failed')
            // Phase 1: the capability cannot be requested, so the reason is the
            // unsupported capability (upstream: "the run did not request it").
            ->and($run['stderr'])->toContain('required analysis "jscpd" is not carried')
            ->and(externalEntries(json_decode($run['stdout'], true)))->toBe([]);
    });

    test('a required deferred capability fails closed (exit 2)', function () {
        file_put_contents("{$this->dir}/trellis.yaml", "policy:\n  requireEvidence: [sonarphp]\n");
        $run = Cli::run(['audit', $this->dir, '--json', '--quiet', '--provider', 'sonarphp'], $this->env);
        expect($run['code'])->toBe(2)
            ->and(P::providerEntry(json_decode($run['stdout'], true), 'sonarphp')['state'])->toBe('unsupported')
            ->and($run['stderr'])->toContain('policy evidence-requirement failed')
            ->and($run['stderr'])->toContain('required analysis "sonarphp" is unsupported')
            ->and($run['stderr'])->toContain('deferred');
    });

    test('writes the provider-aware report to --out without stdout', function () {
        $out = "{$this->dbDir}/report.json";
        $run = Cli::run(['audit', $this->dir, '--provider', 'jscpd:exact', '--out', $out], $this->env);
        expect($run['code'])->toBe(0)
            ->and(P::providerEntry(json_decode((string) file_get_contents($out), true), 'jscpd')['state'])->toBe('unsupported')
            ->and($run['stdout'])->toBe('')
            ->and($run['stderr'])->toContain('report written to');
    });

    test('help documents selection, local install prerequisites and scratch behavior', function () {
        $run = Cli::run(['audit', '--help']);
        expect($run['code'])->toBe(0)
            ->and($run['stdout'])->toContain('--provider <id[:mode]>')
            ->and($run['stdout'])->toContain('must already be installed')
            ->and($run['stdout'])->toContain('never installs or fetches tools')
            ->and($run['stdout'])->toContain('scratch')
            // No audit-time installation or target-command surface exists.
            ->and($run['stdout'])->not->toContain('--install');
    });
});
