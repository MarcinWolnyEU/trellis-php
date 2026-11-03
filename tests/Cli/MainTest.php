<?php

declare(strict_types=1);

/*
 * Port of src/cli/main.test.ts — the program surface: usage errors, version,
 * unknown commands, `standards`, `drift` and the audit smoke test, plus the
 * program help. Process-level cases spawn `php bin/trellis`; the rest run
 * in-process.
 *
 * PHP wording: an unknown option is symfony/console's `The "--x" option does
 * not exist.` (commander: `error: unknown option '--x'`).
 */

use Trellis\Tests\Audit\Fixtures\AuditFixtures as F;
use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Support\TempDir;

describe('trellis (program)', function () {
    test('rejects unknown audit flags before accessing the workspace', function () {
        $run = Cli::spawn(['audit', '/missing-workspace', '--unknown-option']);
        expect($run['code'])->toBe(1)
            ->and($run['stdout'])->toBe('')
            ->and($run['stderr'])->toContain('"--unknown-option" option does not exist');
    });

    test('--version prints the package version', function () {
        $run = Cli::spawn(['--version']);
        expect($run['code'])->toBe(0)
            ->and(trim($run['stdout']))->toMatch('/^\d+\.\d+\.\d+$/')
            ->and(trim($run['stdout']))->toBe(Trellis\Version::VERSION);
    });

    test('an unknown command exits non-zero', function () {
        $run = Cli::spawn(['does-not-exist']);
        expect($run['code'])->not->toBe(0)
            ->and($run['stdout'])->toBe('');
    });

    test('a missing required argument is a usage error (exit 1, PHP addition)', function () {
        $run = Cli::run(['audit']);
        expect($run['code'])->toBe(1)
            ->and($run['stdout'])->toBe('')
            ->and($run['stderr'])->toContain('Not enough arguments');
    });
});

describe('trellis standards', function () {
    test('prints the canonical set version and a per-file table', function () {
        $run = Cli::run(['standards']);
        expect($run['code'])->toBe(0)
            ->and($run['stdout'])->toContain('canonical set')
            ->and($run['stdout'])->toContain('.php-cs-fixer.dist.php')
            ->and($run['stdout'])->toContain('matcher');
    });

    test('--json emits the manifest document', function () {
        $run = Cli::run(['standards', '--json']);
        expect($run['code'])->toBe(0);
        $manifest = json_decode($run['stdout'], true, 512, JSON_THROW_ON_ERROR);
        expect($manifest['version'])->toMatch('/^\d+\.\d+\.\d+$/')
            ->and($manifest['files'])->toBeList()
            ->and($manifest['files'][0])->toHaveKey('matcher')
            ->and($manifest)->toEqual(Trellis\Standards\Manifest::loadManifest());
    });

    test('--md emits a markdown table', function () {
        $run = Cli::run(['standards', '--md']);
        expect($run['code'])->toBe(0)
            ->and($run['stdout'])->toContain('# Canonical standards')
            ->and($run['stdout'])->toContain('| File | Version | Matcher |');
    });
});

describe('trellis drift', function () {
    beforeEach(function () {
        $this->dir = TempDir::create('trellis-cli-drift-');
        // A repo with no canonical files at all → every file reports missing.
        file_put_contents("{$this->dir}/README.md", "# fixture\n");
    });

    afterEach(function () {
        TempDir::remove($this->dir);
    });

    test('prints a per-file drift table for a repo lacking canonical files', function () {
        $run = Cli::run(['drift', $this->dir, '--fail-on', 'none']);
        expect($run['code'])->toBe(0)
            ->and($run['stdout'])->toContain('trellis drift')
            ->and($run['stdout'])->toContain('.php-cs-fixer.dist.php')
            ->and($run['stdout'])->toContain('MISS');
    });

    test('--json emits a parseable drift report with a summary', function () {
        $run = Cli::run(['drift', $this->dir, '--json', '--fail-on', 'none']);
        expect($run['code'])->toBe(0);
        $report = json_decode($run['stdout'], true, 512, JSON_THROW_ON_ERROR);
        expect($report['canonicalVersion'])->toMatch('/^\d+\.\d+\.\d+$/')
            ->and($report['files'])->toBeList()
            ->and($report['summary']['missing'])->toBe(count($report['files']));
    });

    test('--md emits a markdown table', function () {
        $run = Cli::run(['drift', $this->dir, '--md', '--fail-on', 'none']);
        expect($run['code'])->toBe(0)
            ->and($run['stdout'])->toContain('# Canonical drift')
            ->and($run['stdout'])->toContain('| File | State | Matcher | Note |');
    });

    test('an unbundled --canonical version errors out', function () {
        $run = Cli::run(['drift', $this->dir, '--canonical', '9.9.9']);
        expect($run['code'])->not->toBe(0)
            ->and($run['stderr'])->toContain('not bundled');
    });

    test('an unknown --fail-on mode is a usage error listing the choices (PHP addition)', function () {
        $run = Cli::run(['drift', $this->dir, '--fail-on', 'everything']);
        expect($run['code'])->toBe(1)
            ->and($run['stdout'])->toBe('')
            ->and($run['stderr'])->toContain('Allowed choices are drift, none.');
    });
});

describe('trellis audit (program smoke)', function () {
    beforeEach(function () {
        // A minimal workspace; the full audit surface lives in AuditTest.
        $this->dir = TempDir::create('trellis-cli-audit-');
        F::seedFixtureRepo($this->dir, 'clean');
    });

    afterEach(function () {
        TempDir::remove($this->dir);
    });

    test('prints the sloppiness report for a clean workspace (exit 0)', function () {
        $run = Cli::spawn(['audit', $this->dir, '--quiet'], ['TRELLIS_DB' => "{$this->dir}/trellis.db"]);
        expect($run['code'])->toBe(0)
            ->and($run['stdout'])->toContain('sloppiness index 0/100')
            ->and($run['stdout'])->toContain('lower is better')
            ->and(file_exists("{$this->dir}/trellis.db"))->toBeFalse();
    });

    test('--help lists the deterministic surface (audit + compare)', function () {
        $run = Cli::run(['--help']);
        expect($run['code'])->toBe(0)
            ->and($run['stdout'])->toContain('sloppiness audit')
            ->and($run['stdout'])->toContain('audit')
            ->and($run['stdout'])->toContain('compare')
            ->and($run['stdout'])->toContain('fleet')
            ->and($run['stdout'])->toContain('--json');
    });
});
