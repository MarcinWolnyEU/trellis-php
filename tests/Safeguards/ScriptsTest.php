<?php

declare(strict_types=1);

use Trellis\Safeguards\Shell;
use Trellis\Safeguards\Wiring;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// Additions to src/safeguards/scripts.test.ts coverage for the PHP port (the
// upstream cases live in InspectChecksTest): direct CI invocation without a
// composer script, and add-on package notes. Also the `@name` references of a
// composer script and the reach chain a note shows.

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-scripts-');
    $this->results = fn(): array => F::results($this->repo);
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('CI invoking a check directly', function () {
    test('wires the check without a composer.json, located at the CI line', function () {
        F::put($this->repo, '.gitlab-ci.yml', "test:\n  script:\n    - vendor/bin/phpunit\n");
        $result = ($this->results)()['test-script'];
        expect($result['evidence'])->toBe('structurally-wired')
            ->and($result['locations'])->toBe([[
                'path' => '.gitlab-ci.yml',
                'range' => ['start' => ['line' => 3], 'end' => ['line' => 3]],
            ]])
            ->and($result['notes'])->toBe('CI invokes the check command directly; no composer script names it');
    });

    test('wires the check when composer.json has no matching script, at every CI line', function () {
        F::put($this->repo, 'composer.json', F::manifest(['build' => 'echo build']));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/phpcs', 'composer build', 'vendor/bin/pint --test']));
        $result = ($this->results)()['lint-script'];
        expect($result['evidence'])->toBe('structurally-wired')
            ->and(array_column(array_column($result['locations'], 'range'), 'start'))->toBe([['line' => 7], ['line' => 9]]);
    });

    test('collects the lines of every CI file', function () {
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/phpstan analyse']));
        F::put($this->repo, '.travis.yml', "script:\n- vendor/bin/psalm\n");
        $result = ($this->results)()['typecheck-script'];
        expect(array_column($result['locations'], 'path'))->toBe(['.github/workflows/ci.yml', '.travis.yml']);
    });

    test('still reports an unparseable manifest as unknown first', function () {
        F::put($this->repo, 'composer.json', '{ nope');
        F::put($this->repo, '.travis.yml', "script: vendor/bin/phpunit\n");
        $result = ($this->results)()['test-script'];
        expect($result['evidence'])->toBe('unknown')
            ->and($result['locations'])->toBe([['path' => 'composer.json']]);
    });

    test('stays absent without a check in CI, with the dependency note only when a manifest exists', function () {
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['echo hello']));
        expect(($this->results)()['test-script'])->toBe(['id' => 'test-script', 'evidence' => 'absent', 'locations' => []]);
        F::put($this->repo, 'composer.json', F::manifest(['build' => 'echo build']));
        expect(($this->results)()['test-script']['notes'])->toBe('dependency or tool-config presence alone is not evidence');
    });

    test('a task runner (phing) that CI reaches through a script is not a check and is named as unverified', function () {
        F::put($this->repo, 'composer.json', F::manifest(['check' => 'vendor/bin/phing test', 'lint' => 'phpcs']));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer check']));
        $result = ($this->results)()['lint-script'];
        expect($result['evidence'])->toBe('configured')
            ->and($result['notes'])->toContain('CI reaches executable runner(s) check; runner behavior is unverified');
    });
});

describe('add-on package notes', function () {
    test('name each add-on and say dependency presence is not evidence, even when absent', function () {
        F::put($this->repo, 'composer.json', F::requireDev([
            'larastan/larastan' => '^3', 'tomasvotruba/bladestan' => '^0.7', 'shipmonk/dead-code-detector' => '^0.9',
            'phpcompatibility/php-compatibility' => '^9',
        ]));
        $typecheck = ($this->results)()['typecheck-script'];
        expect($typecheck['evidence'])->toBe('absent')
            ->and($typecheck['notes'])->toBe(implode('; ', [
                'dependency or tool-config presence alone is not evidence',
                'Larastan (larastan/larastan) is declared in composer.json; dependency presence alone is not evidence',
                'Bladestan (tomasvotruba/bladestan) is declared in composer.json; dependency presence alone is not evidence',
                'Dead Code Detector (shipmonk/dead-code-detector) is declared in composer.json; dependency presence alone is not evidence',
            ]));
        $lint = ($this->results)()['lint-script'];
        expect($lint['evidence'])->toBe('absent')
            ->and($lint['notes'])->toContain('PHPCompatibility (phpcompatibility/php-compatibility) is declared in composer.json');
        expect(($this->results)()['test-script']['notes'])->toBe('dependency or tool-config presence alone is not evidence');
    });

    test('accept the legacy Larastan name once, and never twice when both are declared', function () {
        F::put($this->repo, 'composer.json', F::requireDev(['nunomaduro/larastan' => '^2']));
        expect(($this->results)()['typecheck-script']['notes'])->toContain('Larastan (nunomaduro/larastan)');
        F::put($this->repo, 'composer.json', F::requireDev(['larastan/larastan' => '^3', 'nunomaduro/larastan' => '^2']));
        expect(substr_count(($this->results)()['typecheck-script']['notes'], 'Larastan ('))->toBe(1);
    });

    test('never change the level of a configured or wired check', function () {
        F::put($this->repo, 'composer.json', json_encode([
            'require-dev' => ['larastan/larastan' => '^3'],
            'scripts' => ['stan' => 'vendor/bin/phpstan analyse'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $configured = ($this->results)()['typecheck-script'];
        expect($configured['evidence'])->toBe('configured')
            ->and($configured['notes'])->toContain('Larastan (larastan/larastan)');
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer stan']));
        $wired = ($this->results)()['typecheck-script'];
        expect($wired['evidence'])->toBe('structurally-wired')
            ->and($wired['notes'])->toContain('Larastan (larastan/larastan)');
    });
});

describe('@name references', function () {
    // `@php` and `@composer` are Composer's own prefixes (the PHP binary, Composer itself); a name that only starts like one is a script.
    test('a script named php-cs is referenced by @php-cs and wired from CI', function () {
        expect(Shell::extractRunReferences('@php-cs'))->toBe(['php-cs'])
            ->and(Shell::extractRunReferences('@php-cs --dry-run'))->toBe(['php-cs'])
            ->and(Shell::extractRunReferences('@composer-x'))->toBe(['composer-x'])
            ->and(Shell::extractRunReferences('@php vendor/bin/phpunit'))->toBe([])
            ->and(Shell::extractRunReferences('@php'))->toBe([])
            ->and(Shell::extractRunReferences('@composer install'))->toBe([]);
        F::put($this->repo, 'composer.json', F::manifest(['lint' => ['@php-cs'], 'php-cs' => 'vendor/bin/php-cs-fixer fix --dry-run']));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer lint']));
        expect(($this->results)()['lint-script']['evidence'])->toBe('structurally-wired');
    });
});

describe('the reach chain of a note', function () {
    test('keeps the last links of a long chain and counts the rest', function () {
        expect(Wiring::describeReach('lint', ['workflow' => 'ci.yml', 'chain' => ['ci', 'check'], 'depth' => 2]))->toBe('ci.yml: ci → check → lint')
            ->and(Wiring::describeReach('s9', ['workflow' => 'ci.yml', 'chain' => ['s5', 's6', 's7', 's8'], 'depth' => 9]))->toBe('ci.yml: … 5 more → s5 → s6 → s7 → s8 → s9')
            ->and(Wiring::describeReach('x', ['workflow' => 'ci.yml', 'chain' => []]))->toBe('ci.yml: x');
    });
});
