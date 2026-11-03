<?php

declare(strict_types=1);

use Trellis\Safeguards\CiConfigs;
use Trellis\Safeguards\CiLimitError;
use Trellis\Safeguards\Context;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// No upstream test: CiConfigs has no upstream file. Covers the non-GitHub CI
// providers end to end: parsing, issues, externals, Semaphore file following,
// and wiring through the unchanged lint/test inspectors, a byte order mark included.

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-');
    $this->load = fn(): array => CiConfigs::load($this->repo, Context::loadWorkflows($this->repo));
    $this->result = fn(string $id): array => F::result($this->repo, $id);
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('load', function () {
    test('returns nothing for a repo without CI files', function () {
        expect(($this->load)())->toBe([]);
    });

    test('lists GitHub workflows first as GitHub Actions without an issue', function () {
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer test']));
        F::put($this->repo, '.gitlab-ci.yml', "test:\n  script: composer test\n");
        $entries = ($this->load)();
        expect(array_column($entries, 'provider'))->toBe(['GitHub Actions', 'GitLab CI'])
            ->and($entries[0])->not->toHaveKey('issue')
            ->and($entries[0]['externals'])->toBe([])
            ->and(array_keys($entries[1]))->toBe(['path', 'provider', 'commands', 'uses', 'externals']);
    });

    test('reads the gating GitLab CI command keys, not after_script or variables, merges a local include and records a remote one', function () {
        // a local include is read and merged; a remote one is recorded and costs the credit of the file
        F::put($this->repo, 'other.yml', "variables:\n  A: \"1\"\n");
        F::put($this->repo, '.gitlab-ci.yml', implode("\n", [
            'include:',
            '  - local: other.yml',
            'default:',
            '  before_script:',
            '    - composer install',
            'test:',
            '  script:',
            '    - composer test',
            '  after_script: [echo done]',
            '  variables:',
            '    script: a-key-named-script-anywhere',
        ]));
        $entry = ($this->load)()[0];
        expect(array_column($entry['commands'], 'text'))
            ->toBe(['composer install', 'composer install', 'composer test'])
            ->and($entry['externals'])->toBe([])
            ->and($entry['uses'])->toBe([]);
        F::put($this->repo, '.gitlab-ci.yml', "include:\n  - remote: https://example.com/ci.yml\ntest:\n  script: composer test\n");
        $entry = ($this->load)()[0];
        expect($entry['commands'])->toBe([])
            ->and(array_column($entry['nonGating'] ?? [], 'text'))->toBe(['composer test'])
            ->and($entry['externals'])->toBe(['include:']);
    });

    test('reads CircleCI run and command and records orbs and setup externals', function () {
        F::put($this->repo, '.circleci/config.yml', implode("\n", [
            'version: 2.1',
            'setup: true',
            'orbs:',
            '  php: circleci/php@1',
            'jobs:',
            '  build:',
            '    steps:',
            '      - run: composer lint',
            '      - run:',
            '          name: Tests',
            '          command: |',
            '            composer test',
            '            composer audit',
        ]));
        $entry = ($this->load)()[0];
        expect($entry['provider'])->toBe('CircleCI')
            ->and($entry['commands'])->toBe([
                ['text' => 'composer lint', 'line' => 8],
                ['text' => 'composer test', 'line' => 12],
                ['text' => 'composer audit', 'line' => 13],
            ])
            ->and($entry['externals'])->toBe(['orbs:', 'setup: true']);
    });

    test('reads only .circleci/config.yml for CircleCI', function () {
        F::put($this->repo, '.circleci/other.yml', "jobs:\n  build:\n    steps:\n      - run: composer test\n");
        expect(($this->load)())->toBe([]);
    });

    test('reads no Travis CI phase as gating under an import:, which it records as an external', function () {
        F::put($this->repo, '.travis.yml', implode("\n", [
            'import: shared.yml',
            'before_install: composer self-update',
            'install:',
            '- composer install',
            'script:',
            '- vendor/bin/phpunit',
            'after_success: [echo ok]',
            'jobs:',
            '  include:',
            '    - script: composer lint',
        ]));
        $entry = ($this->load)()[0];
        // an import: is a file that is not read; it may change any phase, so the file's commands do not gate
        expect(array_column($entry['commands'], 'text'))->toBe([])
            ->and(array_column($entry['nonGating'] ?? [], 'text'))->toBe(['composer lint', 'composer self-update', 'composer install', 'vendor/bin/phpunit', 'echo ok'])
            ->and($entry['externals'])->toBe(['import:']);
    });

    test('reads Semaphore commands and the commands_file external', function () {
        F::put($this->repo, '.semaphore/semaphore.yml', implode("\n", [
            'version: v1.0',
            'blocks:',
            '  - name: Test',
            '    task:',
            '      jobs:',
            '        - name: unit',
            '          commands:',
            '            - checkout',
            '            - vendor/bin/phpunit',
            '        - name: file',
            '          commands_file: run.sh',
            // Semaphore refuses a pipeline without `agent:`, and then no command of it gates
            'agent: {machine: {type: e1-standard-2}}',
        ]));
        $entry = ($this->load)()[0];
        expect($entry['provider'])->toBe('Semaphore')
            ->and(array_column($entry['commands'], 'text'))->toBe(['checkout', 'vendor/bin/phpunit'])
            ->and($entry['externals'])->toBe(['commands_file:']);
    });

    test('follows literal pipeline_file values from .semaphore, cycle-safe', function () {
        F::put($this->repo, '.semaphore/semaphore.yml', implode("\n", [
            'promotions:',
            '  - name: deploy',
            '    pipeline_file: deploy.yml',
            '    auto_promote:',
            '      when: true',
            '  - name: self',
            '    pipeline_file: semaphore.yml',
            '    auto_promote: {when: true}',
            '  - name: nested',
            '    pipeline_file: "sub/./more.yml"',
            '    auto_promote: {when: true}',
            // files Semaphore accepts have `version`, `agent` and `blocks`, and a name for each promotion; a refused file promotes nothing
            'version: v1.0',
            'agent: {machine: {type: e1-standard-2}}',
            'blocks: [{task: {jobs: [{commands: [echo]}]}}]',
        ]));
        F::put($this->repo, '.semaphore/deploy.yml', "promotions:\n  - name: back\n    pipeline_file: semaphore.yml\n    auto_promote: {when: true}\n  - name: more\n    pipeline_file: sub/more.yml\n    auto_promote_on: [{result: passed}]\n"
            . "blocks:\n  - task:\n      jobs:\n        - commands:\n            - composer audit\nversion: v1.0\nagent: {machine: {type: e1-standard-2}}\n");
        F::put($this->repo, '.semaphore/sub/more.yml', "blocks:\n  - task:\n      jobs:\n        - commands: [composer lint]\nversion: v1.0\nagent: {machine: {type: e1-standard-2}}\n");
        F::put($this->repo, '.semaphore/unreferenced.yml', "commands: [composer test]\n");
        $entries = ($this->load)();
        expect(array_column($entries, 'path'))
            ->toBe(['.semaphore/semaphore.yml', '.semaphore/deploy.yml', '.semaphore/sub/more.yml'])
            ->and(array_column($entries[1]['commands'], 'text'))->toBe(['composer audit'])
            ->and(array_column($entries[2]['commands'], 'text'))->toBe(['composer lint']);
    });

    test('rejects absolute, parent-escaping and non-literal pipeline_file values', function () {
        F::put($this->repo, '.semaphore/semaphore.yml', implode("\n", [
            'promotions:',
            '  - {pipeline_file: /etc/passwd.yml, auto_promote: {when: true}}',
            '  - {pipeline_file: ../escape.yml, auto_promote: {when: true}}',
            '  - {pipeline_file: sub/../../escape.yml, auto_promote: {when: true}}',
            '  - {pipeline_file: C:/win.yml, auto_promote: {when: true}}',
            "  - {pipeline_file: 'back\\slash.yml', auto_promote: {when: true}}",
            '  - {pipeline_file: "${DYNAMIC}.yml", auto_promote: {when: true}}',
            '  - {pipeline_file: ok.yml, auto_promote: {when: true}}',
            '  - {pipeline_file: manual.yml}',
        ]));
        F::put($this->repo, 'escape.yml', "commands: [composer escape]\n");
        F::put($this->repo, '.semaphore/ok.yml', "commands: [composer ok]\n");
        expect(array_column(($this->load)(), 'path'))->toBe(['.semaphore/semaphore.yml', '.semaphore/ok.yml']);
    });

    test('marks unparseable YAML with an issue, no commands and no externals', function () {
        F::put($this->repo, '.gitlab-ci.yml', "include: x\ntest:\n  script: [unclosed\n  bad: : :\n");
        $entry = ($this->load)()[0];
        expect($entry['issue'])->toStartWith('not parseable YAML')
            ->and($entry['commands'])->toBe([])
            ->and($entry['externals'])->toBe([]);
    });

    test('accepts GitLab custom tags such as !reference as parseable', function () {
        // a !reference that names nothing makes GitLab refuse the file, so the job names a hidden job that is there
        F::put($this->repo, '.gitlab-ci.yml', ".setup:\n  script: [echo setup]\ntest:\n  script:\n    - !reference [.setup, script]\n    - composer test\n");
        $entry = ($this->load)()[0];
        expect($entry)->not->toHaveKey('issue')
            ->and(array_column($entry['commands'], 'text'))->toBe(['echo setup', 'composer test']);
    });

    test('reads a Declarative Jenkinsfile and flags a Scripted one', function () {
        F::put($this->repo, 'Jenkinsfile', "pipeline {\n  agent any\n  stages { stage('a') { steps {\n    sh 'composer test'\n  } } }\n}\n");
        $declarative = ($this->load)()[0];
        expect($declarative['provider'])->toBe('Jenkins')
            ->and($declarative)->not->toHaveKey('issue')
            ->and($declarative['commands'])->toBe([['text' => 'composer test', 'line' => 4]]);
        F::put($this->repo, 'Jenkinsfile', "@Library('x') _\nnode {\n  sh 'composer test'\n}\n");
        $scripted = ($this->load)()[0];
        expect($scripted['issue'])->toStartWith('scripted pipeline')
            ->and($scripted['commands'])->toBe([])
            ->and($scripted['externals'])->toBe(['@Library']);
    });
});

describe('summaries and workflows', function () {
    test('project the same entries into the two context shapes', function () {
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer test'], ['actions/checkout@v6']));
        F::put($this->repo, '.travis.yml', "import: x.yml\nscript: composer test\n");
        F::put($this->repo, 'Jenkinsfile', "node { sh 'x' }\n");
        $ctx = Context::loadSafeguardContext($this->repo);
        expect($ctx->workflows)->toHaveCount(3)
            // the commands of a Travis file with an import: are non-gating
            ->and(array_keys($ctx->workflows[1]))->toBe(['path', 'commands', 'uses', 'nonGating'])
            ->and($ctx->ciConfigs)->toBe([
                ['path' => '.github/workflows/ci.yml', 'provider' => 'GitHub Actions', 'externals' => []],
                ['path' => '.travis.yml', 'provider' => 'Travis CI', 'externals' => ['import:']],
                [
                    'path' => 'Jenkinsfile',
                    'provider' => 'Jenkins',
                    'issue' => 'scripted pipeline: arbitrary Groovy is not read',
                    'externals' => [],
                ],
            ]);
    });
});

describe('wiring through each provider', function () {
    $providers = [
        '.gitlab-ci.yml' => "lint:\n  script:\n    - composer lint\n",
        '.circleci/config.yml' => "jobs:\n  build:\n    steps:\n      - run: composer lint\n",
        '.travis.yml' => "script:\n- composer lint\n",
        // a Semaphore file needs `version` and `agent`, or Semaphore refuses it
        '.semaphore/semaphore.yml' => "blocks:\n  - task:\n      jobs:\n        - commands:\n            - composer lint\nversion: v1.0\nagent: {machine: {type: e1-standard-2}}\n",
        'Jenkinsfile' => "pipeline {\n  agent any\n  stages { stage('a') { steps {\n    sh 'composer lint'\n  } } }\n}\n",
    ];
    foreach ($providers as $file => $content) {
        test("a composer lint step in {$file} wires lint-script and the note names the file", function () use ($file, $content) {
            F::put($this->repo, 'composer.json', F::manifest(['lint' => 'vendor/bin/phpcs']));
            F::put($this->repo, $file, $content);
            $result = ($this->result)('lint-script');
            expect($result['evidence'])->toBe('structurally-wired')
                ->and($result['notes'])->toContain($file);
        });

        test("a direct phpunit step in {$file} wires test-script without a composer script", function () use ($file) {
            F::put($this->repo, $file, match ($file) {
                '.gitlab-ci.yml' => "t:\n  script: vendor/bin/phpunit\n",
                '.circleci/config.yml' => "jobs:\n  build:\n    steps:\n      - run: vendor/bin/phpunit\n",
                '.travis.yml' => "script: vendor/bin/phpunit\n",
                '.semaphore/semaphore.yml' => "blocks:\n  - task:\n      jobs:\n        - commands: [vendor/bin/phpunit]\nversion: v1.0\nagent: {machine: {type: e1-standard-2}}\n",
                default => "pipeline {\n  agent any\n  stages { stage('a') { steps {\n    sh 'vendor/bin/phpunit'\n  } } }\n}\n",
            });
            $result = ($this->result)('test-script');
            expect($result['evidence'])->toBe('structurally-wired')
                ->and($result['locations'][0]['path'])->toBe($file);
        });
    }

    test('a byte order mark at the start of a CI file is stripped by the YAML and the Jenkinsfile loaders alike', function () {
        F::put($this->repo, '.gitlab-ci.yml', "\xEF\xBB\xBFt:\n  script: vendor/bin/phpunit\n");
        F::put($this->repo, 'Jenkinsfile', "\xEF\xBB\xBFpipeline {\n  agent any\n  stages { stage('a') { steps {\n    sh 'vendor/bin/phpcs'\n  } } }\n}\n");
        expect(($this->result)('test-script')['evidence'])->toBe('structurally-wired')
            ->and(($this->result)('lint-script')['evidence'])->toBe('structurally-wired')
            ->and(($this->result)('ci-pipeline')['evidence'])->toBe('structurally-wired');
    });
});

describe('Semaphore path guard', function () {
    test('resolves literal relative targets below .semaphore and refuses every other form', function () {
        $resolve = new ReflectionMethod(CiConfigs::class, 'resolveSemaphore');
        $ok = ['deploy.yml' => '.semaphore/deploy.yml', 'sub/more.yml' => '.semaphore/sub/more.yml', './a.yml' => '.semaphore/a.yml', 'a//b.yml' => '.semaphore/a/b.yml', 'a/./b.yml' => '.semaphore/a/b.yml'];
        foreach ($ok as $target => $expected) {
            expect($resolve->invoke(null, $target))->toBe($expected, $target);
        }
        foreach (['', '.', './', '/abs.yml', '../x.yml', 'a/../../x.yml', 'a/..', 'back\slash.yml', '$VAR.yml', 'a$.yml', 'a:b.yml', 'C:/x.yml', '{a}.yml', 'a{.yml', 'a}.yml'] as $target) {
            expect($resolve->invoke(null, $target))->toBeNull($target);
        }
    });
});

describe('a reader that throws', function () {
    test('whatever a file reader throws becomes an issue of that file', function () {
        $entry = CiConfigs::guarded('.gitlab-ci.yml', 'GitLab CI', static function (): never {
            throw new TypeError('boom');
        });
        expect($entry['entry']['issue'])->toBe('could not be read: TypeError')
            ->and($entry['entry']['commands'])->toBe([])
            ->and($entry['follow'])->toBe([]);
        $ok = CiConfigs::parseYamlFile('.gitlab-ci.yml', 'GitLab CI', "t:\n  script: x\n");
        expect($ok['entry'])->not->toHaveKey('issue');
    });

    test('a Jenkinsfile reader that throws is an issue, a limit error is too large', function () {
        expect(CiConfigs::jenkinsSteps('x', static function (): never {
            throw new TypeError('bad');
        }))->toBe('could not be read: TypeError')
            ->and(CiConfigs::jenkinsSteps('x', static function (): never {
                throw new CiLimitError('over');
            }))->toBe('too large to read: over')
            ->and(CiConfigs::jenkinsSteps("pipeline {\n}\n"))->toBeArray()
            ->and(CiConfigs::jenkinsSteps("pipeline {\n}\n")['declarative'])->toBeTrue();
    });
});
