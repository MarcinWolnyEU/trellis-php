<?php

declare(strict_types=1);

/*
 * Port of src/cli/compare.test.ts — `trellis compare <a.json> <b.json>`
 * (SPEC §9, §12, trellis-9a88): artifact comparison without an audit. A
 * comparable pair prints the delta summary and exits 0; a `--config` policy
 * gates the comparison (exit 2, comparison still emitted); an incompatible
 * pair fails closed (exit 2) with explicit reasons; unreadable artifacts or
 * configuration are operational errors (exit 1). Artifacts are real
 * core-produced reports saved to a temp dir.
 */

use Trellis\Report\AuditJson;
use Trellis\Tests\Audit\Fixtures\AuditFixtures as F;
use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->dir = TempDir::create('trellis-cli-compare-');
    $clean = F::auditFixture('clean');
    $sloppy = F::auditFixture('sloppy');
    try {
        $this->clean = "{$this->dir}/clean.json";
        $this->sloppy = "{$this->dir}/sloppy.json";
        file_put_contents($this->clean, AuditJson::renderAuditJson($clean->report));
        file_put_contents($this->sloppy, AuditJson::renderAuditJson($sloppy->report));
    } finally {
        ($clean->cleanup)();
        ($sloppy->cleanup)();
    }
});

afterEach(function () {
    TempDir::remove($this->dir);
});

describe('trellis compare', function () {
    test('prints the comparison summary for a comparable pair (exit 0)', function () {
        $run = Cli::run(['compare', $this->clean, $this->sloppy]);
        expect($run['code'])->toBe(0)
            ->and($run['stdout'])->toContain('trellis compare ·')
            ->and($run['stdout'])->toContain('comparable: yes')
            ->and($run['stdout'])->toMatch('#index: 0/100 → \d+/100 \(\+\d+\) · lower is better#u')
            ->and($run['stdout'])->toContain('metric deltas:')
            ->and($run['stdout'])->toMatch('/findings: \d+ new · \d+ resolved · \d+ persistent/u');
    });

    test('--json emits the structured comparison', function () {
        $run = Cli::run(['compare', $this->clean, $this->sloppy, '--json']);
        expect($run['code'])->toBe(0);
        $comparison = json_decode($run['stdout'], true, 512, JSON_THROW_ON_ERROR);
        expect($comparison['compatibility']['comparable'])->toBeTrue()
            ->and($comparison['score']['delta'])->toBeGreaterThan(0)
            ->and($comparison['metrics'])->toBeArray()
            ->and($comparison['findings']['new'])->toBeArray();
    });

    test('--md emits a markdown summary', function () {
        $run = Cli::run(['compare', $this->clean, $this->sloppy, '--md']);
        expect($run['code'])->toBe(0)
            ->and($run['stdout'])->toContain('# trellis compare —')
            ->and($run['stdout'])->toContain('## Index');
    });

    test('a tripped --config policy exits 2 with the comparison still emitted', function () {
        $configPath = "{$this->dir}/trellis.yaml";
        file_put_contents($configPath, "policy:\n  regression: {}\n  failOnNew:\n    - import-cycle\n");
        $run = Cli::run(['compare', $this->clean, $this->sloppy, '--config', $configPath]);
        expect($run['code'])->toBe(2)
            ->and($run['stdout'])->toContain('trellis compare ·')
            ->and($run['stderr'])->toContain('policy score-regression failed')
            ->and($run['stderr'])->toContain('policy new-findings failed');
    });

    test('a passing --config policy stays clean', function () {
        $configPath = "{$this->dir}/trellis.yaml";
        file_put_contents($configPath, "policy:\n  maxIndex: 100\n");
        expect(Cli::run(['compare', $this->clean, $this->sloppy, '--config', $configPath])['code'])->toBe(0);
    });

    test('an incompatible pair fails closed (exit 2) with explicit reasons', function () {
        $tampered = json_decode((string) file_get_contents($this->sloppy), true);
        $tampered['scoringVersion'] = '0.0.0-tampered';
        file_put_contents($this->sloppy, json_encode($tampered, JSON_PRETTY_PRINT));
        $run = Cli::run(['compare', $this->clean, $this->sloppy]);
        expect($run['code'])->toBe(2)
            ->and($run['stdout'])->toContain('comparable: NO')
            ->and($run['stderr'])->toContain('not comparable')
            ->and($run['stderr'])->toContain('scoring-version');
    });

    test('an unreadable artifact is an operational error (exit 1)', function () {
        $run = Cli::run(['compare', "{$this->dir}/absent.json", $this->sloppy]);
        expect($run['code'])->toBe(1)
            ->and($run['stdout'])->toBe('')
            ->and($run['stderr'])->toContain('cannot read report artifact');
    });

    test('an invalid artifact is an operational error (exit 1)', function () {
        $bad = "{$this->dir}/bad.json";
        file_put_contents($bad, json_encode(['not' => 'a report']));
        $run = Cli::run(['compare', $bad, $this->sloppy]);
        expect($run['code'])->toBe(1)
            ->and($run['stderr'])->toContain('invalid audit report');
    });

    test('an invalid --config file is an operational error (exit 1)', function () {
        $configPath = "{$this->dir}/trellis.yaml";
        file_put_contents($configPath, "policy:\n  maxIndex: 400\n");
        $run = Cli::run(['compare', $this->clean, $this->sloppy, '--config', $configPath]);
        expect($run['code'])->toBe(1)
            ->and($run['stderr'])->toContain('policy.maxIndex');
    });
});
