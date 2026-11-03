<?php

declare(strict_types=1);

use Trellis\Safeguards\CiBudget;
use Trellis\Safeguards\CiConfigs;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\GithubWalker;
use Trellis\Tests\Safeguards\Support\Entries;

// The runs of each provider that cannot fail the build are collected with their reason, not dropped: the suites of the
// walkers pin what is read, this file what is set aside and why.
// No upstream test: non-gating runs are collected, not dropped (every provider).

/**
 * What a walker reads from a CI file of `$provider`: the commands that gate, the ones that do not as `text [reason]`, and the actions of each kind.
 *
 * @return array{commands: list<string>, nonGating: list<string>, uses: list<string>, nonGatingUses: list<string>}
 */
function nonGatingWalk(string $provider, string $yaml): array
{
    $entry = Entries::of($provider, $yaml);

    return [
        'commands' => array_column($entry['commands'], 'text'),
        'nonGating' => array_map(static fn(array $c): string => $c['text'] . ' [' . ($c['why'] ?? '') . ']', $entry['nonGating'] ?? []),
        'uses' => $entry['uses'],
        'nonGatingUses' => $entry['nonGatingUses'] ?? [],
    ];
}

describe('the entry model', function () {
    test('carries nonGating only when something is non-gating, with a line and a reason', function () {
        $entry = CiConfigs::parseYamlFile('.gitlab-ci.yml', 'GitLab CI', "a:\n  script: vendor/bin/pest\nb:\n  when: manual\n  script:\n    - vendor/bin/phpunit\n")['entry'];
        expect($entry['nonGating'])->toBe([['text' => 'vendor/bin/phpunit', 'line' => 6, 'why' => 'when: manual']])
            ->and(CiConfigs::parseYamlFile('.gitlab-ci.yml', 'GitLab CI', "a:\n  script: vendor/bin/pest\n")['entry'])->not->toHaveKey('nonGating')
            ->and(CiConfigs::parseYamlFile('.gitlab-ci.yml', 'GitLab CI', "a:\n  script: vendor/bin/pest\n")['entry'])->not->toHaveKey('nonGatingUses');
    });
});

describe('GitHub Actions', function () {
    test('collects a step, a job and an action under a literal continue-on-error: true or if: false with the reason, and reads the others', function () {
        $yaml = implode("\n", [
            'jobs:',
            '  a:',
            '    steps:',
            '      - run: vendor/bin/phpunit',
            '        continue-on-error: true',
            '      - run: vendor/bin/phpcs',
            '        if: ${{ false }}',
            '      - run: vendor/bin/phpmd',
            '        if: false',
            '      - run: vendor/bin/pest',
            '      - run: vendor/bin/pint',
            '        if: ${{ github.event_name == \'push\' }}',
            '      - run: vendor/bin/rector',
            '        if: ${{ github.ref == \'x\' }}',
            '      - uses: php-actions/phpstan@v3',
            '        continue-on-error: true',
            '      - uses: php-actions/phpunit@v3',
            '        continue-on-error: true',
            '      - uses: php-actions/composer@v6',
            '  b:',
            '    continue-on-error: true',
            '    steps:',
            '      - run: vendor/bin/psalm',
            '  c:',
            '    if: false',
            '    steps:',
            '      - run: vendor/bin/phan',
        ]);
        expect(nonGatingWalk(CiConfigs::GITHUB, $yaml))->toBe([
            'commands' => ['vendor/bin/pest', 'vendor/bin/pint', 'vendor/bin/rector'],
            'nonGating' => [
                'vendor/bin/phpunit [continue-on-error: true]',
                'vendor/bin/phpcs [if: false]',
                'vendor/bin/phpmd [if: false]',
                'vendor/bin/psalm [continue-on-error: true]',
                'vendor/bin/phan [if: false]',
            ],
            'uses' => ['php-actions/composer@v6'],
            'nonGatingUses' => ['php-actions/phpstan@v3', 'php-actions/phpunit@v3'],
        ]);
    });

    test('collects every run and action of a workflow whose only trigger is workflow_dispatch, in every YAML form', function () {
        $job = "jobs:\n  a:\n    steps:\n      - run: vendor/bin/phpunit\n      - uses: php-actions/phpunit@v3\n";
        foreach (["on: workflow_dispatch\n", "on: [workflow_dispatch]\n", "on:\n  - workflow_dispatch\n", "on:\n  workflow_dispatch:\n", "on:\n  workflow_dispatch:\n    inputs: {}\n", "'on': workflow_dispatch\n"] as $on) {
            expect(nonGatingWalk(CiConfigs::GITHUB, $on . $job))->toBe([
                'commands' => [],
                'nonGating' => ['vendor/bin/phpunit [the workflow runs only on workflow_dispatch]'],
                'uses' => [],
                'nonGatingUses' => ['php-actions/phpunit@v3'],
            ], $on);
        }
        // A YAML 1.1 reader makes the key `on` the boolean true, the key 1 of a PHP array: the walker reads the trigger there too. The
        // reader of this product does not: a file that spells the key `true:` is not parseable, and nothing of it is read.
        $walked = GithubWalker::walk([1 => 'workflow_dispatch', 'jobs' => ['a' => ['steps' => [['run' => 'vendor/bin/phpunit']]]]], new CiBudget());
        expect($walked['commands'])->toBe([])
            ->and(array_column($walked['nonGating'], 'why'))->toBe(['the workflow runs only on workflow_dispatch'])
            ->and(nonGatingWalk(CiConfigs::GITHUB, "true: workflow_dispatch\n" . $job))->toBe(['commands' => [], 'nonGating' => [], 'uses' => [], 'nonGatingUses' => []]);
    });

    test('lists a ZAP action without a literal fail_action: true as non-gating', function () {
        $entry = Entries::github(implode("\n", [
            'jobs:',
            '  z:',
            '    steps:',
            '      - uses: zaproxy/action-baseline@v0.15.0',
            '      - uses: zaproxy/action-full-scan@v0.12.0',
            '        with:',
            '          fail_action: true',
            '      - uses: zaproxy/action-api-scan@v0.9.0',
            '        with:',
            '          fail_action: ${{ inputs.fail }}',
            '      - uses: zaproxy/action-af@v0.1.0',
            '        with:',
            '          fail_action: false',
            '      - uses: actions/checkout@v6',
        ]));
        expect($entry['nonGatingUses'])->toBe(['zaproxy/action-baseline@v0.15.0', 'zaproxy/action-api-scan@v0.9.0'])
            ->and($entry['uses'])->toBe(['zaproxy/action-full-scan@v0.12.0', 'zaproxy/action-af@v0.1.0', 'actions/checkout@v6']);
        expect(Entries::github("jobs:\n  a:\n    steps:\n      - run: x\n"))->not->toHaveKey('nonGatingUses');
    });

    test('the security checker action is non-gating only with a literal disable-exit-code, and the ZAP automation action gates', function () {
        $yaml = implode("\n", [
            'jobs:',
            '  a:',
            '    steps:',
            '      - uses: symfonycorp/security-checker-action@v5',
            '      - uses: symfonycorp/security-checker-action@v4',
            '        with:',
            '          disable-exit-code: 1',
            '      - uses: symfonycorp/security-checker-action@v3',
            '        with:',
            '          disable-exit-code: 0',
            '      - uses: zaproxy/action-af@v0.1.0',
        ]);
        $walk = nonGatingWalk(CiConfigs::GITHUB, $yaml);
        expect($walk['nonGatingUses'])->toBe(['symfonycorp/security-checker-action@v4'])
            ->and($walk['uses'])->toBe(['symfonycorp/security-checker-action@v5', 'symfonycorp/security-checker-action@v3', 'zaproxy/action-af@v0.1.0']);
    });
});

describe('GitLab CI', function () {
    test('collects allow_failure, manual, all-manual rules and after_script; hidden jobs stay unread', function () {
        $yaml = implode("\n", [
            'af:',
            '  allow_failure: true',
            '  script: ./vendor/bin/phpunit',
            'manual:',
            '  when: manual',
            '  script: vendor/bin/pest',
            'rules-only-manual:',
            '  rules:',
            '    - when: manual',
            '  script: vendor/bin/phpcs',
            'after:',
            '  script: echo x',
            '  after_script: vendor/bin/psalm',
            '.hidden:',
            '  script: vendor/bin/phan',
            'gating:',
            '  script: vendor/bin/pint',
        ]);
        expect(nonGatingWalk('GitLab CI', $yaml))->toBe([
            'commands' => ['echo x', 'vendor/bin/pint'],
            'nonGating' => [
                // the reason names every form of allow_failure; the rules of a job are read with the workflow: rules, in one world
                './vendor/bin/phpunit [allow_failure: lets the job fail (true, or exit_codes: with a code the check may leave with)]',
                'vendor/bin/pest [when: manual]',
                'vendor/bin/phpcs [no pipeline the file allows adds the job by itself: its rules:, only:, except: and the workflow: rules exclude it with the variables the file sets]',
                'vendor/bin/psalm [after_script does not fail the job]',
            ],
            'uses' => [],
            'nonGatingUses' => [],
        ]);
    });

    test('an after_script outside a job is non-gating: the global key and the one under default:', function () {
        $global = "after_script: [echo bye]\nbefore_script: [echo hi]\nt:\n  script: echo t\n";
        $default = "default:\n  after_script: [echo bye]\nt:\n  script: echo t\n";
        expect(nonGatingWalk('GitLab CI', $global)['nonGating'])->toBe(['echo bye [after_script does not fail the job]'])
            ->and(nonGatingWalk('GitLab CI', $default)['nonGating'])->toBe(['echo bye [after_script does not fail the job]']);
    });
});

describe('Travis CI', function () {
    test('collects the after_*, before_deploy and before_cache phases', function () {
        $yaml = "script: vendor/bin/phpunit\nafter_success: [vendor/bin/pest]\nafter_failure: echo f\nafter_script: echo a\nbefore_deploy: echo d\nafter_deploy: echo ad\nbefore_cache: echo c\n";
        $walk = nonGatingWalk('Travis CI', $yaml);
        expect($walk['commands'])->toBe(['vendor/bin/phpunit'])
            ->and($walk['nonGating'])->toBe([
                'vendor/bin/pest [the after_success phase does not fail the build]',
                'echo f [the after_failure phase does not fail the build]',
                'echo a [the after_script phase does not fail the build]',
                'echo d [the before_deploy phase does not fail the build]',
                'echo ad [the after_deploy phase does not fail the build]',
                'echo c [the before_cache phase does not fail the build]',
            ]);
    });
});

describe('Semaphore', function () {
    test('collects epilogues and skipped blocks, jobs and run.when: false blocks', function () {
        $yaml = implode("\n", [
            'global_job_config:',
            '  prologue:',
            '    commands: [checkout]',
            '  epilogue:',
            '    always:',
            '      commands: [echo global]',
            'blocks:',
            '  - name: skipped',
            '    skip:',
            '      when: "true"',
            '    task:',
            '      jobs:',
            '        - commands: [vendor/bin/phpunit]',
            '  - name: never',
            '    run:',
            '      when: "false"',
            '    task:',
            '      jobs:',
            '        - commands: [vendor/bin/pest]',
            '  - name: live',
            '    task:',
            '      epilogue:',
            '        on_fail:',
            '          commands: [echo failed]',
            '      jobs:',
            '        - skip: {when: "true"}',
            '          commands: [vendor/bin/phpcs]',
            '        - commands: [vendor/bin/psalm]',
        ]);
        expect(nonGatingWalk('Semaphore', $yaml))->toBe([
            'commands' => ['checkout', 'vendor/bin/psalm'],
            'nonGating' => [
                'echo global [an epilogue does not fail the job]',
                // the conditions of a block are evaluated; a job has no skip: key in Semaphore, and a key that is not read costs the credit
                'vendor/bin/phpunit [skip.when never lets the jobs of the block run, or is a condition that is not evaluated]',
                'vendor/bin/pest [run.when never lets the jobs of the block run, or is a condition that is not evaluated]',
                'echo failed [an epilogue does not fail the job]',
                'vendor/bin/phpcs [the key skip: is not one that is read]',
            ],
            'uses' => [],
            'nonGatingUses' => [],
        ]);
    });
});

describe('CircleCI', function () {
    test('collects on_fail, background and disabled when/unless steps, and a workflow that is off', function () {
        $yaml = implode("\n", [
            'jobs:',
            '  build:',
            '    steps:',
            '      - run:',
            '          command: vendor/bin/phpunit',
            '          when: on_fail',
            '      - run:',
            '          command: vendor/bin/pest',
            '          background: true',
            '      - when:',
            '          condition: false',
            '          steps:',
            '            - run: vendor/bin/phpcs',
            '      - unless:',
            '          condition: true',
            '          steps:',
            '            - run: vendor/bin/psalm',
            '      - run: vendor/bin/phan',
            '  deploy:',
            '    steps:',
            '      - run: vendor/bin/pint',
            'workflows:',
            '  main:',
            '    jobs: [build]',
            '  off:',
            '    when: false',
            '    jobs: [deploy, build]',
        ]);
        expect(nonGatingWalk('CircleCI', $yaml))->toBe([
            'commands' => ['vendor/bin/phan'],
            'nonGating' => [
                'vendor/bin/phpunit [when: on_fail]',
                'vendor/bin/pest [background: true]',
                // logic statements are evaluated with the parameters of the file
                'vendor/bin/phpcs [when: the condition never lets the steps run with the parameters the file gives, or is not read]',
                'vendor/bin/psalm [unless: the condition never lets the steps run with the parameters the file gives, or is not read]',
                'vendor/bin/pint [the when: or unless: of the workflow never lets it run with the defaults of the pipeline parameters, or is not read]',
            ],
            'uses' => [],
            'nonGatingUses' => [],
        ]);
    });

    test('a job no workflow names is not read, and reusable commands keep the status of their reach', function () {
        $yaml = implode("\n", [
            'commands:',
            '  lint:',
            '    steps:',
            '      - run: vendor/bin/phpcs',
            '  unused:',
            '    steps:',
            '      - run: vendor/bin/phan',
            'jobs:',
            '  a:',
            '    steps:',
            '      - lint',
            '      - run:',
            '          command: echo x',
            '          when: on_fail',
            '  orphan:',
            '    steps:',
            '      - run: vendor/bin/pint',
            'workflows:',
            '  w:',
            '    jobs: [a]',
        ]);
        $walk = nonGatingWalk('CircleCI', $yaml);
        expect($walk['commands'])->toBe(['vendor/bin/phpcs'])
            ->and($walk['nonGating'])->toBe(['echo x [when: on_fail]']);
    });
});

// The walkers below are read without the credit grammar in front of them: what gates is what the walk and the status model leave.
describe('runs that only follow a failure or never run do not gate', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('drops a GitHub step under if: failure() or cancelled(), and keeps one under always() or the negation of either', function () {
        $github = static fn(string $if): array => Entries::texts('.github/workflows/ci.yml', 'GitHub Actions', "on: push\njobs:\n  t:\n    runs-on: ubuntu-latest\n    steps:\n      - run: vendor/bin/phpunit\n        if: {$if}\n");
        expect($github('failure()')['gating'])->toBe([])
            ->and($github('cancelled()')['gating'])->toBe([])
            ->and($github('${{ failure() && github.event_name == \'push\' }}')['gating'])->toBe([])
            ->and($github('always()')['gating'])->toBe(['vendor/bin/phpunit'])
            ->and($github('${{ !cancelled() && github.event_name != \'pull_request\' }}')['gating'])->toBe(['vendor/bin/phpunit'])
            ->and($github('${{ !failure() }}')['gating'])->toBe(['vendor/bin/phpunit']);
    });

    test('drops a GitLab job whose rule sets allow_failure: true', function () {
        $gitlab = "t:\n  script:\n    - vendor/bin/phpunit\n  rules:\n    - allow_failure: true\n";
        expect(Entries::texts('.gitlab-ci.yml', 'GitLab CI', $gitlab)['gating'])->toBe([]);
    });

    test('drops the jobs of a Travis stage with if: false', function () {
        $travis = "language: php\nstages:\n  - name: test\n    if: false\njobs:\n  include:\n    - stage: test\n      script: vendor/bin/phpunit\n";
        expect(Entries::texts('.travis.yml', 'Travis CI', $travis)['gating'])->toBe([]);
    });

    test('drops the steps of a Jenkins stage under when { expression { return false } }', function () {
        $steps = CiConfigs::jenkinsSteps("pipeline {\n  agent any\n  stages { stage('a') {\n    when { expression { return false } }\n    steps { sh 'vendor/bin/phpunit' }\n  } }\n}\n");
        expect(array_column($steps['commands'], 'text'))->toBe([])
            ->and(array_column($steps['nonGating'], 'text'))->toBe(['vendor/bin/phpunit']);
    });
});
