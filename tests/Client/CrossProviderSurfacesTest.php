<?php

declare(strict_types=1);

/*
 * Port of src/client/cross-provider-surfaces.test.ts (trellis-1e03) —
 * combined provider evidence across the actual surfaces: core, SDK, CLI,
 * fleet and SQLite history carry the same mixed evidence, and a baseline
 * recorded with it is resolved unchanged after the selection shrinks.
 *
 * Upstream's case needs complete jscpd, knip and dependency-cruiser
 * evidence (skipped without the pinned tools). trellis-php phase 1 delivers
 * no adapter, so the ported case selects all four PHP providers — jscpd,
 * dead-code-detector (with entries), deptrac (with a cycle rule) and
 * sonarphp — and proves the located `unsupported` evidence of each travels
 * identically through every surface. The complete-evidence variant is
 * deferred to the adapter waves (docs/parity/cli-client-fleet.md).
 */

use Trellis\Audit\Run as AuditRun;
use Trellis\Client\Client;
use Trellis\Contract\Report;
use Trellis\Tests\Audit\Fixtures\ProviderFixtures as P;
use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Client\Support\Parity;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->root = TempDir::create('trellis-cross-surfaces-');
    P::seedClonePair($this->root);
    $this->configPath = "{$this->root}/trellis.yaml";
    file_put_contents(
        $this->configPath,
        "providers:\n  jscpd: { mode: exact }\n  sonarphp: {}\n  dead-code-detector: { entries: [src/CloneA.php] }\n"
            . "  deptrac:\n    rules: [{kind: cycle, name: runtime-cycles, edges: [runtime]}]\n",
    );
});

afterEach(function () {
    TempDir::remove($this->root);
});

describe('cross-provider public surfaces', function () {
    test('preserves mixed evidence through CLI, SDK, fleet and SQLite', function () {
        $core = AuditRun::runWorkspaceAudit($this->root);
        $sdk = Client::audit($this->root);
        expect(Parity::withoutRun($sdk['report']))->toEqual(Parity::withoutRun($core['report']));
        foreach (['jscpd', 'dead-code-detector', 'deptrac', 'sonarphp'] as $id) {
            expect(P::providerEntry($core['report'], $id)['state'])->toBe('unsupported');
        }
        $cli = Cli::spawn(['audit', $this->root, '--json'], ['TRELLIS_DB' => "{$this->root}/unused.db"]);
        expect(['code' => $cli['code'], 'stderr' => $cli['stderr']])->toBe(['code' => 0, 'stderr' => ''])
            ->and(Parity::withoutRun(Report::auditReport()->parse(Parity::json($cli['stdout']))))->toEqual(Parity::withoutRun($core['report']));

        $targets = "{$this->root}/targets.yaml";
        file_put_contents($targets, "targets:\n  - id: shared\n    path: " . json_encode($this->root) . "\n");
        $fleet = Client::fleet($targets);
        expect($fleet['entries'][0]['ok'])->toBeTrue()
            ->and(Parity::withoutRun($fleet['entries'][0]['report']))->toEqual(Parity::withoutRun($core['report']));

        $db = "{$this->root}/history.db";
        $stored = Client::audit($this->root, ['history' => true, 'db' => $db]);
        expect($stored['historyRunId'])->toBeGreaterThan(0);
        file_put_contents($this->configPath, "providers:\n  sonarphp: {}\n");
        $next = Client::audit($this->root, ['history' => true, 'db' => $db]);
        expect($next['baseline'])->toEqual($stored['report'])
            ->and($next['report']['score'])->toEqual($stored['report']['score'])
            ->and(P::providerEntry($next['baseline'], 'jscpd')['state'])->toBe('unsupported')
            ->and(Parity::externalProviderIds($next['report']))->toBe(['sonarphp']);
    });
});
