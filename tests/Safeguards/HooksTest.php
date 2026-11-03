<?php

declare(strict_types=1);

use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\Hooks;
use Trellis\Safeguards\Inspect;
use Trellis\Safeguards\Shell;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// The pre-commit-hook result, end to end through Inspect::inspectSafeguards. Its first describe:
// Port of src/safeguards/inspect.test.ts — package.json/bun fixtures rewritten
// as composer.json/PHP fixtures (husky keeps its companion package.json), plus
// the PHP hook surfaces (CaptainHook, GrumPHP, composer-git-hooks).
// The describes after it have no upstream test.

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-');
    $this->result = fn(string $id): array => F::result($this->repo, $id);
    ConfigText::resetBudget();
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('pre-commit-hook', function () {
    // Every repository here has a Git directory: what lives under `.git/hooks` is local, uncommitted state and grants nothing.
    beforeEach(function () {
        F::gitLayout($this->repo);
    });

    test('core.hooksPath wiring with a committed hook is structurally-wired', function () {
        F::put($this->repo, 'composer.json', F::manifest(['post-install-cmd' => 'git config core.hooksPath scripts/hooks']));
        F::put($this->repo, 'scripts/hooks/pre-commit', "#!/bin/sh\n");
        $inspection = Inspect::inspectSafeguards($this->repo);
        $result = F::byId($inspection['results'])['pre-commit-hook'];
        expect($result['evidence'])->toBe('structurally-wired')
            ->and(array_column($result['locations'], 'path'))->toBe(['composer.json', 'scripts/hooks/pre-commit'])
            // the hooksPath *directory* reference is a valid target — no broken reference
            ->and($inspection['findings'])->toBe([]);
    });

    test('core.hooksPath wiring without the hook file is a located broken reference', function () {
        F::put($this->repo, 'composer.json', F::manifest(['post-install-cmd' => 'git config core.hooksPath scripts/hooks']));
        $inspection = Inspect::inspectSafeguards($this->repo);
        expect(F::byId($inspection['results'])['pre-commit-hook']['evidence'])->toBe('configured');
        $finding = array_values(array_filter(
            $inspection['findings'],
            static fn(array $f): bool => str_contains($f['summary'], 'pre-commit'),
        ))[0] ?? null;
        expect($finding['kind'])->toBe('safeguard.broken-reference')
            ->and($finding['path'])->toBe('composer.json')
            ->and($finding['range']['start']['line'])->toBeGreaterThan(1);
    });

    test('a quoted core.hooksPath is read as its literal path', function () {
        F::put($this->repo, 'composer.json', F::manifest(['post-install-cmd' => 'git config core.hooksPath ".githooks/"']));
        F::put($this->repo, '.githooks/pre-commit', "#!/bin/sh\n");
        expect(($this->result)('pre-commit-hook')['evidence'])->toBe('structurally-wired');
    });

    test('a non-literal or out-of-repo core.hooksPath is unknown, never guessed', function () {
        F::put($this->repo, 'composer.json', F::manifest(['post-install-cmd' => 'git config core.hooksPath $HOOKS_DIR']));
        $inspection = Inspect::inspectSafeguards($this->repo);
        $result = F::byId($inspection['results'])['pre-commit-hook'];
        expect($result['evidence'])->toBe('unknown')
            ->and($result['notes'])->toContain('unverified')
            ->and($inspection['findings'])->toBe([]);
        F::put($this->repo, 'composer.json', F::manifest(['post-install-cmd' => 'git config core.hooksPath ../shared/hooks']));
        expect(($this->result)('pre-commit-hook')['evidence'])->toBe('unknown');
    });

    test('a hook installed only under .git/hooks grants no evidence', function () {
        F::put($this->repo, '.git/hooks/pre-commit', "#!/bin/sh\nvendor/bin/phpcs\n");
        F::put($this->repo, '.git/config', "[core]\n\thooksPath = .git/hooks\n");
        expect(($this->result)('pre-commit-hook')['evidence'])->toBe('absent');
    });

    test('husky hook with a prepare install script is structurally-wired', function () {
        F::put($this->repo, 'composer.json', F::manifest([]));
        F::put($this->repo, 'package.json', json_encode(['scripts' => ['prepare' => 'husky']]));
        F::put($this->repo, '.husky/pre-commit', "composer lint\n");
        $result = ($this->result)('pre-commit-hook');
        expect($result['evidence'])->toBe('structurally-wired')
            ->and($result['notes'])->toContain("package.json script 'prepare'");
    });

    test('husky hook installed by a composer install-event script chain is structurally-wired', function () {
        F::put($this->repo, 'composer.json', F::manifest([
            'post-install-cmd' => ['@hooks:install'],
            'hooks:install' => 'npx husky',
        ]));
        F::put($this->repo, '.husky/pre-commit', "composer lint\n");
        $result = ($this->result)('pre-commit-hook');
        expect($result['evidence'])->toBe('structurally-wired')
            ->and($result['notes'])->toContain("composer.json script 'hooks:install'");
    });

    test('husky hook without install wiring is only configured', function () {
        F::put($this->repo, 'composer.json', F::manifest(['lint' => 'phpcs', 'setup' => 'npx husky']));
        F::put($this->repo, '.husky/pre-commit', "composer lint\n");
        $result = ($this->result)('pre-commit-hook');
        expect($result['evidence'])->toBe('configured')
            ->and($result['notes'])->toContain('no husky install wiring');
    });

    test('a declarative husky key in the companion package.json is configured', function () {
        F::put($this->repo, 'composer.json', F::manifest([]));
        F::put($this->repo, 'package.json', json_encode(['husky' => ['hooks' => ['pre-commit' => 'composer lint']]]));
        $result = ($this->result)('pre-commit-hook');
        expect($result['evidence'])->toBe('configured')
            ->and($result['locations'])->toBe([['path' => 'package.json']]);
    });

    test('lefthook config is wired when a script references lefthook install', function () {
        F::put($this->repo, 'composer.json', F::manifest(['post-install-cmd' => 'vendor/bin/lefthook install']));
        F::put($this->repo, 'lefthook.yml', "pre-commit:\n  commands:\n    lint:\n      run: composer lint\n");
        $result = ($this->result)('pre-commit-hook');
        expect($result['evidence'])->toBe('structurally-wired')
            ->and(array_column($result['locations'], 'path'))->toBe(['lefthook.yml']);
    });

    test('lefthook config alone is configured', function () {
        F::put($this->repo, 'composer.json', F::manifest([]));
        F::put($this->repo, 'lefthook.yaml', "pre-commit: {}\n");
        expect(($this->result)('pre-commit-hook')['evidence'])->toBe('configured');
    });

    test('pre-commit framework config is wired via the CI action or run reference', function () {
        F::put($this->repo, 'composer.json', F::manifest([]));
        F::put($this->repo, '.pre-commit-config.yaml', "repos: []\n");
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow([], ['pre-commit/action@v3.0.1']));
        expect(($this->result)('pre-commit-hook')['evidence'])->toBe('structurally-wired');
    });

    test('lefthook config is wired when a CI step references lefthook run', function () {
        F::put($this->repo, 'composer.json', F::manifest([]));
        F::put($this->repo, 'lefthook.yml', "pre-commit: {}\n");
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['lefthook run pre-commit']));
        $result = ($this->result)('pre-commit-hook');
        expect($result['evidence'])->toBe('structurally-wired')
            ->and($result['notes'])->toContain('.github/workflows/ci.yml');
    });

    test('pre-commit framework config alone is configured', function () {
        F::put($this->repo, 'composer.json', F::manifest([]));
        F::put($this->repo, '.pre-commit-config.yml', "repos: []\n");
        expect(($this->result)('pre-commit-hook')['evidence'])->toBe('configured');
    });

    test('an unparseable YAML hook config is unknown, never guessed', function () {
        F::put($this->repo, 'composer.json', F::manifest([]));
        F::put($this->repo, '.pre-commit-config.yaml', "repos: [unclosed\n");
        expect(($this->result)('pre-commit-hook')['evidence'])->toBe('unknown');
    });

    test('executable hook configuration is unknown and unverified', function () {
        F::put($this->repo, 'composer.json', F::manifest([]));
        F::put($this->repo, 'husky.config.js', "module.exports = {};\n");
        $result = ($this->result)('pre-commit-hook');
        expect($result['evidence'])->toBe('unknown')
            ->and($result['notes'])->toContain('unverified');
    });

    test('a structurally-wired surface outranks an unknown executable config', function () {
        F::put($this->repo, 'composer.json', F::manifest([]));
        F::put($this->repo, 'package.json', json_encode(['scripts' => ['prepare' => 'husky']]));
        F::put($this->repo, '.husky/pre-commit', "composer lint\n");
        F::put($this->repo, 'husky.config.js', "module.exports = {};\n");
        $result = ($this->result)('pre-commit-hook');
        expect($result['evidence'])->toBe('structurally-wired')
            ->and($result['notes'])->toContain('unverified');
    });

    test('a CaptainHook config is configured, and wired by a captainhook install reference', function () {
        F::put($this->repo, 'composer.json', F::manifest([]));
        F::put($this->repo, 'captainhook.json', json_encode(['pre-commit' => ['enabled' => true, 'actions' => []]]));
        $alone = ($this->result)('pre-commit-hook');
        expect($alone['evidence'])->toBe('configured')
            ->and($alone['locations'])->toBe([['path' => 'captainhook.json']])
            ->and($alone['notes'])->toContain('dependency presence');
        F::put($this->repo, 'composer.json', F::manifest(['post-autoload-dump' => 'vendor/bin/captainhook install -f -s']));
        expect(($this->result)('pre-commit-hook')['evidence'])->toBe('structurally-wired');
    });

    test('an unparseable CaptainHook config is unknown', function () {
        F::put($this->repo, 'captainhook.json', '{ "pre-commit": ');
        expect(($this->result)('pre-commit-hook')['evidence'])->toBe('unknown');
    });

    test('a GrumPHP config is configured, and wired by a grumphp run reference in CI', function () {
        F::put($this->repo, 'composer.json', F::manifest([]));
        F::put($this->repo, 'grumphp.yml.dist', "grumphp:\n  tasks:\n    phpcs: ~\n    phpstan: ~\n");
        expect(($this->result)('pre-commit-hook')['evidence'])->toBe('configured');
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/grumphp run --no-interaction']));
        $result = ($this->result)('pre-commit-hook');
        expect($result['evidence'])->toBe('structurally-wired')
            ->and($result['locations'])->toBe([['path' => 'grumphp.yml.dist']]);
    });

    test('a GrumPHP config with Symfony tags still parses as declarative YAML', function () {
        F::put($this->repo, 'grumphp.yml', "grumphp:\n  git_hook_variables:\n    EXEC_GRUMPHP_COMMAND: !php/const PHP_BINARY\n");
        expect(($this->result)('pre-commit-hook')['evidence'])->toBe('configured');
    });

    test('composer-git-hooks extra.hooks is configured, and wired by cghooks add', function () {
        F::put($this->repo, 'composer.json', F::manifest([], ['extra' => ['hooks' => ['pre-commit' => ['vendor/bin/phpcs']]]]));
        $alone = ($this->result)('pre-commit-hook');
        expect($alone['evidence'])->toBe('configured')
            ->and($alone['locations'])->toBe([['path' => 'composer.json']]);
        F::put($this->repo, 'composer.json', F::manifest(
            ['post-install-cmd' => 'vendor/bin/cghooks add --ignore-lock'],
            ['extra' => ['hooks' => ['pre-commit' => ['vendor/bin/phpcs']]]],
        ));
        $wired = ($this->result)('pre-commit-hook');
        expect($wired['evidence'])->toBe('structurally-wired')
            ->and($wired['notes'])->toContain("cghooks add/update referenced from script 'post-install-cmd'");
    });

    test('several hook surfaces merge their locations under the highest level', function () {
        F::put($this->repo, 'composer.json', F::manifest(['post-install-cmd' => 'git config core.hooksPath .githooks']));
        F::put($this->repo, '.githooks/pre-commit', "#!/bin/sh\n");
        F::put($this->repo, 'grumphp.yml', "grumphp: {}\n");
        $result = ($this->result)('pre-commit-hook');
        expect($result['evidence'])->toBe('structurally-wired')
            ->and(array_column($result['locations'], 'path'))->toBe(['composer.json', '.githooks/pre-commit', 'grumphp.yml']);
    });
});

// A hook run or install counts where a command of that name runs: behind a package runner, not as a word of another command.
describe('hook runs and installs are read as commands', function () {
    test('uv run pre-commit run and pnpm lefthook run count as running hooks', function () {
        F::put($this->repo, '.pre-commit-config.yaml', "repos: []\n");
        F::put($this->repo, '.gitlab-ci.yml', "t:\n  script: uv run pre-commit run --all-files\n");
        expect(($this->result)('pre-commit-hook')['evidence'])->toBe('structurally-wired');
        F::put($this->repo, '.gitlab-ci.yml', "t:\n  script: pnpm lefthook run pre-commit\n");
        F::put($this->repo, 'lefthook.yml', "pre-commit: {}\n");
        expect(($this->result)('pre-commit-hook')['evidence'])->toBe('structurally-wired');
    });

    test('lefthook install behind npx, pnpm exec, yarn or bundle exec wires; an echo of it does not', function () {
        F::put($this->repo, 'lefthook.yml', "pre-commit: {}\n");
        foreach (['npx lefthook install', 'pnpm exec lefthook install', 'yarn lefthook install', 'bundle exec lefthook install'] as $command) {
            F::put($this->repo, 'composer.json', F::manifest(['post-install-cmd' => $command]));
            expect(($this->result)('pre-commit-hook')['evidence'])->toBe('structurally-wired', $command);
        }
        F::put($this->repo, 'composer.json', F::manifest(['post-install-cmd' => 'echo lefthook install']));
        expect(($this->result)('pre-commit-hook')['evidence'])->toBe('configured');
    });

    test('pre-commit run in CI wires the config; an echo of it does not', function () {
        F::put($this->repo, '.pre-commit-config.yaml', "repos: []\n");
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['pre-commit run --all-files']));
        expect(($this->result)('pre-commit-hook')['evidence'])->toBe('structurally-wired');
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['echo pre-commit run']));
        expect(($this->result)('pre-commit-hook')['evidence'])->toBe('configured');
    });
});

describe('a hook reference behind a mask or in a non-gating step', function () {
    // An installer has done its work when the step ends, whatever its status: a mask takes nothing from it. A runner behind one gates nothing.
    test('an installer behind a mask still installs', function (array $files, string $command) {
        TempDir::write($this->repo, $files);
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(["{$command} || true"]));
        expect(($this->result)('pre-commit-hook')['evidence'])->toBe('structurally-wired');
    })->with([
        'captainhook install' => [['captainhook.json' => "{\"pre-commit\": {\"enabled\": true, \"actions\": []}}\n"], 'vendor/bin/captainhook install -f -s'],
        'cghooks add' => [['composer.json' => F::manifest([], ['extra' => ['hooks' => ['pre-commit' => 'echo x']]])], 'vendor/bin/cghooks add'],
        'cghooks update' => [['composer.json' => F::manifest([], ['extra' => ['hooks' => ['pre-commit' => 'echo x']]])], 'vendor/bin/cghooks update'],
        'grumphp git:init' => [['grumphp.yml' => "grumphp:\n  tasks: {}\n"], 'vendor/bin/grumphp git:init'],
    ]);

    test('pre-commit/action under continue-on-error and pre-commit run || true are noted as non-gating, not denied', function () {
        F::put($this->repo, '.pre-commit-config.yaml', "repos: []\n");
        F::put($this->repo, '.github/workflows/ci.yml', F::workflowOfSteps("      - uses: pre-commit/action@v3.0.1\n        continue-on-error: true\n"));
        $hook = ($this->result)('pre-commit-hook');
        expect($hook['evidence'])->toBe('configured')
            ->and($hook['notes'])->toContain('uses pre-commit/action, but in a step that does not gate')
            ->and($hook['notes'])->not->toContain("no pre-commit/action step or 'pre-commit run' reference found");
        expect(($this->result)('ci-pipeline')['notes'])->toContain('so they do not gate');
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['pre-commit run --all-files || true']));
        $masked = ($this->result)('pre-commit-hook');
        expect($masked['evidence'])->toBe('configured')
            ->and($masked['notes'])->toContain('behind a masking `|| true`, so it does not gate');
    });

    test('grumphp run || true is noted as behind a mask, not denied', function () {
        F::put($this->repo, 'grumphp.yml', "grumphp:\n  tasks: {}\n");
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/grumphp run || true']));
        $hook = ($this->result)('pre-commit-hook');
        expect($hook['evidence'])->toBe('configured')
            ->and($hook['notes'])->toContain('grumphp git:init/run referenced from .github/workflows/ci.yml line 7, but behind a masking `|| true`')
            ->and(($this->result)('ci-pipeline')['notes'])->toContain('so they do not gate');
        expect(Hooks::runsHooks('vendor/bin/grumphp run || true'))->toBeFalse()
            ->and(Shell::underMask(static fn(): bool => Hooks::runsHooks('vendor/bin/grumphp run || true')))->toBeTrue();
    });

    test('a non-gating pre-commit/action is noted on the pre-commit config only, not on lefthook', function () {
        F::put($this->repo, 'lefthook.yml', "pre-commit: {}\n");
        F::put($this->repo, '.github/workflows/ci.yml', F::workflowOfSteps("      - uses: pre-commit/action@v3.0.1\n        continue-on-error: true\n"));
        $hook = ($this->result)('pre-commit-hook');
        expect($hook['evidence'])->toBe('configured')
            ->and($hook['notes'])->not->toContain('pre-commit/action')
            ->and($hook['notes'])->toContain('no lefthook install/run reference found');
    });
});

describe('the husky note and package.json', function () {
    test('the husky note does not blame package.json when it was read', function () {
        F::put($this->repo, '.husky/pre-commit', "#!/bin/sh\n");
        F::put($this->repo, 'package.json', json_encode(['name' => 'x']));
        $hook = ($this->result)('pre-commit-hook');
        expect($hook['evidence'])->toBe('configured')
            ->and($hook['notes'])->not->toContain('was not checked')
            ->and($hook['notes'])->not->toContain('package.json');
    });

    test('the husky note says when package.json was not read', function () {
        F::put($this->repo, '.husky/pre-commit', "#!/bin/sh\n");
        F::put($this->repo, 'package.json', '{"x":"' . str_repeat('a', ConfigText::MAX_CONFIG_BYTES) . '"}');
        $hook = ($this->result)('pre-commit-hook');
        expect($hook['evidence'])->toBe('configured')
            ->and($hook['notes'])->toContain('package.json is larger than')
            ->and($hook['notes'])->toContain("'prepare' script was not checked");
    });
});

describe('grumphp run is a hook only where CI runs it, by the status model alone', function () {
    // The credit gate is lifted: what a script wires is what the status model under the gate credits.
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('grumphp run in a composer script that CI never reaches does not wire the hook; git:init does; CI running it does', function () {
        F::put($this->repo, 'grumphp.yml', "grumphp:\n  tasks: {}\n");
        F::put($this->repo, 'composer.json', F::manifest(['check' => 'vendor/bin/grumphp run']));
        $run = ($this->result)('pre-commit-hook');
        F::put($this->repo, 'composer.json', F::manifest(['hook' => 'vendor/bin/grumphp git:init']));
        $init = ($this->result)('pre-commit-hook');
        F::put($this->repo, 'composer.json', F::manifest(['check' => 'vendor/bin/grumphp run']));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer check']));
        $reached = ($this->result)('pre-commit-hook');
        TempDir::remove($this->repo);
        $this->repo = TempDir::create('trellis-safeguards-');
        F::put($this->repo, 'grumphp.yml', "grumphp:\n  tasks: {}\n");
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/grumphp run']));
        $ci = ($this->result)('pre-commit-hook');
        expect($run['evidence'])->toBe('configured')
            ->and($init['evidence'])->toBe('structurally-wired')
            ->and($reached['evidence'])->toBe('structurally-wired')
            ->and($ci['evidence'])->toBe('structurally-wired');
    });
});
