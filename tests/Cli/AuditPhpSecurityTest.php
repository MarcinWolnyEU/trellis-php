<?php

declare(strict_types=1);

/*
 * The PHP runtime security advisory printed by `trellis audit` after the
 * safeguards (docs/php-security.md). It reads the bundled offline databases
 * and describes the machine, so it appears in the terminal rendering only.
 * `--php-version` pins the version so the assertions do not depend on the
 * PHP running the suite or on today's date (7.4 ended on 2022-11-28).
 */

use Trellis\Tests\Audit\Fixtures\AuditFixtures as F;
use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->dir = TempDir::create('trellis-cli-phpsec-');
    F::seedFixtureRepo($this->dir, 'sloppy');
});

afterEach(function () {
    TempDir::remove($this->dir);
});

describe('trellis audit PHP security advisory', function () {
    test('prints the end-of-life recommendation for an unsupported version after the safeguards', function () {
        $run = Cli::run(['audit', $this->dir, '--quiet', '--php-version', '7.4.30']);

        expect($run['code'])->toBe(0)
            ->and($run['stdout'])->toContain('Found PHP 7.4.30 with security vulnerabilities:')
            ->and($run['stdout'])->toContain('Update your version of PHP to 8.')
            ->and($run['stdout'])->toContain('as 7.4 reached its end of life at 2022-11-28')
            ->and(strpos($run['stdout'], 'safeguards'))->toBeLessThan(strpos($run['stdout'], 'Found PHP 7.4.30'));
    });

    test('--php-version off skips the advisory', function () {
        $run = Cli::run(['audit', $this->dir, '--quiet', '--php-version', 'off']);

        expect($run['code'])->toBe(0)
            ->and($run['stdout'])->not->toContain('Found PHP')
            ->and($run['stdout'])->not->toContain('end of life');
    });

    test('keeps the advisory out of the machine-readable artifacts', function () {
        $json = Cli::run(['audit', $this->dir, '--quiet', '--json', '--php-version', '7.4.30']);
        $md = Cli::run(['audit', $this->dir, '--quiet', '--md', '--php-version', '7.4.30']);

        expect($json['stdout'])->not->toContain('Found PHP')
            ->and($json['stdout'])->not->toContain('end of life')
            ->and($md['stdout'])->not->toContain('Found PHP');
    });
});
