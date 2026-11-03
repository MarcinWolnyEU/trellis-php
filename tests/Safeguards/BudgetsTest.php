<?php

declare(strict_types=1);

use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// Additions to src/safeguards/budgets.test.ts coverage for the PHP port (the
// upstream cases live in InspectChecksTest): phpcpd as a duplication surface.

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-budgets-');
    $this->result = fn(): array => F::result($this->repo, 'duplication-budget');
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('phpcpd duplication surface', function () {
    test('a composer script running phpcpd is configured at its script line', function () {
        F::put($this->repo, 'composer.json', F::manifest(['dups' => 'vendor/bin/phpcpd src']));
        $result = ($this->result)();
        expect($result['evidence'])->toBe('configured')
            ->and($result['locations'])->toBe([['path' => 'composer.json', 'range' => ['start' => ['line' => 4], 'end' => ['line' => 4]]]])
            ->and($result['notes'])->toBe("script 'dups' runs phpcpd; no CI workflow references the script");
    });

    test('a CI-reachable phpcpd script is structurally-wired', function () {
        F::put($this->repo, 'composer.json', F::manifest(['dups' => 'phpcpd --min-lines=5 src', 'verify' => ['@dups']]));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer verify']));
        $result = ($this->result)();
        expect($result['evidence'])->toBe('structurally-wired')
            ->and($result['notes'])->toBe("script 'dups' runs phpcpd and is reachable from .github/workflows/ci.yml");
    });

    test('a CI step running phpcpd is wired at the step, with no composer.json', function () {
        F::put($this->repo, '.gitlab-ci.yml', "dups:\n  script:\n    - tools/phpcpd.phar src\n");
        $result = ($this->result)();
        expect($result['evidence'])->toBe('structurally-wired')
            ->and($result['locations'])->toBe([['path' => '.gitlab-ci.yml', 'range' => ['start' => ['line' => 3], 'end' => ['line' => 3]]]]);
    });

    test('a jscpd budget file wins over phpcpd', function () {
        F::put($this->repo, '.jscpd.json', "{\"threshold\": 2}\n");
        F::put($this->repo, 'composer.json', F::manifest(['dups' => 'phpcpd src']));
        $result = ($this->result)();
        expect($result['evidence'])->toBe('configured')
            ->and($result['locations'])->toBe([['path' => '.jscpd.json']]);
    });

    test('the version probe and the package name are not phpcpd runs', function () {
        F::put($this->repo, 'composer.json', F::manifest(['v' => 'phpcpd --version', 'add' => 'composer require sebastian/phpcpd']));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['phpcpd --version', 'composer require --dev sebastian/phpcpd']));
        expect(($this->result)()['evidence'])->toBe('absent');
    });
});
