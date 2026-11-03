<?php

declare(strict_types=1);

/*
 * Port of src/cli/brand.test.ts — `trellis brand <repo-path>`: findings are
 * reported (exit 0 by default), `--json` matches the SDK brand report,
 * `--md` is a markdown table, `--fail-on findings` opts into exit 2.
 */

use Trellis\Client\Client;
use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    // Only a README without badges → every rule reports a finding.
    $this->dir = TempDir::create('trellis-cli-brand-');
    file_put_contents("{$this->dir}/README.md", "# fixture\n");
});

afterEach(function () {
    TempDir::remove($this->dir);
});

describe('trellis brand', function () {
    test('prints findings and exits 0 by default', function () {
        $run = Cli::run(['brand', $this->dir]);
        expect($run['code'])->toBe(0)
            ->and($run['stdout'])->toContain('trellis brand')
            ->and($run['stdout'])->toContain('4 findings / 4 rules')
            ->and($run['stdout'])->toContain('readme-badges: README.md lacks badges: Packagist, CI, license');
    });

    test('--json matches the SDK brand report', function () {
        $run = Cli::run(['brand', $this->dir, '--json']);
        expect($run['code'])->toBe(0)
            ->and(json_decode($run['stdout'], true))->toEqual(Client::brand($this->dir));
    });

    test('--md emits a markdown table', function () {
        $run = Cli::run(['brand', $this->dir, '--md']);
        expect($run['code'])->toBe(0)
            ->and($run['stdout'])->toContain('# Brand check')
            ->and($run['stdout'])->toContain('| Rule | Finding |');
    });

    test('--fail-on findings exits 2 when findings exist', function () {
        $run = Cli::run(['brand', $this->dir, '--fail-on', 'findings']);
        expect($run['code'])->toBe(2)
            ->and($run['stderr'])->toContain('brand findings detected (4)');
    });

    test('--fail-on none keeps exit 0 and an unknown mode is a usage error (PHP addition)', function () {
        expect(Cli::run(['brand', $this->dir, '--fail-on', 'none'])['code'])->toBe(0);
        $bad = Cli::run(['brand', $this->dir, '--fail-on', 'drift']);
        expect($bad['code'])->toBe(1)
            ->and($bad['stderr'])->toContain('Allowed choices are findings, none.');
    });
});
