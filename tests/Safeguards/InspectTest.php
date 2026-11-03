<?php

declare(strict_types=1);

use Trellis\Audit\Audit;
use Trellis\Contract\Finding;
use Trellis\Contract\Safeguard;
use Trellis\Safeguards\Inspect;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// The shape of the safeguard panel, the six PHP ids beside the upstream ones, and the agent-hooks result.
// Port of src/safeguards/inspect.test.ts — package.json/bun fixtures rewritten
// as composer.json/PHP fixtures. Its pre-commit-hook describe is ported in HooksTest.php; the PHP
// panel extension has no upstream test.

/** Fills `$repo` so that it exercises every PHP id and every CI provider beside GitHub. */
function populatePanelRepository(string $repo): void
{
    F::put($repo, 'composer.json', F::manifest(['arch' => 'deptrac analyse', 'bench' => 'phpbench run', 'lint' => 'phpcs'], [
        'require-dev' => ['roave/security-advisories' => 'dev-latest', 'larastan/larastan' => '^3'],
    ]));
    F::put($repo, 'deptrac.yaml', "deptrac:\n  paths: [src]\n");
    F::put($repo, 'rector.php', "<?php\nreturn [];\n");
    F::put($repo, '.codeclimate.yml', "version: '2'\n");
    F::put($repo, '.blackfire.yaml', "scenarios: [unclosed\n");
    F::put($repo, '.github/workflows/ci.yml', F::workflow(['composer arch', 'composer audit', 'vendor/bin/phpunit'], ['zaproxy/action-baseline@v0.15.0']));
    F::put($repo, '.gitlab-ci.yml', "include: x.yml\nlint:\n  script:\n    - composer lint\n");
    F::put($repo, '.circleci/config.yml', "jobs:\n  build:\n    steps:\n      - run: composer bench\n");
    F::put($repo, '.travis.yml', "script:\n- composer validate --strict\n");
    F::put($repo, '.semaphore/semaphore.yml', "blocks:\n  - task:\n      jobs:\n        - commands: [composer test]\n");
    F::put($repo, 'Jenkinsfile', "node {\n}\n");
}

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-');
    $this->result = fn(string $id): array => F::result($this->repo, $id);
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('inspectSafeguards panel shape', function () {
    test('lists the eight upstream ids first and the six PHP ids after them', function () {
        expect(Inspect::SAFEGUARD_IDS)->toBe([
            'pre-commit-hook', 'agent-hooks', 'lint-script', 'typecheck-script', 'test-script', 'coverage-budget',
            'file-size-budget', 'duplication-budget',
            'ci-pipeline', 'architecture-check', 'dependency-check', 'security-check', 'code-quality-check',
            'performance-check',
        ]);
    });

    test('an empty repo reports every safeguard absent with no findings', function () {
        $inspection = Inspect::inspectSafeguards($this->repo);
        expect(array_column($inspection['results'], 'id'))->toBe(Inspect::SAFEGUARD_IDS)
            ->and($inspection['results'])->toHaveCount(14);
        foreach ($inspection['results'] as $result) {
            expect($result)->toBe(['id' => $result['id'], 'evidence' => 'absent', 'locations' => []]);
        }
        expect($inspection['findings'])->toBe([]);
    });

    test('every result and finding validates against the §6 contracts', function () {
        F::put($this->repo, 'composer.json', F::manifest([
            'lint' => 'phpcs',
            'post-install-cmd' => 'git config core.hooksPath .githooks',
            'check:size' => 'php scripts/missing.php',
        ]));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer lint']));
        F::put($this->repo, '.husky/pre-commit', "#!/bin/sh\ncomposer lint\n");
        F::put($this->repo, '.claude/settings.json', json_encode(['hooks' => ['PreToolUse' => [
            ['matcher' => 'Bash', 'hooks' => [['type' => 'command', 'command' => 'bash scripts/hooks/gone.sh']]],
        ]]]));
        $inspection = Inspect::inspectSafeguards($this->repo);
        expect($inspection['findings'])->not->toBe([]);
        foreach ($inspection['results'] as $result) {
            expect(fn() => Safeguard::safeguardResult()->parse($result))->not->toThrow(Throwable::class);
        }
        foreach ($inspection['findings'] as $finding) {
            expect(fn() => Finding::finding()->parse($finding))->not->toThrow(Throwable::class);
        }
    });

    test('results carry upstream key order and omit empty notes', function () {
        F::put($this->repo, 'composer.json', F::manifest(['lint' => 'phpcs']));
        $results = F::results($this->repo);
        expect(array_keys($results['lint-script']))->toBe(['id', 'evidence', 'locations', 'notes'])
            ->and(array_keys($results['agent-hooks']))->toBe(['id', 'evidence', 'locations']);
    });

    test('inspection is deterministic across runs', function () {
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'pest', 'lint' => 'phpcs']));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer lint', 'vendor/bin/pest']));
        expect(Inspect::inspectSafeguards($this->repo))->toBe(Inspect::inspectSafeguards($this->repo));
        populatePanelRepository($this->repo);
        expect(Inspect::inspectSafeguards($this->repo))->toBe(Inspect::inspectSafeguards($this->repo));
    });

    test('agent instructions and os-eco state dirs grant no safeguard evidence', function () {
        F::put($this->repo, 'AGENTS.md', "# agent instructions\n");
        F::put($this->repo, 'CLAUDE.md', "# claude\n");
        F::put($this->repo, '.seeds/issues.jsonl', "{}\n");
        F::put($this->repo, '.mulch/expertise/domain.jsonl', "{}\n");
        $inspection = Inspect::inspectSafeguards($this->repo);
        foreach ($inspection['results'] as $result) {
            expect($result['evidence'])->toBe('absent');
        }
        expect($inspection['findings'])->toBe([]);
    });

    test('reads malformed CI and tool configs without throwing', function () {
        F::put($this->repo, '.gitlab-ci.yml', "\0\0: [[[\n");
        F::put($this->repo, '.circleci/config.yml', '');
        F::put($this->repo, '.travis.yml', "script: \"unterminated\n");
        F::put($this->repo, '.semaphore/semaphore.yml', "pipeline_file: [\n");
        F::put($this->repo, 'Jenkinsfile', "pipeline { sh '''never closed\n");
        F::put($this->repo, 'deptrac.yaml', "\xff\xfe");
        F::put($this->repo, 'phpbench.json', '[]');
        expect(Inspect::inspectSafeguards($this->repo)['results'])->toHaveCount(14);
    });
});

describe('PHP panel extension', function () {
    test('every PHP id finds evidence that validates against the §6 contract', function () {
        populatePanelRepository($this->repo);
        $results = F::results($this->repo);
        foreach (array_slice(Inspect::SAFEGUARD_IDS, 8) as $id) {
            expect($results[$id]['evidence'])->not->toBe('absent')
                ->and(fn() => Safeguard::safeguardResult()->parse($results[$id]))->not->toThrow(Throwable::class);
        }
        expect($results['ci-pipeline']['evidence'])->toBe('structurally-wired')
            ->and($results['architecture-check']['evidence'])->toBe('structurally-wired')
            ->and($results['security-check']['evidence'])->toBe('structurally-wired')
            ->and($results['code-quality-check']['evidence'])->toBe('configured')
            ->and($results['performance-check']['evidence'])->toBe('structurally-wired');
    });

    test('grants no score input: the report score and metrics ignore every safeguard surface', function () {
        F::put($this->repo, 'src/Demo.php', "<?php\n\ndeclare(strict_types=1);\n\nfinal class Demo\n{\n    public function run(int \$n): int\n    {\n        return \$n > 1 ? \$n : 1;\n    }\n}\n");
        F::put($this->repo, 'composer.json', '{}');
        $now = new DateTimeImmutable('2026-01-01T00:00:00.000Z');
        $bare = Audit::auditWorkspace($this->repo, ['now' => $now]);
        populatePanelRepository($this->repo);
        unlink($this->repo . '/rector.php'); // a PHP config is measured as source like any other PHP file
        $full = Audit::auditWorkspace($this->repo, ['now' => $now]);
        expect($full['score'])->toBe($bare['score'])
            ->and($full['metrics'])->toBe($bare['metrics']);
        expect(array_column($full['safeguards'], 'evidence'))->not->toBe(array_column($bare['safeguards'], 'evidence'));
        $kinds = array_column(Inspect::inspectSafeguards($this->repo)['findings'], 'kind');
        expect(array_diff($kinds, ['safeguard.broken-reference']))->toBe([]);
    });
});

describe('agent-hooks', function () {
    beforeEach(function () {
        $this->settings = static fn(array $hooks): string => json_encode(
            ['hooks' => $hooks],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        );
    });

    test('settings without a hooks map is absent', function () {
        F::put($this->repo, '.claude/settings.json', json_encode(['permissions' => new stdClass()]));
        expect(($this->result)('agent-hooks')['evidence'])->toBe('absent');
    });

    test('an unparseable settings file is unknown', function () {
        F::put($this->repo, '.claude/settings.json', '{ nope');
        expect(($this->result)('agent-hooks')['evidence'])->toBe('unknown');
    });

    test('a hook referencing a committed script is structurally-wired', function () {
        F::put($this->repo, '.claude/settings.json', ($this->settings)([
            'PreToolUse' => [['matcher' => 'Bash', 'hooks' => [['type' => 'command', 'command' => 'bash scripts/hooks/check.sh']]]],
        ]));
        F::put($this->repo, 'scripts/hooks/check.sh', "#!/bin/sh\n");
        expect(($this->result)('agent-hooks')['evidence'])->toBe('structurally-wired');
    });

    test('a hook referencing a missing script is configured with a located finding', function () {
        F::put($this->repo, '.claude/settings.json', ($this->settings)([
            'PostToolUse' => [['matcher' => 'Edit', 'hooks' => [['type' => 'command', 'command' => 'php scripts/hooks/lint.php']]]],
        ]));
        $inspection = Inspect::inspectSafeguards($this->repo);
        expect(F::byId($inspection['results'])['agent-hooks']['evidence'])->toBe('configured');
        $finding = array_values(array_filter(
            $inspection['findings'],
            static fn(array $f): bool => $f['path'] === '.claude/settings.json',
        ))[0] ?? null;
        expect($finding['kind'])->toBe('safeguard.broken-reference')
            ->and($finding['summary'])->toContain('scripts/hooks/lint.php')
            // the "command" line of the pretty-printed settings file
            ->and($finding['range']['start']['line'])->toBe(9);
    });

    test('pure inline shell hooks are unknown — explicitly unverified', function () {
        F::put($this->repo, '.claude/settings.json', ($this->settings)([
            'PreToolUse' => [['matcher' => 'Bash', 'hooks' => [['type' => 'command', 'command' => 'jq -r .tool_input.command']]]],
        ]));
        $result = ($this->result)('agent-hooks');
        expect($result['evidence'])->toBe('unknown')
            ->and($result['notes'])->toContain('unverified');
    });

    test('a hook that only calls an installed vendor tool is unverified', function () {
        F::put($this->repo, '.claude/settings.json', ($this->settings)([
            'PostToolUse' => [['matcher' => 'Edit', 'hooks' => [['type' => 'command', 'command' => 'vendor/bin/php-cs-fixer fix']]]],
        ]));
        $inspection = Inspect::inspectSafeguards($this->repo);
        expect(F::byId($inspection['results'])['agent-hooks']['evidence'])->toBe('unknown')
            ->and($inspection['findings'])->toBe([]);
    });

    test('a hook command needing JSON escapes still locates a finding at line 1', function () {
        F::put($this->repo, '.claude/settings.json', ($this->settings)([
            'PreToolUse' => [[
                'matcher' => 'Bash',
                'hooks' => [['type' => 'command', 'command' => 'echo "start" && bash scripts/hooks/missing.sh']],
            ]],
        ]));
        $inspection = Inspect::inspectSafeguards($this->repo);
        $finding = array_values(array_filter(
            $inspection['findings'],
            static fn(array $f): bool => $f['path'] === '.claude/settings.json',
        ))[0] ?? null;
        expect($finding['summary'])->toContain('scripts/hooks/missing.sh')
            ->and($finding['range']['start']['line'])->toBe(1);
    });

    test('mixed verified and inline hooks are wired with an unverified note', function () {
        F::put($this->repo, '.claude/settings.json', ($this->settings)([
            'PreToolUse' => [
                ['matcher' => 'Bash', 'hooks' => [['type' => 'command', 'command' => 'bash scripts/hooks/check.sh']]],
                ['matcher' => 'Edit', 'hooks' => [['type' => 'command', 'command' => 'echo done | cat']]],
            ],
        ]));
        F::put($this->repo, 'scripts/hooks/check.sh', "#!/bin/sh\n");
        $result = ($this->result)('agent-hooks');
        expect($result['evidence'])->toBe('structurally-wired')
            ->and($result['notes'])->toContain('arbitrary shell');
    });
});
