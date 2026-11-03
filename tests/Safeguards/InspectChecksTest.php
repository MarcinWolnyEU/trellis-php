<?php

declare(strict_types=1);

use Trellis\Safeguards\Inspect;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// Port of src/safeguards/inspect-checks.test.ts — package.json/bun fixtures
// rewritten as composer.json/PHP-tool fixtures, plus the PHP budget surfaces
// (inline pest/infection minimums, Infection config) and installed-dir rules.
// With no upstream peer: a script body that runs several kinds, array scripts read one command at a time, and jscpd behind a
// package runner.

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-');
    $this->results = fn(): array => F::results($this->repo);
    $this->result = fn(string $id): array => F::result($this->repo, $id);
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('lint/typecheck/test scripts', function () {
    test('dependency presence alone is not evidence', function () {
        F::put($this->repo, 'composer.json', json_encode([
            'name' => 'demo/demo',
            'require-dev' => ['squizlabs/php_codesniffer' => '^3.10', 'pestphp/pest' => '^3.0', 'phpstan/phpstan' => '^2.0'],
            'scripts' => ['build' => 'php bin/build'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        F::put($this->repo, 'phpstan.neon', "parameters:\n  level: 8\n");
        F::put($this->repo, 'phpunit.xml', "<phpunit/>\n");
        $results = ($this->results)();
        expect($results['lint-script']['evidence'])->toBe('absent')
            ->and($results['typecheck-script']['evidence'])->toBe('absent')
            ->and($results['test-script']['evidence'])->toBe('absent')
            ->and($results['lint-script']['notes'])->toContain('presence alone is not evidence');
    });

    test('custom-named scripts are recognized through their command bodies', function () {
        F::put($this->repo, 'composer.json', F::manifest([
            'check:style' => 'vendor/bin/php-cs-fixer fix --dry-run',
            'quality:types' => 'vendor/bin/phpstan analyse',
        ]));
        $results = ($this->results)();
        expect($results['lint-script']['evidence'])->toBe('configured')
            ->and($results['typecheck-script']['evidence'])->toBe('configured');
    });

    test('a CI run step invoking the script wires it', function () {
        F::put($this->repo, 'composer.json', F::manifest(['check:lint' => 'phpcs']));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer check:lint']));
        $result = ($this->results)()['lint-script'];
        expect($result['evidence'])->toBe('structurally-wired')
            ->and($result['notes'])->toContain('.github/workflows/ci.yml')
            ->and($result['locations'][0]['range']['start']['line'])->toBeGreaterThan(1);
    });

    test('transitive script chains wire the check', function () {
        F::put($this->repo, 'composer.json', F::manifest([
            'verify' => ['@check:lint', '@test'],
            'check:lint' => 'phpcs',
            'test' => 'pest',
        ]));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer run-script verify']));
        $results = ($this->results)();
        expect($results['lint-script']['evidence'])->toBe('structurally-wired')
            ->and($results['lint-script']['notes'])->toContain('verify → check:lint')
            ->and($results['test-script']['evidence'])->toBe('structurally-wired');
    });

    test('CI invoking the check command directly wires the script', function () {
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'pest']));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/pest --coverage']));
        $result = ($this->results)()['test-script'];
        expect($result['evidence'])->toBe('structurally-wired')
            ->and($result['notes'])->toBe('CI invokes the same check command directly');
    });

    test('a check reachable only through an executable runner stays configured', function () {
        F::put($this->repo, 'composer.json', F::manifest([
            'check:all' => '@php scripts/check-all.php',
            'lint' => 'phpcs',
        ]));
        F::put($this->repo, 'scripts/check-all.php', "<?php\n");
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer check:all']));
        $result = ($this->results)()['lint-script'];
        expect($result['evidence'])->toBe('configured')
            ->and($result['notes'])->toContain('executable runner');
    });

    test('a composer PHP callback is an opaque executable runner', function () {
        F::put($this->repo, 'composer.json', F::manifest([
            'check:all' => 'App\\Tooling\\Checks::all',
            'lint' => 'phpcs',
        ]));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer run check:all']));
        $result = ($this->results)()['lint-script'];
        expect($result['evidence'])->toBe('configured')
            ->and($result['notes'])->toContain('executable runner(s) check:all');
    });

    test('an unparseable manifest makes every script safeguard unknown', function () {
        F::put($this->repo, 'composer.json', '{ broken');
        $results = ($this->results)();
        foreach (['lint-script', 'typecheck-script', 'test-script'] as $id) {
            expect($results[$id]['evidence'])->toBe('unknown')
                ->and($results[$id]['locations'])->toBe([['path' => 'composer.json']]);
        }
    });

    test('a script referencing a missing check file is a located broken reference', function () {
        F::put($this->repo, 'composer.json', F::manifest([
            'check:coverage' => 'php scripts/check-coverage.php',
            'test' => 'pest',
        ]));
        $inspection = Inspect::inspectSafeguards($this->repo);
        $finding = array_values(array_filter(
            $inspection['findings'],
            static fn(array $f): bool => str_contains($f['summary'], 'check-coverage.php'),
        ))[0] ?? null;
        expect($finding['kind'])->toBe('safeguard.broken-reference')
            ->and($finding['path'])->toBe('composer.json')
            ->and($finding['range']['start']['line'])->toBeGreaterThan(1)
            ->and($finding['facts'])->toBe(['reference' => 'scripts/check-coverage.php', 'source' => 'php scripts/check-coverage.php']);
    });

    test('vendor tools and composer package arguments are never broken references', function () {
        F::put($this->repo, 'composer.json', F::manifest([
            'test' => 'vendor/bin/phpunit',
            'stan' => 'php vendor/bin/phpstan analyse src',
            'setup' => 'composer require --dev phpstan/phpstan',
        ]));
        F::put($this->repo, 'src/App.php', "<?php\n");
        expect(Inspect::inspectSafeguards($this->repo)['findings'])->toBe([]);
    });

    test('findings are sorted by path, then line', function () {
        F::put($this->repo, 'composer.json', F::manifest([
            'b' => 'php scripts/b.php',
            'a' => 'php scripts/a.php',
        ]));
        F::put($this->repo, '.claude/settings.json', json_encode(['hooks' => ['Stop' => [
            ['hooks' => [['type' => 'command', 'command' => 'bash scripts/stop.sh']]],
        ]]]));
        $findings = Inspect::inspectSafeguards($this->repo)['findings'];
        expect(array_map(static fn(array $f): string => $f['path'] . ':' . $f['range']['start']['line'], $findings))
            ->toBe(['.claude/settings.json:1', 'composer.json:4', 'composer.json:5']);
    });
});

describe('a body that runs several kinds', function () {
    test('counts for every kind it runs, not only for the first', function () {
        F::put($this->repo, 'composer.json', F::manifest([
            'analyse' => 'phpstan analyse && phpmd src text phpmd.xml',
            'quality' => 'phpcs && infection --min-msi=80',
        ]));
        expect(($this->result)('typecheck-script')['evidence'])->toBe('configured')
            ->and(($this->result)('lint-script')['evidence'])->toBe('configured')
            ->and(($this->result)('test-script')['evidence'])->toBe('configured');
    });

    test('is wired for each kind when CI runs the body directly', function () {
        F::put($this->repo, '.gitlab-ci.yml', "t:\n  script:\n    - vendor/bin/phpstan analyse && vendor/bin/phpmd src text x\n");
        expect(($this->result)('typecheck-script')['evidence'])->toBe('structurally-wired')
            ->and(($this->result)('lint-script')['evidence'])->toBe('structurally-wired');
    });
});

describe('array scripts are evaluated one command at a time', function () {
    test('a later masked command does not mask an earlier one', function () {
        F::put($this->repo, 'composer.json', F::manifest(['test' => ['vendor/bin/phpunit', 'foo || true'], 'lint' => ['phpcs || true']]));
        expect(($this->result)('test-script')['evidence'])->toBe('configured')
            ->and(($this->result)('lint-script')['evidence'])->toBe('configured');
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer test']));
        expect(($this->result)('test-script')['evidence'])->toBe('structurally-wired');
    });

    test('a catalog tool, a budget and a hook reference are read per command too', function () {
        F::put($this->repo, 'composer.json', F::manifest([
            'arch' => ['deptrac analyse', 'echo done || true'],
            'dups' => ['vendor/bin/phpcpd src', 'echo done || true'],
        ]));
        F::put($this->repo, 'lefthook.yml', "pre-commit: {}\n");
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer arch', 'composer dups']));
        expect(($this->result)('architecture-check')['evidence'])->toBe('structurally-wired')
            ->and(($this->result)('duplication-budget')['evidence'])->toBe('structurally-wired');
    });
});

describe('budgets', function () {
    test('a coverage budget file alone is configured', function () {
        F::put($this->repo, 'composer.json', F::manifest([]));
        F::put($this->repo, 'scripts/coverage-budgets.json', "{\"functions\": 96}\n");
        expect(($this->results)()['coverage-budget']['evidence'])->toBe('configured');
    });

    test('a budget referenced by a CI-reachable check is structurally-wired', function () {
        F::put($this->repo, 'composer.json', F::manifest([
            'check:size' => 'php scripts/check-file-sizes.php --budget scripts/file-size-budgets.json',
        ]));
        F::put($this->repo, 'scripts/file-size-budgets.json', "{\"threshold\": 400}\n");
        F::put($this->repo, 'scripts/check-file-sizes.php', "<?php\n");
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer check:size']));
        expect(($this->results)()['file-size-budget']['evidence'])->toBe('structurally-wired');
    });

    test('a budget referenced by a transitively reachable check is structurally-wired', function () {
        F::put($this->repo, 'composer.json', F::manifest([
            'verify' => '@check:size',
            'check:size' => 'php scripts/check-file-sizes.php --budget scripts/file-size-budgets.json',
        ]));
        F::put($this->repo, 'scripts/file-size-budgets.json', "{\"threshold\": 400}\n");
        F::put($this->repo, 'scripts/check-file-sizes.php', "<?php\n");
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer verify']));
        expect(($this->results)()['file-size-budget']['evidence'])->toBe('structurally-wired');
    });

    test('an unparseable budget file is unknown', function () {
        F::put($this->repo, 'composer.json', F::manifest([]));
        F::put($this->repo, 'scripts/coverage-budgets.json', '{ nope');
        expect(($this->results)()['coverage-budget']['evidence'])->toBe('unknown');
    });

    // Upstream: "coverage thresholds in an executable test config are unknown"
    // (vitest.config.ts). PHP has no executable coverage-threshold config; the
    // unreadable-config peer is an Infection JSON5 config.
    test('coverage minimums in a config that cannot be read declaratively are unknown', function () {
        F::put($this->repo, 'composer.json', F::manifest(['mutation' => 'vendor/bin/infection']));
        F::put($this->repo, 'infection.json5', "{\n  // JSON5 comment\n  minMsi: 70,\n}\n");
        $result = ($this->results)()['coverage-budget'];
        expect($result['evidence'])->toBe('unknown')
            ->and($result['notes'])->toContain('unverified');
    });

    test('an Infection config minimum is configured, and wired when CI reaches infection', function () {
        F::put($this->repo, 'composer.json', F::manifest(['mutation' => 'vendor/bin/infection --threads=max']));
        F::put($this->repo, 'infection.json.dist', json_encode(['source' => ['directories' => ['src']], 'minMsi' => 70]));
        $alone = ($this->results)()['coverage-budget'];
        expect($alone['evidence'])->toBe('configured')
            ->and($alone['locations'])->toBe([['path' => 'infection.json.dist']]);
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer mutation']));
        expect(($this->results)()['coverage-budget']['evidence'])->toBe('structurally-wired');
    });

    test('an Infection config without a minimum is not a budget', function () {
        F::put($this->repo, 'infection.json5', json_encode(['source' => ['directories' => ['src']]]));
        expect(($this->results)()['coverage-budget']['evidence'])->toBe('absent');
    });

    test('an inline pest coverage minimum is located at its script and wired through CI', function () {
        F::put($this->repo, 'composer.json', F::manifest(['test:coverage' => 'XDEBUG_MODE=coverage pest --coverage --min=90']));
        $alone = ($this->results)()['coverage-budget'];
        expect($alone['evidence'])->toBe('configured')
            ->and($alone['locations'][0]['path'])->toBe('composer.json')
            ->and($alone['locations'][0]['range']['start']['line'])->toBeGreaterThan(1);
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer test:coverage']));
        expect(($this->results)()['coverage-budget']['evidence'])->toBe('structurally-wired');
    });

    test('an inline coverage minimum on a CI step is wired at the workflow line', function () {
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/infection --min-msi=80']));
        $result = ($this->results)()['coverage-budget'];
        expect($result['evidence'])->toBe('structurally-wired')
            ->and($result['locations'])->toBe([[
                'path' => '.github/workflows/ci.yml',
                'range' => ['start' => ['line' => 7], 'end' => ['line' => 7]],
            ]]);
    });

    test('phpunit coverage reporting settings are not a coverage budget', function () {
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'phpunit --coverage-clover build/clover.xml']));
        F::put($this->repo, 'phpunit.xml.dist', "<phpunit><coverage><report><html outputDirectory=\"build\" lowUpperBound=\"50\" highLowerBound=\"90\"/></report></coverage></phpunit>\n");
        expect(($this->results)()['coverage-budget']['evidence'])->toBe('absent');
    });

    test('a duplication budget is wired through the jscpd check convention', function () {
        F::put($this->repo, 'composer.json', F::manifest(['check:dups' => 'npx jscpd src']));
        F::put($this->repo, '.jscpd.json', "{\"threshold\": 2, \"format\": [\"php\"]}\n");
        F::put($this->repo, 'src/App.php', "<?php\n");
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer check:dups']));
        expect(($this->results)()['duplication-budget']['evidence'])->toBe('structurally-wired');
    });

    // The command is read, not searched for the word: installing jscpd, or an npm script of that name, runs no duplication check.
    test('a jscpd budget is wired behind npx, pnpm dlx, bunx or node_modules/.bin; npm install -g jscpd and npm run jscpd do not wire it', function () {
        F::put($this->repo, '.jscpd.json', "{\"threshold\": 2}\n");
        foreach (['npx jscpd src', 'pnpm dlx jscpd src', 'bunx jscpd src', 'node_modules/.bin/jscpd src', 'npx jscpd@3 src'] as $command) {
            F::put($this->repo, '.github/workflows/ci.yml', F::workflow([$command]));
            expect(($this->result)('duplication-budget')['evidence'])->toBe('structurally-wired', $command);
        }
        foreach (['npm install -g jscpd', 'npm run jscpd'] as $command) {
            F::put($this->repo, '.github/workflows/ci.yml', F::workflow([$command]));
            expect(($this->result)('duplication-budget')['evidence'])->toBe('configured', $command);
        }
    });

    test('a declarative jscpd key in the companion package.json is a configured budget surface', function () {
        F::put($this->repo, 'composer.json', F::manifest([]));
        F::put($this->repo, 'package.json', json_encode(['jscpd' => ['threshold' => 2]]));
        $result = ($this->results)()['duplication-budget'];
        expect($result['evidence'])->toBe('configured')
            ->and($result['locations'])->toBe([['path' => 'package.json']]);
    });
});
