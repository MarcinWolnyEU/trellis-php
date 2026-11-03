<?php

declare(strict_types=1);

/*
 * Port of src/client/index.test.ts — SDK ⇄ CLI parity (SPEC §12, §13.1,
 * trellis-9a88). The SDK calls the same core services the CLI folds, so a
 * programmatic audit/compare/fleet/drift and a CLI run of the same inputs
 * produce deep-equal results — the "one code path" proof, covering
 * measurement AND policy. The only fields that differ are the wall-clock run
 * metadata (`run.auditedAt`, `run.durationMs`), stripped before comparison.
 * The CLI side is a real `php bin/trellis` process.
 */

use Trellis\Client\Client;
use Trellis\Config\ConfigError;
use Trellis\Report\AuditJson;
use Trellis\Tests\Audit\Fixtures\AuditFixtures as F;
use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Client\Support\Parity;
use Trellis\Tests\Support\TempDir;

describe('client SDK (deterministic surface)', function () {
    beforeEach(function () {
        // A workspace with hotspots — no credentials or project tools needed.
        $this->dir = TempDir::create('trellis-sdk-');
        F::seedFixtureRepo($this->dir, 'sloppy');
        $this->dbDir = TempDir::create('trellis-sdk-db-');
        $this->dbPath = "{$this->dbDir}/trellis.db";
        $this->saveFixtures = function (): array {
            $clean = F::auditFixture('clean');
            $sloppy = F::auditFixture('sloppy');
            try {
                $a = "{$this->dbDir}/a.json";
                $b = "{$this->dbDir}/b.json";
                file_put_contents($a, AuditJson::renderAuditJson($clean->report));
                file_put_contents($b, AuditJson::renderAuditJson($sloppy->report));

                return [$a, $b];
            } finally {
                ($clean->cleanup)();
                ($sloppy->cleanup)();
            }
        };
    });

    afterEach(function () {
        TempDir::remove($this->dir);
        TempDir::remove($this->dbDir);
    });

    test('audit() and the CLI produce deep-equal reports (one measurement code path)', function () {
        $sdk = Client::audit($this->dir);
        $cli = Cli::spawn(['audit', $this->dir, '--json', '--quiet'], ['TRELLIS_DB' => $this->dbPath]);
        expect($cli['code'])->toBe(0)
            ->and(Parity::withoutRun($sdk['report']))->toEqual(Parity::withoutRun(Parity::json($cli['stdout'])));
    });

    test('audit() and the CLI apply one policy code path', function () {
        file_put_contents("{$this->dir}/trellis.yaml", "policy:\n  maxIndex: 0\n");
        $sdk = Client::audit($this->dir);
        expect($sdk['policy']['failed'])->toBeTrue();
        $reason = Parity::failedReason($sdk);
        expect($reason['code'])->toBe('index-exceeds-max');
        $cli = Cli::spawn(['audit', $this->dir, '--json', '--quiet'], ['TRELLIS_DB' => $this->dbPath]);
        expect($cli['code'])->toBe(2)
            ->and(Parity::json($cli['stdout'])['score']['index'])->toBe($sdk['report']['score']['index'])
            ->and($cli['stderr'])->toContain($reason['message']);
    });

    test('audit() takes a raw config array and gates exactly like the CLI --config file (PHP addition)', function () {
        $configPath = "{$this->dbDir}/trellis.yaml";
        file_put_contents($configPath, "policy:\n  maxIndex: 0\n");
        $sdk = Client::audit($this->dir, ['config' => ['policy' => ['maxIndex' => 0]]]);
        expect($sdk['policy']['failed'])->toBeTrue()
            ->and(Parity::failedReason($sdk)['code'])->toBe('index-exceeds-max');
        $cli = Cli::spawn(['audit', $this->dir, '--json', '--quiet', '--config', $configPath], ['TRELLIS_DB' => $this->dbPath]);
        expect($cli['code'])->toBe(2)
            ->and(Parity::withoutRun($sdk['report']))->toEqual(Parity::withoutRun(Parity::json($cli['stdout'])))
            ->and($cli['stderr'])->toContain(Parity::failedReason($sdk)['message'])
            // An invalid raw config is the same operational error class as an invalid file.
            ->and(fn() => Client::audit($this->dir, ['config' => ['policy' => ['maxIndex' => 400]]]))
            ->toThrow(ConfigError::class, 'policy.maxIndex');
    });

    test('audit() is stateless by default — no database, no files (SPEC §8, §10)', function () {
        $restore = Cli::withEnv(['TRELLIS_DB' => $this->dbPath]);
        try {
            $result = Client::audit($this->dir);
        } finally {
            $restore();
        }
        expect($result)->not->toHaveKey('historyRunId')
            ->and($result)->not->toHaveKey('baseline')
            ->and(file_exists($this->dbPath))->toBeFalse()
            ->and(file_exists("{$this->dir}/.trellis"))->toBeFalse()
            ->and(file_exists("{$this->dir}/.trellis-php"))->toBeFalse();
    });

    test('audit() with history persists and resolves the stored baseline', function () {
        $first = Client::audit($this->dir, ['history' => true, 'db' => $this->dbPath]);
        expect($first)->toHaveKey('historyRunId');
        $second = Client::audit($this->dir, ['history' => true, 'db' => $this->dbPath]);
        expect($second)->toHaveKey('baseline')
            ->and(Parity::withoutRun($second['baseline']))->toEqual(Parity::withoutRun($first['report']));
    });

    test('compare() and the CLI produce deep-equal comparisons (one code path)', function () {
        [$a, $b] = ($this->saveFixtures)();
        $sdk = Client::compare($a, $b);
        expect($sdk['policy'])->toBeNull();
        $cli = Cli::spawn(['compare', $a, $b, '--json']);
        expect($cli['code'])->toBe(0)
            ->and($sdk['comparison'])->toEqual(Parity::json($cli['stdout']));
    });

    test('compare() and the CLI apply one policy code path', function () {
        [$a, $b] = ($this->saveFixtures)();
        $configPath = "{$this->dbDir}/trellis.yaml";
        file_put_contents($configPath, "policy:\n  regression: {}\n");
        $sdk = Client::compare($a, $b, ['configPath' => $configPath]);
        expect($sdk['policy']['failed'])->toBeTrue();
        $cli = Cli::spawn(['compare', $a, $b, '--config', $configPath]);
        expect($cli['code'])->toBe(2)
            ->and($cli['stderr'])->toContain('policy score-regression failed');
    });

    test('assessPolicy() re-exports the exit-code rule', function () {
        $sdk = Client::audit($this->dir);
        $tripped = Client::assessPolicy($sdk['report'], ['maxIndex' => 0, 'budgets' => [], 'failOnNew' => [], 'requireEvidence' => []]);
        expect($tripped['failed'])->toBeTrue();
        $clean = Client::assessPolicy($sdk['report'], ['budgets' => [], 'failOnNew' => [], 'requireEvidence' => []]);
        expect($clean['failed'])->toBeFalse();
    });

    test('fleet() and the CLI produce deep-equal fleet reports (one code path)', function () {
        $cleanDir = TempDir::create('trellis-sdk-clean-');
        try {
            F::seedFixtureRepo($cleanDir, 'clean');
            $targetsPath = "{$this->dbDir}/targets.yaml";
            file_put_contents($targetsPath, "targets:\n  - id: clean\n    path: {$cleanDir}\n  - id: sloppy\n    path: {$this->dir}\n");
            $sdk = Client::fleet($targetsPath);
            $cli = Cli::spawn(['fleet', '--targets', $targetsPath, '--json'], ['TRELLIS_DB' => $this->dbPath]);
            expect($cli['code'])->toBe(0)
                ->and(Parity::stripFleetClock($sdk))->toEqual(Parity::stripFleetClock(Parity::json($cli['stdout'])))
                ->and(Client::assessFleet($sdk))->toBe(['failed' => false, 'reasons' => []]);
        } finally {
            TempDir::remove($cleanDir);
        }
    });

    test('report() projects the sloppiness history', function () {
        Client::audit($this->dir, ['history' => true, 'db' => $this->dbPath]);
        $dashboard = Client::report(['db' => $this->dbPath]);
        expect($dashboard['audits']['snapshot'])->toHaveCount(1)
            ->and($dashboard['audits']['snapshot'][0]['index'])->toBeGreaterThan(0);
    });
});

describe('client SDK compatibility boundaries', function () {
    beforeEach(function () {
        $this->dir = TempDir::create('trellis-sdk-history-');
        file_put_contents("{$this->dir}/README.md", "# fixture\n");
        file_put_contents("{$this->dir}/composer.json", json_encode(['name' => 'fixture/sdk', 'autoload' => ['psr-4' => ['Fixture\\' => 'src/']]]));
        file_put_contents("{$this->dir}/.gitignore", "vendor\n");
    });

    afterEach(function () {
        TempDir::remove($this->dir);
    });

    test("drift() matches the CLI's JSON drift report", function () {
        $sdk = Client::drift($this->dir);
        $cli = Cli::spawn(['drift', $this->dir, '--json', '--fail-on', 'none']);
        expect($cli['code'])->toBe(0)
            ->and($sdk)->toEqual(Parity::json($cli['stdout']));
    });

    test('report() on an empty store returns an empty dashboard', function () {
        $dashboard = Client::report(['db' => ':memory:']);
        expect($dashboard['audits']['snapshot'])->toBe([])
            ->and($dashboard['audits']['repos'])->toBe([]);
    });

    test('brand() and guide() are the core results (PHP addition)', function () {
        expect(Client::brand($this->dir))->toEqual(Trellis\Standards\Brand::checkBrand($this->dir))
            ->and(Client::guide('cleanup'))->toBe(Trellis\Guides\Guides::getGuide('cleanup'))
            ->and(fn() => Client::fleet("{$this->dir}/absent.yaml"))->toThrow(Trellis\Fleet\TargetsError::class);
    });
});
