<?php

declare(strict_types=1);

use Trellis\Safeguards\CiConfigs;
use Trellis\Tests\Safeguards\Support\Entries;

// What GithubWalker reads from a workflow: the run and uses of its steps with their lines, the matrix a run or a uses
// looks up, the externals, and the triggers a workflow runs on by itself. The runs it sets aside as non-gating, with
// the reason, are in NonGatingWalkTest.
// No upstream test: GithubWalker has no upstream file. (The ported upstream
// cases of extractWorkflowCommands live in ContextTest.)

describe('walk', function () {
    test('reads run and uses of every job step with their lines', function () {
        $entry = Entries::github(implode("\n", [
            'on: push',
            'jobs:',
            '  a:',
            '    steps:',
            '      - uses: actions/checkout@v6',
            '      - run: composer lint',
            '  b:',
            '    steps:',
            '      - run: |',
            '          composer install',
            '          vendor/bin/phpunit',
        ]));
        expect($entry['commands'])->toBe([
            ['text' => 'composer lint', 'line' => 6],
            ['text' => 'composer install', 'line' => 10],
            ['text' => 'vendor/bin/phpunit', 'line' => 11],
        ])->and($entry['uses'])->toBe(['actions/checkout@v6'])
            ->and($entry)->not->toHaveKey('issue');
    });

    test('reads a quoted uses and one with a trailing comment', function () {
        $entry = Entries::github("jobs:\n  z:\n    steps:\n      - uses: zaproxy/action-baseline@abc # v0.12.0\n      - uses: \"zaproxy/action-full-scan@v1\"\n");
        expect($entry['nonGatingUses'])->toBe(['zaproxy/action-baseline@abc', 'zaproxy/action-full-scan@v1']);
    });

    test('reads a reusable-workflow job uses', function () {
        $entry = Entries::github("jobs:\n  call:\n    uses: org/repo/.github/workflows/ci.yml@main\n");
        expect($entry['uses'])->toBe(['org/repo/.github/workflows/ci.yml@main']);
    });

    test('does not read text that only looks like a step inside a block scalar', function () {
        $entry = Entries::github("name: x\ndescription: |\n  - run: vendor/bin/phpunit\n  - uses: zaproxy/action-baseline@v1\njobs:\n  a:\n    steps:\n      - run: echo hi\n");
        expect(array_column($entry['commands'], 'text'))->toBe(['echo hi'])
            ->and($entry['uses'])->toBe([]);
    });

    test('tolerates a root-level steps list', function () {
        expect(Entries::github("steps:\n  - run: composer test\n")['commands'])->toBe([['text' => 'composer test', 'line' => 2]]);
    });

    test('gives a broken workflow an issue and no commands', function () {
        $entry = Entries::github("jobs:\n  a:\n    steps:\n      - run: [unclosed\n");
        expect($entry['issue'])->toStartWith('not parseable YAML')
            ->and($entry['commands'])->toBe([])
            ->and($entry['uses'])->toBe([]);
        expect(Entries::github("- just\n- a list\n")['issue'])->toBe('not parseable YAML: document is not a mapping')
            ->and(Entries::github('')['issue'])->toContain('not a mapping');
    });

    test('joins a backslash continuation and keeps the first physical line', function () {
        $entry = Entries::github("jobs:\n  a:\n    steps:\n      - run: |\n          vendor/bin/phpunit \\\n            --coverage-text\n          echo done\n");
        expect($entry['commands'])->toBe([
            ['text' => 'vendor/bin/phpunit --coverage-text', 'line' => 5],
            ['text' => 'echo done', 'line' => 7],
        ]);
    });

    test('strips a UTF-8 byte order mark', function () {
        $entry = Entries::github("\xEF\xBB\xBFjobs:\n  a:\n    steps:\n      - run: composer test\n");
        expect($entry)->not->toHaveKey('issue')
            ->and($entry['commands'])->toBe([['text' => 'composer test', 'line' => 4]]);
    });
});

describe('walk: matrix and externals', function () {
    test('looks up a run that is exactly one matrix expression, in the matrix and its include entries', function () {
        $yaml = implode("\n", [
            'jobs:',
            '  analysis:',
            '    strategy:',
            '      matrix:',
            '        actions:',
            '          - name: PHPStan',
            '            run: vendor/bin/phpstan analyse --ansi',
            '          - name: Rector',
            '            run: vendor/bin/rector process --dry-run',
            '        include:',
            '          - actions:',
            '              name: Lint',
            '              run: vendor/bin/phpcs',
            '    steps:',
            '      - run: ${{ matrix.actions.run }}',
            '      - run: echo ${{ matrix.actions.run }}',
            '      - run: ${{ matrix.missing.run }}',
        ]);
        $entry = Entries::github($yaml);
        expect(array_column($entry['commands'], 'text'))->toBe([
            'vendor/bin/phpstan analyse --ansi', 'vendor/bin/rector process --dry-run', 'vendor/bin/phpcs', 'echo ${{ matrix.actions.run }}',
        ]);
        expect(array_column($entry['commands'], 'line'))->toBe([15, 15, 15, 16]);
    });

    test('looks up a plain matrix list and an exact matrix uses', function () {
        $entry = Entries::github("jobs:\n  a:\n    strategy:\n      matrix:\n        cmd: [vendor/bin/phpunit, vendor/bin/pest]\n        action: [zaproxy/action-baseline@v1]\n    steps:\n      - run: \${{ matrix.cmd }}\n      - uses: \${{ matrix.action }}\n");
        expect(array_column($entry['commands'], 'text'))->toBe(['vendor/bin/phpunit', 'vendor/bin/pest'])
            ->and($entry['nonGatingUses'])->toBe(['zaproxy/action-baseline@v1']);
    });

    test('records reusable workflows and local composite actions as externals, not marketplace actions', function () {
        $entry = Entries::github(implode("\n", [
            'jobs:',
            '  call:',
            '    uses: org/repo/.github/workflows/x.yml@main',
            '  local:',
            '    steps:',
            '      - uses: ./.github/actions/setup',
            '      - uses: actions/checkout@v6',
            '      - uses: ./.github/actions/setup',
        ]));
        expect($entry['externals'])->toBe(['uses: org/repo/.github/workflows/x.yml@main', 'uses: ./.github/actions/setup'])
            ->and($entry['uses'])->toContain('actions/checkout@v6');
    });
});

describe('walk: triggers', function () {
    test('reads a workflow with any automatic trigger next to workflow_dispatch', function () {
        $job = "jobs:\n  a:\n    steps:\n      - run: vendor/bin/phpunit\n";
        foreach (["on: push\n", "on: [push, workflow_dispatch]\n", "on:\n  workflow_dispatch:\n  schedule:\n    - cron: '0 0 * * *'\n", "name: x\n"] as $on) {
            expect(array_column(Entries::github($on . $job)['commands'], 'text'))->toBe(['vendor/bin/phpunit'], $on);
        }
    });

    test('reads no run of a workflow that on: [] disables, and every run of a schedule-only one', function () {
        // read as GitHub runs them, with the rule for a workflow it refuses: a job without `runs-on:` would be one
        $job = "jobs:\n  a:\n    runs-on: ubuntu-latest\n    steps:\n      - run: vendor/bin/phpunit\n";
        $empty = CiConfigs::parseYamlFile('w.yml', CiConfigs::GITHUB, "on: []\n" . $job)['entry'];
        $schedule = CiConfigs::parseYamlFile('w.yml', CiConfigs::GITHUB, "on:\n  schedule:\n    - cron: '0 0 * * *'\n" . $job)['entry'];
        expect($empty['commands'])->toBe([])
            ->and($empty['nonGating'][0]['why'])->toBe('on: [] disables the workflow')
            ->and(array_column($schedule['commands'], 'text'))->toBe(['vendor/bin/phpunit']);
    });
});
