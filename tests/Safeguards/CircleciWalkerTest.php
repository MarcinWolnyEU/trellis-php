<?php

declare(strict_types=1);

use Trellis\Safeguards\CiCollector;
use Trellis\Safeguards\CiConfigs;
use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\ShellSegments;
use Trellis\Tests\Safeguards\Support\Entries;

// The commands CircleciWalker reads from a .circleci/config.yml as gating: run steps, when and unless, the jobs a workflow names,
// reusable commands, the steps that cannot fail the build, the shell of a run and the jobs behind an approval. A describe that lifts
// the credit gate pins what the walk gives when the status model alone decides the credit.
// No upstream test: CircleciWalker has no upstream file.

/** @return array<string, mixed> the entry read from a .circleci/config.yml */
function circleEntry(string $yaml): array
{
    return Entries::at('.circleci/config.yml', 'CircleCI', $yaml);
}

/** @return list<string> the commands read from a .circleci/config.yml */
function circleCommands(string $yaml): array
{
    return Entries::texts('.circleci/config.yml', 'CircleCI', $yaml)['gating'];
}

// every test starts with an unspent YAML budget
beforeEach(fn() => ConfigText::resetBudget());

describe('walk', function () {
    test('reads run as a string or a map with a command, with block lines', function () {
        $entry = circleEntry(implode("\n", [
            'jobs:',
            '  build:',
            '    steps:',
            '      - checkout',
            '      - run: composer lint',
            '      - run:',
            '          name: Tests',
            '          command: |',
            '            composer test',
            '            composer audit',
        ]));
        expect($entry['commands'])->toBe([
            ['text' => 'composer lint', 'line' => 5],
            ['text' => 'composer test', 'line' => 9],
            ['text' => 'composer audit', 'line' => 10],
        ]);
    });

    test('does not read docker or environment commands, and skips background runs', function () {
        expect(circleCommands(implode("\n", [
            'jobs:',
            '  build:',
            '    docker:',
            '      - image: php:8.3',
            '        command: vendor/bin/phpunit',
            '        environment:',
            '          command: vendor/bin/pest',
            '    steps:',
            '      - run:',
            '          command: vendor/bin/phpcs',
            '          background: true',
            '      - run: echo ok',
        ])))->toBe(['echo ok']);
    });

    test('recurses into when and unless steps', function () {
        // a condition is evaluated with the defaults of the pipeline parameters; one the file does not declare is not read
        $parameters = "parameters:\n  x: {type: boolean, default: true}\n  y: {type: boolean, default: false}\n";
        expect(circleCommands($parameters . "jobs:\n  build:\n    steps:\n      - when:\n          condition: << pipeline.parameters.x >>\n          steps:\n            - run: echo when\n      - unless:\n          condition: << pipeline.parameters.y >>\n          steps:\n            - run: echo unless\n"))
            ->toBe(['echo when', 'echo unless'])
            ->and(circleCommands("jobs:\n  build:\n    steps:\n      - when:\n          condition: << pipeline.parameters.x >>\n          steps:\n            - run: echo when\n"))->toBe([]);
    });

    test('skips when and unless steps that a literal condition disables', function () {
        expect(circleCommands("jobs:\n  build:\n    steps:\n      - when:\n          condition: false\n          steps:\n            - run: echo no1\n      - unless:\n          condition: true\n          steps:\n            - run: echo no2\n      - when:\n          condition: true\n          steps:\n            - run: echo yes1\n      - unless:\n          condition: false\n          steps:\n            - run: echo yes2\n"))
            ->toBe(['echo yes1', 'echo yes2']);
    });

    test('selects no job for a workflow with a literal when: false or unless: true', function () {
        $yaml = "parameters:\n  x: {type: boolean, default: true}\njobs:\n  a:\n    steps: [{run: echo a}]\n  b:\n    steps: [{run: echo b}]\n  c:\n    steps: [{run: echo c}]\nworkflows:\n  off:\n    when: false\n    jobs: [a]\n  off2:\n    unless: true\n    jobs: [b]\n  on:\n    when: << pipeline.parameters.x >>\n    jobs: [c]\n";
        expect(circleCommands($yaml))->toBe(['echo c']);
    });

    test('counts only the jobs a workflows map names', function () {
        $yaml = implode("\n", [
            'jobs:',
            '  used:',
            '    steps: [{run: echo used}]',
            '  mapped:',
            '    steps: [{run: echo mapped}]',
            '  unused:',
            '    steps: [{run: echo unused}]',
            'workflows:',
            '  version: 2',
            '  main:',
            '    jobs:',
            '      - used',
            '      - mapped:',
            '          requires: [used]',
        ]);
        expect(circleCommands($yaml))->toBe(['echo used', 'echo mapped']);
    });

    test('counts only the job named build when there is no workflows map', function () {
        expect(circleCommands("jobs:\n  a:\n    steps: [{run: echo a}]\n  build:\n    steps: [{run: echo b}]\n"))->toBe(['echo b']);
    });

    test('reads a reusable command only when a step reaches it, cycle-safe', function () {
        $yaml = implode("\n", [
            'commands:',
            '  lint:',
            '    steps:',
            '      - run: composer lint',
            '      - deep',
            '  deep:',
            '    steps:',
            '      - run: composer deep',
            '      - lint',
            '  orphan:',
            '    steps:',
            '      - run: composer orphan',
            'jobs:',
            '  build:',
            '    steps:',
            '      - lint:',
            '          arg: 1',
        ]);
        expect(circleCommands($yaml))->toBe(['composer lint', 'composer deep']);
    });

    test('records orbs and setup: true as externals', function () {
        $entry = circleEntry("version: 2.1\nsetup: true\norbs:\n  php: circleci/php@1\njobs:\n  a:\n    steps: []\n");
        expect($entry['externals'])->toBe(['orbs:', 'setup: true']);
    });
});

describe('walk: non-gating steps', function () {
    test('skips a step that runs only on failure or in the background, and keeps its neighbours', function () {
        $yaml = implode("\n", [
            'jobs:',
            '  build:',
            '    steps:',
            '      - run:',
            '          command: vendor/bin/phpunit',
            '          when: on_fail',
            '      - run:',
            '          command: vendor/bin/pest',
            '          when: always',
            '      - run:',
            '          command: vendor/bin/psalm',
            '          background: true',
            '      - run: vendor/bin/phpcs',
            '      - run:',
            '          command: vendor/bin/phan',
            '          when: on_success',
        ]);
        expect(circleCommands($yaml))->toBe(['vendor/bin/pest', 'vendor/bin/phpcs', 'vendor/bin/phan']);
    });

    test('a reusable command reached first by a disabled step and then by a live one gates', function () {
        $yaml = "commands:\n  lint:\n    steps:\n      - run: vendor/bin/phpcs\njobs:\n  a:\n    steps:\n      - when:\n          condition: false\n          steps: [lint]\n      - lint\nworkflows:\n  w:\n    jobs: [a]\n";
        $entry = CiConfigs::parseYamlFile('.circleci/config.yml', 'CircleCI', $yaml)['entry'];
        expect(array_column($entry['commands'], 'text'))->toBe(['vendor/bin/phpcs'])
            ->and(array_column($entry['nonGating'], 'text'))->toBe(['vendor/bin/phpcs']);
    });
});

describe('walk: the shell of a run, by the status model alone', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    $entry = static fn(string $steps, string $job = ''): array => Entries::of('CircleCI', "version: 2.1\njobs:\n  build:\n{$job}    steps:\n{$steps}workflows:\n  w:\n    jobs: [build]\n");
    $first = static fn(array $entry): array => ShellSegments::candidates(array_column($entry['commands'], 'text')[0]);

    test('the flags are the ones written: a custom shell replaces the default /bin/bash -eo pipefail', function () use ($entry, $first) {
        $two = static fn(string $shell): string => "      - run:\n          shell: {$shell}\n          command: |\n            vendor/bin/phpstan analyse\n            vendor/bin/phpunit\n";
        expect($first($entry("      - run: |\n          vendor/bin/phpstan analyse\n          vendor/bin/phpunit\n")))->not->toBe([])
            ->and($first($entry($two('/bin/bash -eo pipefail'))))->not->toBe([])
            ->and($first($entry($two('/bin/sh'))))->toBe([])
            ->and($first($entry($two('/bin/bash'))))->toBe([])
            ->and($first($entry($two('powershell.exe'))))->toBe([])
            ->and($first($entry($two('bash.exe -e'))))->not->toBe([]);
    });

    test('a shell that is not a shell: the run is not read, with the note', function () use ($entry) {
        $result = $entry("      - run:\n          shell: python3\n          command: phpunit = 1\n");
        expect($result['commands'])->toBe([])
            ->and(Entries::nonGating($result))->toBe([])
            ->and($result['externals'])->toBe([CiCollector::NOT_READ . 'a step with `shell: python3`, which is not a shell, was not read as commands']);
    });

    test('the job shell applies to every run, and a run overrides it', function () use ($entry, $first) {
        $job = "    shell: /bin/sh\n";
        $plain = "      - run: |\n          vendor/bin/phpstan analyse\n          vendor/bin/phpunit\n";
        $own = "      - run:\n          shell: /bin/bash -eo pipefail\n          command: |\n            vendor/bin/phpstan analyse\n            vendor/bin/phpunit\n";
        expect($first($entry($plain, $job)))->toBe([])
            ->and($first($entry($own, $job)))->not->toBe([]);
    });
});

describe('walk: a job that requires an approval does not run by itself, by the status model alone', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    $config = "version: 2.1\njobs:\n  build:\n    steps:\n      - run: vendor/bin/phpunit\n  deploy:\n    steps:\n      - run: vendor/bin/phpcs\n  after:\n    steps:\n      - run: composer lint\n";

    test('requires: [hold], - hold: success and - hold: [success, failed] are one dependency, and the jobs that require those wait too', function () use ($config) {
        $plain = "          requires: [hold]\n";
        $status = "          requires:\n            - deploy: success\n";
        $forms = [
            ["          requires:\n            - hold: success\n", $status],
            ["          requires:\n            - hold: [success, failed]\n", $status],
            [$plain, $status],
            [$plain, "          requires: [deploy]\n"],
        ];
        foreach ($forms as [$deploy, $after]) {
            $entry = Entries::of('CircleCI', $config . "workflows:\n  w:\n    jobs:\n      - build\n      - hold:\n          type: approval\n          requires: [build]\n      - deploy:\n{$deploy}      - after:\n{$after}");
            expect(Entries::gating($entry))->toBe(['vendor/bin/phpunit'], $deploy . $after)
                ->and(array_keys(Entries::nonGating($entry)))->toBe(['vendor/bin/phpcs', 'composer lint'], $deploy . $after);
        }
    });

    test('a job that requires a normal job gates, and the name: of a job is what requires: names', function () use ($config) {
        $entry = Entries::of('CircleCI', $config . "workflows:\n  w:\n    jobs:\n      - build\n      - deploy:\n          requires: [build]\n      - ask:\n          name: gate\n          type: approval\n      - after:\n          requires: [gate]\n");
        expect(Entries::gating($entry))->toBe(['vendor/bin/phpunit', 'vendor/bin/phpcs'])
            ->and(array_keys(Entries::nonGating($entry)))->toBe(['composer lint']);
    });
});

describe('walk: a file without workflows, by the status model alone', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('only the job named build counts', function () {
        $yaml = "version: 2\njobs:\n  build:\n    steps:\n      - run: echo x\n  other:\n    steps:\n      - run: vendor/bin/phpunit\n";
        expect(Entries::texts('.circleci/config.yml', 'CircleCI', $yaml)['gating'])->toBe(['echo x']);
        $yaml = "version: 2\njobs:\n  build:\n    steps:\n      - run: vendor/bin/phpunit\n";
        expect(Entries::texts('.circleci/config.yml', 'CircleCI', $yaml)['gating'])->toBe(['vendor/bin/phpunit']);
    });
});
