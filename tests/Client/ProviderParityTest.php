<?php

declare(strict_types=1);

/*
 * Port of src/client/provider-parity.test.ts — SDK provider-capable parity
 * (SPEC §16.4, §13.1, trellis-ad4b). The SDK's `audit` folds the same core
 * service the CLI's `--provider` surface folds, so for the same workspace and
 * the same provider selection the three paths — direct core
 * (`Run::runWorkspaceAudit`), SDK (`Client::audit`) and CLI (`trellis audit
 * --provider`) — produce deep-equal reports and identical policy outcomes.
 *
 * trellis-php phase 1 (conventions §6.7): no adapter is delivered, so every
 * requested provider is located `unsupported` evidence. The cases that
 * upstream runs against a real pinned jscpd (complete evidence) are ported
 * with that phase-1 evidence; the cases that need a copied install without the
 * pinned tool (`unavailable` evidence, "required evidence that cannot run")
 * are deferred — there is no pinned-tool resolver yet (docs/parity/
 * cli-client-fleet.md).
 */

use Trellis\Audit\Run as AuditRun;
use Trellis\Client\Client;
use Trellis\Config\Load as ConfigLoad;
use Trellis\Contract\Report;
use Trellis\Report\AuditJson;
use Trellis\Tests\Audit\Fixtures\ProviderFixtures as P;
use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Client\Support\Parity;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    // A real clone-pair workspace — the fixture the provider suites share.
    $this->dir = TempDir::create('trellis-sdk-providers-');
    P::seedClonePair($this->dir);
    $this->dbDir = TempDir::create('trellis-sdk-providers-db-');
    $this->env = ['TRELLIS_DB' => "{$this->dbDir}/trellis.db"];
});

afterEach(function () {
    TempDir::remove($this->dir);
    TempDir::remove($this->dbDir);
});

describe('client SDK provider-capable parity (SPEC §16.4, §13.1)', function () {
    test('core, SDK and CLI return deep-equal jscpd evidence and policy outcomes', function () {
        // The exact configuration the CLI's --provider translation produces.
        $base = ConfigLoad::loadAuditConfig($this->dir);
        $config = [...$base, 'providers' => [...$base['providers'], 'jscpd' => ['mode' => 'exact']]];
        $core = AuditRun::runWorkspaceAudit($this->dir, ['config' => $config]);
        $sdk = Client::audit($this->dir, ['config' => $config]);
        expect(Parity::withoutRun($core['report']))->toEqual(Parity::withoutRun($sdk['report']))
            ->and($core['policy']['failed'])->toBeFalse()
            ->and($sdk['policy'])->toEqual($core['policy']);
        $cli = Cli::run(['audit', $this->dir, '--json', '--quiet', '--provider', 'jscpd:exact'], $this->env);
        expect($cli['code'])->toBe(0)
            ->and(Parity::withoutRun($sdk['report']))->toEqual(Parity::withoutRun(Parity::json($cli['stdout'])));

        // The carried jscpd evidence: located unsupported (phase 1), advisory —
        // and identical no matter which of the three surfaces produced it.
        $entry = P::providerEntry($sdk['report'], 'jscpd');
        expect($entry['state'])->toBe('unsupported')
            ->and($entry['scoring'])->toBe('advisory')
            ->and($entry['reason'])->toContain('adapter not delivered in trellis-php phase 1');

        // Optional-provider absence: the default native run carries no external
        // evidence, no namespaced metric, and the same score.
        $native = Client::audit($this->dir);
        expect($native['report']['score']['index'])->toBe($sdk['report']['score']['index'])
            ->and($native['report']['score']['partial'])->toBeFalse()
            ->and(Parity::externalProviderIds($native['report']))->toBe([])
            ->and(array_filter(array_keys($sdk['report']['metrics']), static fn(string $id): bool => str_starts_with($id, 'provider.')))->toBe([]);
    });

    test('the trellis.yaml providers block configures the same core path through SDK and CLI', function () {
        file_put_contents("{$this->dir}/trellis.yaml", "providers:\n  jscpd:\n    mode: normalized\n");
        $sdk = Client::audit($this->dir);
        $cli = Cli::run(['audit', $this->dir, '--json', '--quiet'], $this->env);
        expect($cli['code'])->toBe(0)
            ->and(Parity::withoutRun($sdk['report']))->toEqual(Parity::withoutRun(Parity::json($cli['stdout'])))
            ->and(P::providerEntry($sdk['report'], 'jscpd')['state'])->toBe('unsupported');
    });

    test('required evidence that cannot run trips policy identically through SDK and CLI (phase-1 unsupported)', function () {
        file_put_contents("{$this->dir}/trellis.yaml", "policy:\n  requireEvidence: [jscpd]\nproviders:\n  jscpd:\n    mode: exact\n");
        $sdk = Client::audit($this->dir);
        expect($sdk['policy']['failed'])->toBeTrue();
        $reason = Parity::failedReason($sdk);
        expect($reason['code'])->toBe('requirement-evidence-unsupported')
            ->and($reason['message'])->toContain('required analysis "jscpd" is unsupported')
            ->and(P::providerEntry($sdk['report'], 'jscpd')['state'])->toBe('unsupported');
        $cli = Cli::run(['audit', $this->dir, '--json', '--quiet'], $this->env);
        expect($cli['code'])->toBe(2)
            // The report is still emitted, deep-equal to the SDK's.
            ->and(Parity::withoutRun($sdk['report']))->toEqual(Parity::withoutRun(Parity::json($cli['stdout'])))
            ->and($cli['stderr'])->toContain($reason['message']);
    });

    test('a required provider the run never requested fails closed through SDK and CLI', function () {
        file_put_contents("{$this->dir}/trellis.yaml", "policy:\n  requireEvidence: [jscpd]\n");
        $sdk = Client::audit($this->dir);
        expect($sdk['policy']['failed'])->toBeTrue();
        $reason = Parity::failedReason($sdk);
        // Phase 1: the capability cannot be requested (upstream: requirement-analysis-unrequested).
        expect($reason['code'])->toBe('requirement-evidence-unsupported')
            ->and($reason['message'])->toContain('is not carried')
            ->and(Parity::externalProviderIds($sdk['report']))->toBe([]);
        $cli = Cli::run(['audit', $this->dir, '--json', '--quiet'], $this->env);
        expect($cli['code'])->toBe(2)
            ->and(Parity::withoutRun($sdk['report']))->toEqual(Parity::withoutRun(Parity::json($cli['stdout'])))
            ->and($cli['stderr'])->toContain($reason['message']);
    });

    test('a requested deferred capability carries unsupported evidence and fails policy identically', function () {
        file_put_contents("{$this->dir}/trellis.yaml", "policy:\n  requireEvidence: [sonarphp]\n");
        $base = ConfigLoad::loadAuditConfig($this->dir);
        $config = [...$base, 'providers' => [...$base['providers'], 'sonarphp' => []]];
        $sdk = Client::audit($this->dir, ['config' => $config]);
        $entry = P::providerEntry($sdk['report'], 'sonarphp');
        expect($entry['state'])->toBe('unsupported')
            ->and($entry['reason'])->toContain('deferred')
            ->and($sdk['policy']['failed'])->toBeTrue()
            ->and(Parity::failedReason($sdk)['code'])->toBe('requirement-evidence-unsupported');
        $cli = Cli::run(['audit', $this->dir, '--json', '--quiet', '--provider', 'sonarphp'], $this->env);
        expect($cli['code'])->toBe(2)
            ->and(Parity::withoutRun($sdk['report']))->toEqual(Parity::withoutRun(Parity::json($cli['stdout'])))
            ->and($cli['stderr'])->toContain(Parity::failedReason($sdk)['message']);
    });

    test('compare() keeps old provider evidence unrequested while refusing the identity transition', function () {
        // A provider-carrying current report (sonarphp is located unsupported evidence).
        $current = Client::audit($this->dir, ['config' => P::providerAuditConfig(['sonarphp' => []])]);
        expect($current['report']['score']['partial'])->toBeFalse()
            ->and($current['report']['evidence']['completeness'])->toBe('incomplete');
        // The pre-provider (1.0.0) artifact: the same measurement body minus the evidence area.
        $body = $current['report'];
        unset($body['evidence']);
        $old = Report::auditReport()->parse([...$body, 'schemaVersion' => '1.0.0']);
        $oldPath = "{$this->dbDir}/old.json";
        $currentPath = "{$this->dbDir}/current.json";
        file_put_contents($oldPath, AuditJson::renderAuditJson($old));
        file_put_contents($currentPath, AuditJson::renderAuditJson($current['report']));
        $sdk = Client::compare($oldPath, $currentPath);
        expect($sdk['policy'])->toBeNull()
            // Provider absence remains honest, but native identity provenance is incompatible.
            ->and($sdk['comparison']['compatibility']['comparable'])->toBeFalse()
            ->and(array_column($sdk['comparison']['compatibility']['issues'], 'code'))->toContain('schema-version');
        // The pre-provider side reads as unrequested — never a regression.
        $sonar = array_values(array_filter($sdk['comparison']['evidence']['providers'], static fn(array $p): bool => $p['providerId'] === 'sonarphp'))[0];
        expect($sonar['status'])->toBe('absent-on-baseline')
            ->and($sonar['baseline']['state'])->toBe('unrequested')
            ->and(implode(' ', array_column($sonar['reasons'], 'message')))->toContain('never as a regression');
        $cli = Cli::run(['compare', $oldPath, $currentPath, '--json']);
        expect($cli['code'])->toBe(2)
            ->and($sdk['comparison'])->toEqual(Parity::json($cli['stdout']));
    });

    test('invalid provider selections reject as typed operational errors, CLI exit-1 equivalent', function () {
        $cases = [
            ["providers:\n  frobnicator: {}\n", '/frobnicator/'],
            ["providers:\n  jscpd:\n    mode: fuzzy\n", '/providers\.jscpd\.mode/'],
            ["providers:\n  sonarphp:\n    rules: []\n", '/sonarphp/'],
        ];
        foreach ($cases as [$yaml, $pattern]) {
            $configPath = "{$this->dir}/trellis.yaml";
            file_put_contents($configPath, $yaml);
            // The SDK surfaces the core's typed operational error…
            $sdkMessage = 'no error thrown';
            try {
                Client::audit($this->dir, ['configPath' => $configPath]);
            } catch (Trellis\Config\ConfigError $error) {
                $sdkMessage = $error->getMessage();
            }
            expect($sdkMessage)->toMatch($pattern);
            // …and the CLI maps the identical core error onto exit 1.
            $cli = Cli::run(['audit', $this->dir, '--config', $configPath, '--quiet'], $this->env);
            expect($cli['code'])->toBe(1)
                ->and($cli['stdout'])->toBe('')
                ->and($cli['stderr'])->toContain($sdkMessage);
        }
    });
});
