<?php

declare(strict_types=1);

/*
 * Port of src/cli/report.test.ts — `trellis report`: the history dashboard
 * over the central store — empty on a fresh store, the snapshot and the
 * compatible series after two recorded audits, the `--repo` filter, and the
 * human dashboard. PHP report identities are `<root basename>#…` (trellis-php
 * hardening: never the audited manifest's name; upstream `fixture-<kind>#…`).
 */

use Trellis\Tests\Audit\Fixtures\AuditFixtures as F;
use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->repoDir = TempDir::create('trellis-report-repo-');
    F::seedFixtureRepo($this->repoDir, 'sloppy');
    $this->workDir = TempDir::create('trellis-report-work-');
    $this->dbPath = "{$this->workDir}/trellis.db";
    $this->auditRun = function (): void {
        $run = Cli::run(['audit', $this->repoDir, '--history', '--db', $this->dbPath, '--quiet'], ['TRELLIS_DB' => '']);
        expect($run['code'])->toBe(0);
    };
});

afterEach(function () {
    TempDir::remove($this->repoDir);
    TempDir::remove($this->workDir);
});

describe('trellis report', function () {
    test('reports an empty dashboard on a store with no runs', function () {
        $run = Cli::run(['report', '--db', $this->dbPath, '--json'], ['TRELLIS_DB' => '']);
        expect($run['code'])->toBe(0);
        $report = json_decode($run['stdout'], true, 512, JSON_THROW_ON_ERROR);
        expect($report['audits']['snapshot'])->toBe([])
            ->and($report['audits']['repos'])->toBe([]);
    });

    test('after two recorded audits, shows the snapshot and the compatible series', function () {
        ($this->auditRun)();
        ($this->auditRun)();
        $run = Cli::run(['report', '--db', $this->dbPath, '--json'], ['TRELLIS_DB' => '']);
        expect($run['code'])->toBe(0);
        $report = json_decode($run['stdout'], true, 512, JSON_THROW_ON_ERROR);
        expect($report['audits']['snapshot'])->toHaveCount(1);
        $entry = $report['audits']['snapshot'][0];
        expect($entry['repo'])->toStartWith(basename($this->repoDir) . '#')
            ->and($entry['runs'])->toBe(2)
            // Same workspace, unchanged ⇒ the index move is exactly zero.
            ->and($entry['indexDelta'])->toBe(0)
            ->and($entry['index'])->toBeGreaterThan(0);
        $detail = $report['audits']['repos'][0];
        expect($detail['runs'])->toHaveCount(2)
            ->and($detail['runs'][0]['index'])->toBe($entry['index']);
    });

    test('the --repo filter narrows the dashboard to one identity', function () {
        ($this->auditRun)();
        $full = json_decode(Cli::run(['report', '--db', $this->dbPath, '--json'], ['TRELLIS_DB' => ''])['stdout'], true);
        $identity = $full['audits']['snapshot'][0]['repo'];
        $run = Cli::run(['report', '--repo', $identity, '--db', $this->dbPath, '--json'], ['TRELLIS_DB' => '']);
        expect($run['code'])->toBe(0);
        $report = json_decode($run['stdout'], true);
        expect($report['scope']['repo'])->toBe($identity)
            ->and(array_column($report['audits']['snapshot'], 'repo'))->toBe([$identity]);
    });

    test('renders the human dashboard with the snapshot table after a run', function () {
        ($this->auditRun)();
        $run = Cli::run(['report', '--db', $this->dbPath], ['TRELLIS_DB' => '']);
        expect($run['code'])->toBe(0)
            ->and($run['stdout'])->toContain('trellis report · sloppiness history')
            ->and($run['stdout'])->toContain('lower is better')
            ->and($run['stdout'])->toContain(basename($this->repoDir) . '#');
    });

    test('--md renders the markdown dashboard and the JSON equals the SDK report (PHP addition)', function () {
        ($this->auditRun)();
        $md = Cli::run(['report', '--db', $this->dbPath, '--md'], ['TRELLIS_DB' => '']);
        $json = Cli::run(['report', '--db', $this->dbPath, '--json'], ['TRELLIS_DB' => '']);
        expect($md['code'])->toBe(0)
            ->and($md['stdout'])->toStartWith('#')
            ->and(json_decode($json['stdout'], true))->toEqual(Trellis\Client\Client::report(['db' => $this->dbPath]));
    });
});
