<?php

declare(strict_types=1);

use Trellis\Safeguards\ToolCatalog;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// No upstream test: a run that does not gate is `configured`, never `absent`, end to end through the
// whole inspection — masked commands, non-gating steps and phases, script references behind one,
// tools and actions that only report. Each CI file is one its service accepts: a file the CI refuses gates
// nothing for that reason first.

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-');
    $this->result = fn(string $id): array => F::result($this->repo, $id);
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('non-gating CI runs are configured, not absent', function () {
    test('an echo, a comment, || true and a continue-on-error step wire nothing: they are at most configured', function () {
        F::put($this->repo, '.github/workflows/ci.yml', implode("\n", [
            'on: push',
            'jobs:',
            '  a:',
            '    runs-on: ubuntu-latest',
            '    steps:',
            '      - run: echo "Running vendor/bin/phpunit"',
            '      - run: vendor/bin/phpcs || true',
            '      - run: vendor/bin/psalm',
            '        continue-on-error: true',
            '      - run: |',
            '          # vendor/bin/pest',
            '          git commit -m "add rector"',
        ]));
        foreach (['test-script', 'code-quality-check'] as $id) {
            expect(($this->result)($id)['evidence'])->toBe('absent');
        }
        $lint = ($this->result)('lint-script');
        $typecheck = ($this->result)('typecheck-script');
        expect($lint['evidence'])->toBe('configured')
            ->and($lint['notes'])->toContain('masking `|| true`')
            ->and($typecheck['evidence'])->toBe('configured')
            ->and($typecheck['notes'])->toContain('continue-on-error: true')
            ->and(($this->result)('ci-pipeline')['evidence'])->toBe('configured');
    });

    test('a check in a step that does not gate is configured at its line, with the reason', function (string $path, string $content, string $id, int $line, string $reason) {
        F::put($this->repo, $path, $content);
        $result = ($this->result)($id);
        expect($result['evidence'])->toBe('configured')
            ->and($result['locations'])->toBe([['path' => $path, 'range' => ['start' => ['line' => $line], 'end' => ['line' => $line]]]])
            ->and($result['notes'])->toContain($reason);
    })->with([
        'allow_failure, as in cross-solution/YAWIK' => [
            '.gitlab-ci.yml', "test:\n  allow_failure: true\n  script:\n    - ./vendor/bin/phpunit\n", 'test-script', 4,
            'runs it but it does not gate (allow_failure: lets the job fail (true, or exit_codes: with a code the check may leave with))',
        ],
        'continue-on-error' => [
            '.github/workflows/ci.yml', F::workflowOfSteps("      - run: vendor/bin/phpstan analyse\n        continue-on-error: true\n"), 'typecheck-script', 6,
            '(continue-on-error: true)',
        ],
        '|| true' => ['.github/workflows/ci.yml', F::workflow(['vendor/bin/phpstan analyse || true']), 'typecheck-script', 7, 'behind a masking `|| true`'],
    ]);

    // GitHub fails every run of a workflow without `on:` or with a job without `runs-on:`, and a job with a key that is
    // not CircleCI's is not read: nothing in such a file gates, whatever its steps say.
    test('a check in a file the CI refuses, or in a job that is not read, is configured with that reason', function (string $path, string $content, string $id, string $reason) {
        F::put($this->repo, $path, $content);
        $result = ($this->result)($id);
        expect($result['evidence'])->toBe('configured')
            ->and($result['notes'])->toContain($reason);
    })->with([
        'a GitHub workflow without on:' => [
            '.github/workflows/ci.yml', "jobs:\n  a:\n    runs-on: ubuntu-latest\n    steps:\n      - run: vendor/bin/phpstan analyse\n", 'typecheck-script',
            'runs it but it does not gate (the CI refuses the whole file: on is not what GitHub allows there)',
        ],
        'a GitHub job without runs-on:' => [
            '.github/workflows/ci.yml', "on: push\njobs:\n  t:\n    steps:\n      - run: vendor/bin/phpunit\n", 'test-script',
            'runs it but it does not gate (the CI refuses the whole file: the job t has no runs-on:, or has runs-on: or steps: beside uses:)',
        ],
        'a check action of a GitHub job without runs-on:' => [
            '.github/workflows/ci.yml', "on: push\njobs:\n  a:\n    steps:\n      - uses: php-actions/phpunit@v3\n", 'test-script',
            'php-actions/phpunit@v3 is a non-gating step',
        ],
        'a CircleCI job with a key of another CI' => [
            '.circleci/config.yml', "jobs:\n  a:\n    runs-on: ubuntu-latest\n    steps: [{run: vendor/bin/phpcs}]\nworkflows:\n  w:\n    jobs: [a]\n", 'lint-script',
            'runs it but it does not gate (the key runs-on: of the job is not one that is read)',
        ],
    ]);

    test('a Travis after_success, a GitLab after_script and a Semaphore epilogue wire nothing', function () {
        F::put($this->repo, '.travis.yml', "script: echo build\nafter_success: vendor/bin/phpunit\n");
        F::put($this->repo, '.gitlab-ci.yml', "t:\n  script: echo t\n  after_script: [vendor/bin/pest]\n");
        F::put($this->repo, '.semaphore/semaphore.yml', "version: v1.0\nagent:\n  machine:\n    type: e1-standard-2\nblocks:\n  - task:\n      jobs:\n        - commands: [echo s]\n      epilogue:\n        always:\n          commands: [vendor/bin/psalm]\n");
        $test = ($this->result)('test-script');
        expect($test['evidence'])->toBe('configured')
            ->and($test['notes'])->toContain('the after_success phase does not fail the build')
            ->and(($this->result)('typecheck-script')['evidence'])->toBe('configured')
            ->and(($this->result)('lint-script')['evidence'])->toBe('absent');
    });

    test('a composer script whose body is masked, or an array script with a masked command, is configured', function () {
        F::put($this->repo, 'composer.json', F::manifest(['lint' => 'phpcs || true', 'test' => ['echo start', 'vendor/bin/phpunit || :']]));
        $lint = ($this->result)('lint-script');
        expect($lint['evidence'])->toBe('configured')
            ->and($lint['locations'][0]['path'])->toBe('composer.json')
            ->and($lint['notes'])->toContain("script 'lint' runs it only behind a masking `|| true`")
            ->and(($this->result)('test-script')['evidence'])->toBe('configured');
    });

    test('a tool in a non-gating step is configured, with the reason and the line', function () {
        F::put($this->repo, '.gitlab-ci.yml', "arch:\n  when: manual\n  script: vendor/bin/deptrac analyse\n");
        $result = ($this->result)('architecture-check');
        expect($result['evidence'])->toBe('configured')
            ->and($result['notes'])->toContain('deptrac: .gitlab-ci.yml runs it but it does not gate (when: manual)')
            ->and($result['locations'][0]['range']['start']['line'])->toBe(3);
        F::put($this->repo, '.gitlab-ci.yml', "arch:\n  script: vendor/bin/deptrac analyse || true\n");
        expect(($this->result)('architecture-check')['evidence'])->toBe('configured');
    });

    test('a budget command behind a mask is configured', function () {
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/pest --coverage --min=80 || true']));
        expect(($this->result)('coverage-budget')['evidence'])->toBe('configured');
    });

    test('a check action under continue-on-error or in a manual workflow only configures its kind', function () {
        F::put($this->repo, '.github/workflows/ci.yml', F::workflowOfSteps("      - uses: php-actions/phpunit@v3\n        continue-on-error: true\n"));
        $result = ($this->result)('test-script');
        expect($result['evidence'])->toBe('configured')
            ->and($result['notes'])->toContain('php-actions/phpunit@v3 is a non-gating step');
        F::put($this->repo, '.github/workflows/ci.yml', F::workflowOfSteps("      - uses: php-actions/phpunit@v3\n", 'workflow_dispatch'));
        $manual = ($this->result)('test-script');
        expect($manual['evidence'])->toBe('configured')
            ->and($manual['notes'])->toContain('php-actions/phpunit@v3');
    });

    test('a check action in a step that gates counts as a direct CI invocation of its kinds, located at the workflow', function () {
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow([], ['php-actions/phpunit@v3', 'php-actions/phpcs@v1']));
        $test = ($this->result)('test-script');
        expect($test['evidence'])->toBe('structurally-wired')
            ->and($test['locations'])->toBe([['path' => '.github/workflows/ci.yml']])
            ->and(($this->result)('lint-script')['evidence'])->toBe('structurally-wired')
            ->and(($this->result)('ci-pipeline')['evidence'])->toBe('structurally-wired');
    });

    test('Jenkins catchError(SUCCESS) is configured, catchError(FAILURE) gates', function () {
        F::put($this->repo, 'Jenkinsfile', "pipeline {\n  agent any\n  stages { stage('a') { steps {\n    catchError(buildResult: 'SUCCESS') { sh 'vendor/bin/phpunit' }\n    catchError(buildResult: 'FAILURE', stageResult: 'FAILURE') { sh 'vendor/bin/phpcs' }\n  } } }\n}\n");
        expect(($this->result)('test-script')['evidence'])->toBe('configured')
            ->and(($this->result)('lint-script')['evidence'])->toBe('structurally-wired');
    });

    test('a gating run anywhere keeps structurally-wired, located at the gating run only', function (string $path, string $content, string $id, int $line) {
        F::put($this->repo, $path, $content);
        $result = ($this->result)($id);
        expect($result['evidence'])->toBe('structurally-wired')
            ->and($result['locations'])->toHaveCount(1)
            ->and($result['locations'][0]['range']['start']['line'])->toBe($line)
            ->and($result['notes'])->not->toContain('does not gate');
    })->with([
        'a check, beside a continue-on-error step' => [
            '.github/workflows/ci.yml',
            F::workflowOfSteps("      - run: vendor/bin/phpunit\n        continue-on-error: true\n      - run: vendor/bin/phpunit --testsuite unit\n"),
            'test-script', 8,
        ],
        'a catalog tool, beside a manual job' => [
            '.gitlab-ci.yml', "arch:\n  script: vendor/bin/deptrac analyse\nmanual:\n  when: manual\n  script: vendor/bin/deptrac analyse --level=2\n", 'architecture-check', 2,
        ],
    ]);

    // A job that never runs is not a non-gating run: it stays out of the evidence altogether.
    test('a job nothing reaches stays absent: a hidden GitLab job and an unreferenced CircleCI job', function () {
        F::put($this->repo, '.gitlab-ci.yml', ".hidden:\n  script: vendor/bin/phpunit\nreal:\n  script: echo ok\n");
        F::put($this->repo, '.circleci/config.yml', "version: 2.1\njobs:\n  a:\n    docker:\n      - image: cimg/php:8.3\n    steps: [{run: vendor/bin/phpcs}]\n  b:\n    docker:\n      - image: cimg/php:8.3\n    steps: [{run: vendor/bin/psalm}]\nworkflows:\n  w:\n    jobs: [a]\n");
        expect(($this->result)('test-script')['evidence'])->toBe('absent')
            ->and(($this->result)('typecheck-script')['evidence'])->toBe('absent');
    });
});

describe('non-gating references are noted, not denied', function () {
    test('a script CI references only behind a mask or under allow_failure is configured, and the reference is noted', function (string $path, string $content) {
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'vendor/bin/phpunit']));
        F::put($this->repo, $path, $content);
        $result = ($this->result)('test-script');
        expect($result['evidence'])->toBe('configured')
            ->and($result['notes'])->toContain('CI references the script only in a step that does not gate')
            ->and($result['notes'])->not->toContain('no CI workflow references the script');
        $pipeline = ($this->result)('ci-pipeline');
        expect($pipeline['evidence'])->toBe('configured')
            ->and($pipeline['notes'])->toContain('so they do not gate');
    })->with([
        'composer test || true' => ['.github/workflows/ci.yml', F::workflow(['composer test || true'])],
        'composer test under allow_failure' => ['.gitlab-ci.yml', "t:\n  allow_failure: true\n  script: composer test\n"],
    ]);

    test('the not-gating note names every script that runs the check, not only the first', function () {
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'vendor/bin/phpunit', 'test:unit' => 'vendor/bin/phpunit --testsuite unit', 'test:ci' => 'vendor/bin/phpunit --ci']));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer test:ci || true']));
        $notes = ($this->result)('test-script')['notes'];
        expect($notes)->toContain("script 'test': no CI workflow references the script")
            ->and($notes)->toContain("script 'test:unit': no CI workflow references the script")
            ->and($notes)->toContain("script 'test:ci': CI references the script only in a step that does not gate");
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'vendor/bin/phpunit']));
        expect(($this->result)('test-script')['notes'])->toContain('no CI workflow references the script')
            ->and(($this->result)('test-script')['notes'])->not->toContain("script 'test':");
    });
});

describe('report-only tools', function () {
    test('a report-only ZAP action and PhpMetrics run in CI without gating', function () {
        F::put($this->repo, '.github/workflows/ci.yml', F::workflowOfSteps("      - uses: zaproxy/action-baseline@v0.15.0\n      - run: vendor/bin/phpmetrics src\n"));
        $security = ($this->result)('security-check');
        $quality = ($this->result)('code-quality-check');
        expect($security['evidence'])->toBe('configured')
            ->and($security['notes'])->toContain('does not gate')
            ->and($quality['evidence'])->toBe('configured')
            ->and($quality['notes'])->toContain('no gate mode')
            ->and(($this->result)('ci-pipeline')['evidence'])->toBe('configured');
    });

    // `gates: false` in the catalog: the tool writes a report and leaves with 0 whatever it finds.
    test('a config plus a CI run of every tool without a gate mode is only configured', function () {
        $samples = [
            'phpmetrics' => 'vendor/bin/phpmetrics src',
            'phpqa' => 'vendor/bin/phpqa --report',
            'php-semver-checker' => 'vendor/bin/php-semver-checker compare a b',
        ];
        $reportOnly = array_values(array_filter(ToolCatalog::tools(), static fn(array $tool): bool => !$tool['gates']));
        expect(array_column($reportOnly, 'tool'))->toBe(array_keys($samples));
        foreach ($reportOnly as $tool) {
            // a repository of its own for each tool, so that no config of another one is beside it
            $repo = "{$this->repo}/{$tool['tool']}";
            foreach ($tool['configs'] as $config) {
                F::put($repo, $config['path'], $config['format'] === 'json' ? "{}\n" : "a: 1\n");
            }
            F::put($repo, '.github/workflows/ci.yml', F::workflow([$samples[$tool['tool']]]));
            $result = F::result($repo, $tool['id']);
            expect($result['evidence'])->toBe('configured', $tool['tool'])
                ->and($result['notes'])->toContain('has no gate mode');
        }
    });

    test('the ZAP automation action has no fail_action input and gates', function () {
        F::put($this->repo, '.github/workflows/ci.yml', F::workflowOfSteps("      - uses: zaproxy/action-af@v0.1.0\n"));
        expect(($this->result)('security-check')['evidence'])->toBe('structurally-wired');
    });

    test('the security checker action does not gate with disable-exit-code 1 or true, scalar or string; it gates with 0, false or no input', function () {
        $with = static fn(string $input): string => F::workflowOfSteps("      - uses: symfonycorp/security-checker-action@v5\n{$input}");
        foreach (["'1'", '1', 'true', "'true'"] as $value) {
            F::put($this->repo, '.github/workflows/ci.yml', $with("        with:\n          disable-exit-code: {$value}\n"));
            expect(($this->result)('security-check')['evidence'])->toBe('configured', $value);
        }
        foreach (["'0'", '0', 'false'] as $value) {
            F::put($this->repo, '.github/workflows/ci.yml', $with("        with:\n          disable-exit-code: {$value}\n"));
            expect(($this->result)('security-check')['evidence'])->toBe('structurally-wired', $value);
        }
        F::put($this->repo, '.github/workflows/ci.yml', $with(''));
        expect(($this->result)('security-check')['evidence'])->toBe('structurally-wired');
    });
});
