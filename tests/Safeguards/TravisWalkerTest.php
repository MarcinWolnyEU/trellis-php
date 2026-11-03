<?php

declare(strict_types=1);

use Trellis\Safeguards\CiConfigs;
use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\ShellMarks;
use Trellis\Safeguards\ShellSegments;
use Trellis\Tests\Safeguards\Support\Entries;
use Trellis\Tests\Safeguards\Support\Levels;

// The commands TravisWalker reads from a .travis.yml as gating: the four phases, the included jobs, allow_failures, a multi-line
// item (which runs with no set -e) and the conditions of a build, a stage or a job. A describe that lifts the credit gate pins what
// the walk gives when the status model alone decides the credit.
// No upstream test: TravisWalker has no upstream file.

/** @return list<string> the commands read from a .travis.yml */
function travisCommands(string $yaml): array
{
    return Entries::texts('.travis.yml', 'Travis CI', $yaml)['gating'];
}

// every test starts with an unspent YAML budget
beforeEach(fn() => ConfigText::resetBudget());

describe('walk', function () {
    test('reads the four gating phases as strings or lists', function () {
        expect(travisCommands(implode("\n", [
            'before_install: composer self-update',
            'install:',
            '- composer install',
            'before_script: [echo before]',
            'script:',
            '  - vendor/bin/phpunit',
            '  - [vendor/bin/phpcs]',
        ])))->toBe(['composer self-update', 'composer install', 'echo before', 'vendor/bin/phpunit', 'vendor/bin/phpcs']);
    });

    test('drops the phases whose failure does not fail the build', function () {
        expect(travisCommands(implode("\n", [
            'script: composer test',
            'after_success: vendor/bin/phpunit',
            'after_failure: vendor/bin/pest',
            'before_deploy: vendor/bin/psalm',
            'after_deploy: vendor/bin/phan',
            'after_script: vendor/bin/phpcs',
            'before_cache: vendor/bin/pint',
        ])))->toBe(['composer test']);
    });

    test('reads jobs.include and matrix.include entries', function () {
        expect(travisCommands("jobs:\n  include:\n    - script: composer lint\n    - stage: x\n      install: composer a\n      script: [composer b]\nmatrix:\n  include:\n    - script: composer c\n  allow_failures:\n    - name: never\n"))
            ->toBe(['composer lint', 'composer a', 'composer b', 'composer c']);
    });

    test('ignores booleans and skip', function () {
        expect(travisCommands("install: skip\nscript: true\nbefore_install: false\njobs:\n  include:\n    - install: true\n"))->toBe([]);
    });

    test('records import as an external', function () {
        expect(CiConfigs::parseYamlFile('.travis.yml', 'Travis CI', "import: shared.yml\nscript: x\n")['entry']['externals'])->toBe(['import:']);
    });
});

describe('walk: allow_failures', function () {
    test('an include entry named, staged or with a php: in allow_failures is non-gating, an env entry it does not have is not', function () {
        // an entry matches by any key, `php:` too: "all conditions in allow_failures must be met exactly"; an included job without a
        // `stage:` is in the stage of the entry before it, so the staged entry comes last here
        $yaml = implode("\n", [
            'php: 8.3',
            'jobs:',
            '  include:',
            '    - name: phpstan',
            '      script: vendor/bin/phpstan analyse',
            '    - name: tests',
            '      script: vendor/bin/phpunit',
            '    - php: 8.4',
            '      script: vendor/bin/phpcs',
            '    - stage: Static',
            '      script: vendor/bin/psalm',
            '  allow_failures:',
            '    - name: phpstan',
            '    - stage: Static',
            '    - php: 8.4',
            '    - env: A=b',
        ]);
        $entry = CiConfigs::parseYamlFile('.travis.yml', 'Travis CI', $yaml)['entry'];
        expect(array_column($entry['commands'], 'text'))->toBe(['vendor/bin/phpunit'])
            ->and(array_column($entry['nonGating'], 'why', 'text'))->toBe([
                'vendor/bin/phpstan analyse' => 'jobs.allow_failures allows the job to fail (name)',
                'vendor/bin/phpcs' => 'jobs.allow_failures allows the job to fail (php)',
                'vendor/bin/psalm' => 'jobs.allow_failures allows the job to fail (stage)',
            ]);
    });

    test('an entry matches a value it is not shown to differ from: a list against a text', function () {
        // `script: composer never` matches the staged entry, whose script is a list, and takes its install with it
        expect(travisCommands("jobs:\n  include:\n    - script: composer lint\n    - stage: x\n      install: composer a\n      script: [composer b]\nmatrix:\n  include:\n    - script: composer c\n  allow_failures:\n    - script: composer never\n"))
            ->toBe(['composer lint', 'composer c']);
    });

    test('matrix.allow_failures applies to matrix.include', function () {
        // the shape of aleswita/FormRenderer
        $yaml = "matrix:\n  include:\n    - name: phpstan\n      script: vendor/bin/phpstan analyse\n  allow_failures:\n    - name: phpstan\n";
        $entry = CiConfigs::parseYamlFile('.travis.yml', 'Travis CI', $yaml)['entry'];
        expect($entry['commands'])->toBe([])
            ->and(array_column($entry['nonGating'], 'text'))->toBe(['vendor/bin/phpstan analyse'])
            ->and(Levels::of(['.travis.yml' => $yaml]))->toBe('configured');
    });
});

describe('walk: a multi-line item runs with no set -e, by the status model alone', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('only the last command of a multi-line script item counts, unless it sets -e or passes the status on', function () {
        $entry = Entries::of('Travis CI', "script:\n  - |\n    vendor/bin/phpstan analyse\n    echo done\n  - |\n    set -e\n    vendor/bin/phpunit\n    echo done\n  - |\n    vendor/bin/phpcs || exit 1\n    echo done\n  - vendor/bin/psalm\n  - composer lint\n");
        expect(Entries::gating($entry))->toContain('vendor/bin/phpunit', 'vendor/bin/phpcs || exit 1', 'vendor/bin/psalm', 'composer lint', 'echo done');
        $masked = array_values(array_filter(
            array_column($entry['commands'], 'text'),
            static fn(string $text): bool => str_contains($text, 'phpstan') && ShellSegments::candidates($text) !== [],
        ));
        expect($masked)->toBe([]);
        expect(ShellSegments::candidates(array_column($entry['commands'], 'text')[0]))->toBe([]);
    });

    test('a separate item per command gates, and so does a one-line item', function () {
        $entry = Entries::of('Travis CI', "script:\n  - vendor/bin/phpstan analyse\n  - echo done\n  - vendor/bin/phpunit && echo ok\n");
        expect(Entries::gating($entry))->toBe(['vendor/bin/phpstan analyse', 'echo done', 'vendor/bin/phpunit && echo ok']);
        foreach (array_column($entry['commands'], 'text') as $text) {
            expect(ShellMarks::split($text)[2])->toBeFalse($text);
        }
    });
});

describe('walk: a condition, with the variables of env: as constants', function () {
    test('a build, a stage or a job whose if: cannot be true does not gate', function () {
        expect(Levels::ofTravis("if: 1 = 2\nscript:\n  - %C\n"))->toBe('configured')
            ->and(Levels::ofTravis("if: false\nscript:\n  - %C\n"))->toBe('configured')
            ->and(Levels::ofTravis("if: branch = master\nscript:\n  - %C\n"))->toBe('structurally-wired')
            ->and(Levels::ofTravis("if: branch = nonexistent AND type = cron\nscript:\n  - %C\n"))->toBe('structurally-wired')
            ->and(Levels::ofTravis("env:\n  global: RUN=0\nif: env(RUN) = 1\nscript:\n  - %C\n"))->toBe('configured')
            ->and(Levels::ofTravis("env:\n  global: RUN=1\nif: env(RUN) = 1\nscript:\n  - %C\n"))->toBe('structurally-wired')
            // the jobs of env: give RUN 0 or 1, never 2
            ->and(Levels::ofTravis("env:\n  - RUN=0\n  - RUN=1\nif: env(RUN) = 2\nscript:\n  - %C\n"))->toBe('configured')
            ->and(Levels::ofTravis("env:\n  - RUN=0\n  - RUN=1\nif: env(RUN) = 1\nscript:\n  - %C\n"))->toBe('structurally-wired')
            ->and(Levels::ofTravis("jobs:\n  include:\n    - name: a\n      if: 1 = 2\n      script: %C\n"))->toBe('configured')
            ->and(Levels::ofTravis("jobs:\n  include:\n    - name: a\n      env: RUN=0\n      if: env(RUN) = 1\n      script: %C\n"))->toBe('configured')
            ->and(Levels::ofTravis("jobs:\n  include:\n    - name: a\n      if: type = push\n      script: %C\n"))->toBe('structurally-wired')
            ->and(Levels::ofTravis("stages:\n  - name: test\n    if: 1 = 2\njobs:\n  include:\n    - stage: test\n      script: %C\n"))->toBe('configured')
            ->and(Levels::ofTravis("stages:\n  - name: test\n    if: branch = master\njobs:\n  include:\n    - stage: test\n      script: %C\n"))->toBe('structurally-wired');
    });
});

describe('walk: a literal if: false, by the status model alone', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('a build or an include entry with if: false does not gate, nor does a root phase no gating job takes', function () {
        $build = Entries::of('Travis CI', "if: false\nscript: vendor/bin/phpunit\n");
        // with one root job and jobs.include, "the explicit jobs completely define your build": the root script runs in an included
        // job that has none; both have one here
        $entry = Entries::of('Travis CI', "script: vendor/bin/phpunit\njobs:\n  include:\n    - if: false\n      script: vendor/bin/phpcs\n    - if: branch = main\n      script: composer lint\n");
        expect(Entries::gating($build))->toBe([])
            ->and(array_keys(Entries::nonGating($build)))->toBe(['vendor/bin/phpunit'])
            ->and(Entries::gating($entry))->toBe(['composer lint'])
            ->and(Entries::nonGating($entry)['vendor/bin/phpunit'] ?? null)->toBe('no job of jobs.include that runs by itself and gates takes this phase from the root')
            ->and(array_keys(Entries::nonGating($entry)))->toBe(['vendor/bin/phpcs', 'vendor/bin/phpunit']);
    });
});
