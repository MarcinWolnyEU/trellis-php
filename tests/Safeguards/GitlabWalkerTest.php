<?php

declare(strict_types=1);

use Trellis\Safeguards\CiConfigs;
use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\ShellMarks;
use Trellis\Tests\Safeguards\Support\Entries;
use Trellis\Tests\Safeguards\Support\Levels;

// The commands GitlabWalker reads from a .gitlab-ci.yml as gating: scripts with extends and !reference, the jobs that do not run by
// themselves or may fail, the global and default before_script, trigger jobs, and the documents and aliases of the file. A describe
// that lifts the credit gate pins what the walk gives when the status model alone decides the credit.
// No upstream test: GitlabWalker has no upstream file.

/** @return list<string> the commands read from a .gitlab-ci.yml */
function gitlabCommands(string $yaml): array
{
    return Entries::texts('.gitlab-ci.yml', 'GitLab CI', $yaml)['gating'];
}

// every test starts with an unspent YAML budget
beforeEach(fn() => ConfigText::resetBudget());

describe('walk', function () {
    test('reads script, before_script and the top-level and default before_script', function () {
        // a job without a before_script of its own runs the default one in front of its script, in the same shell
        expect(gitlabCommands(implode("\n", [
            'before_script:',
            '  - composer install',
            'default:',
            '  before_script: [composer dump-autoload]',
            'test:',
            '  before_script: echo before',
            '  script:',
            '    - vendor/bin/phpunit',
            '    - [vendor/bin/pest, [vendor/bin/psalm]]',
            'other:',
            '  script: composer lint',
        ])))->toBe(['composer install', 'composer dump-autoload', 'echo before', 'vendor/bin/phpunit', 'vendor/bin/pest', 'vendor/bin/psalm', 'composer dump-autoload', 'composer lint']);
    });

    test('does not read after_script, a script under variables, or a script map', function () {
        expect(gitlabCommands(implode("\n", [
            'variables:',
            '  script: vendor/bin/phpunit',
            'cache:',
            '  script: vendor/bin/pest',
            'test:',
            '  script:',
            '    a: vendor/bin/phpcs',
            '  after_script:',
            '    - vendor/bin/phpstan analyse',
        ])))->toBe([]);
    });

    test('reads a real job named pages and run[].script', function () {
        expect(gitlabCommands("pages:\n  script: composer docs\nbuild:\n  run:\n    - name: a\n      script: [composer lint, [composer test]]\n"))
            ->toBe(['composer docs', 'composer lint', 'composer test']);
    });

    test('reads folded commands as one and joins continuations', function () {
        expect(gitlabCommands("t:\n  script:\n    - >\n      vendor/bin/phpunit\n      --testdox\n    - |\n      composer a \\\n        b\n      composer c\n"))
            ->toBe(['vendor/bin/phpunit --testdox', 'composer a b', 'composer c']);
    });

    test('reads a hidden job only when a visible job reaches it', function () {
        expect(gitlabCommands("\n.unused:\n  script: vendor/bin/phpunit\n.base:\n  script: composer base\ntest:\n  extends: .base\n"))
            ->toBe(['composer base']);
    });

    // the same rule end to end: what the inspection makes of the check in a hidden job
    test('wires the check of a hidden job in a whole inspection only when a visible job extends it', function () {
        expect(Levels::of(['.gitlab-ci.yml' => ".test:\n  script: vendor/bin/phpunit\nlint:\n  script: echo lint\n"], 'test-script'))->toBe('absent')
            ->and(Levels::of(['.gitlab-ci.yml' => ".test:\n  script: vendor/bin/phpunit\nunit:\n  extends: .test\n"], 'test-script'))->toBe('structurally-wired');
    });

    test('follows extends lists, !reference tags, chains and cycles', function () {
        // a job that extends a job that does not exist is not read as one that gates: GitLab rejects the file
        expect(gitlabCommands(implode("\n", [
            '.a:',
            '  script: echo a',
            '  extends: .b',
            '.b:',
            '  script: echo b',
            '  extends: .a',
            '.c:',
            '  script: echo c',
            '.d:',
            '  script: echo d',
            'one:',
            '  extends: [.a, .missing]',
            'two:',
            '  script:',
            '    - !reference [.c, script]',
            '    - echo two',
            'three:',
            '  before_script: !reference [.d, script]',
        ])))->toBe(['echo c', 'echo two', 'echo d']);
    });

    test('resolves extends per key: the job\'s own value wins and a hidden script it overrides is not read', function () {
        expect(gitlabCommands(".base:\n  script: vendor/bin/phpunit\nlint:\n  extends: .base\n  script: make lint\n"))
            ->toBe(['make lint']);
        expect(gitlabCommands(".base:\n  script: vendor/bin/phpunit\n  before_script: composer install\nlint:\n  extends: .base\n  script: make lint\n"))
            ->toBe(['composer install', 'make lint']);
    });

    test('lets a later extends entry override an earlier one and replaces lists instead of merging', function () {
        $yaml = ".a:\n  script: [echo a1, echo a2]\n  before_script: echo a-before\n.b:\n  script: [echo b1]\njob:\n  extends: [.a, .b]\n";
        expect(gitlabCommands($yaml))->toBe(['echo a-before', 'echo b1']);
    });

    test('reads only the key a !reference names', function () {
        $yaml = ".s:\n  before_script: echo setup\n  script: vendor/bin/phpunit\nuse:\n  script:\n    - !reference [.s, before_script]\n    - echo go\n";
        expect(gitlabCommands($yaml))->toBe(['echo setup', 'echo go']);
    });

    test('ends a !reference that refers to its own key', function () {
        expect(gitlabCommands(".a:\n  script:\n    - !reference [.a, script]\n    - echo a\nj:\n  script: [!reference [.a, script]]\n"))->toBe(['echo a']);
    });

    test('records include as an external that costs the credit of the file, and locates an aliased command', function () {
        $entry = CiConfigs::parseYamlFile('.gitlab-ci.yml', 'GitLab CI', "include:\n  - local: x.yml\n.setup: &setup\n  - composer install\nt:\n  script: *setup\n")['entry'];
        // an include: that is not read, here because no reader of the repository is given, costs the credit of the file
        expect($entry['externals'])->toBe(['include:'])
            ->and($entry['commands'])->toBe([])
            ->and(array_column($entry['nonGating'] ?? [], 'line', 'text'))->toBe(['composer install' => 4]);
    });

    test('marks a file that does not parse with an issue and reads no command from it', function () {
        $entry = CiConfigs::parseYamlFile('.gitlab-ci.yml', 'GitLab CI', "t:\n  script: [unclosed\n")['entry'];
        expect($entry['issue'])->toStartWith('not parseable YAML')
            ->and($entry['commands'])->toBe([]);
    });
});

describe('walk: jobs that do not run by themselves or may fail', function () {
    test('skips a job with a literal when: never, when: manual or allow_failure: true', function () {
        expect(gitlabCommands(implode("\n", [
            'a:',
            '  when: never',
            '  script: vendor/bin/phpunit',
            'b:',
            '  when: manual',
            '  script: vendor/bin/pest',
            'c:',
            '  allow_failure: true',
            '  script: vendor/bin/psalm',
            'd:',
            '  when: on_success',
            '  allow_failure: false',
            '  rules:',
            '    - if: $CI',
            '  script: vendor/bin/phpcs',
            // `exit_codes:` of any value lets the job fail: php-cs-fixer exits 8
            'e:',
            '  allow_failure:',
            '    exit_codes: 137',
            '  script: vendor/bin/phpstan',
        ])))->toBe(['vendor/bin/phpcs']);
    });

    test('allow_failure in every form but false, and when: other than on_success, always or delayed, make a job non-gating', function () {
        foreach (["allow_failure: true\n", "allow_failure:\n    exit_codes: 8\n", "allow_failure:\n    exit_codes: [1, 2]\n", "when: manual\n", "when: never\n", "when: on_failure\n", "when: maybe\n"] as $key) {
            $entry = CiConfigs::parseYamlFile('.gitlab-ci.yml', 'GitLab CI', "t:\n  {$key}  script: vendor/bin/phpstan analyse\n")['entry'];
            expect($entry['commands'])->toBe([], $key);
        }
        foreach (["allow_failure: false\n", "when: on_success\n", "when: always\n", "when: delayed\n  start_in: 5 minutes\n"] as $key) {
            $entry = CiConfigs::parseYamlFile('.gitlab-ci.yml', 'GitLab CI', "t:\n  {$key}  script: vendor/bin/phpstan analyse\n")['entry'];
            expect(array_column($entry['commands'], 'text'))->toBe(['vendor/bin/phpstan analyse'], $key);
        }
    });

    test('skips a job whose rules are all manual or never, and a job that runs on failure', function () {
        $yaml = implode("\n", [
            'manual-only:',
            '  script: vendor/bin/phpunit',
            '  rules:',
            '    - if: $CI_COMMIT_BRANCH',
            '      when: manual',
            '    - when: never',
            'on-fail:',
            '  when: on_failure',
            '  script: vendor/bin/pest',
            'automatic-rule:',
            '  script: vendor/bin/phpcs',
            '  rules:',
            '    - if: $CI_COMMIT_BRANCH',
            '      when: manual',
            '    - if: $CI_PIPELINE_SOURCE == "push"',
            'plain-rule:',
            '  script: vendor/bin/psalm',
            '  rules:',
            '    - if: $CI_COMMIT_BRANCH',
            'delayed:',
            '  script: vendor/bin/phan',
            '  rules:',
            '    - when: delayed',
            '      start_in: 5 minutes',
        ]);
        expect(gitlabCommands($yaml))->toBe(['vendor/bin/phpcs', 'vendor/bin/psalm', 'vendor/bin/phan']);
    });

    test('an inherited when: manual or manual rules list skips the job too, unless the job has rules of its own', function () {
        expect(gitlabCommands(".m:\n  when: manual\nj:\n  extends: .m\n  script: vendor/bin/phpunit\n"))->toBe([])
            ->and(gitlabCommands(".m:\n  rules:\n    - when: manual\nj:\n  extends: .m\n  script: vendor/bin/phpunit\n"))->toBe([])
            ->and(gitlabCommands(".m:\n  rules:\n    - when: manual\nj:\n  extends: .m\n  rules:\n    - when: always\n  script: vendor/bin/phpunit\n"))->toBe(['vendor/bin/phpunit']);
    });
});

describe('walk: jobs that may fail, by the status model alone', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('allow_failure: {exit_codes} of any value lets the job fail', function () {
        // neither the exit code of the tool nor that of the script is known statically: php-cs-fixer exits 8, a script can `exit 137`
        $entry = Entries::of('GitLab CI', "a:\n  allow_failure:\n    exit_codes: [1]\n  script: vendor/bin/phpunit\nb:\n  allow_failure:\n    exit_codes: 2\n  script: vendor/bin/phpcs\nc:\n  allow_failure:\n    exit_codes: [137]\n  script: composer lint\nd:\n  allow_failure: false\n  script: composer test\n");
        expect(Entries::gating($entry))->toBe(['composer test'])
            ->and(array_keys(Entries::nonGating($entry)))->toBe(['vendor/bin/phpunit', 'vendor/bin/phpcs', 'composer lint']);
    });
});

describe('walk: the global and default before_script, by the status model alone', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('the global and default before_script run only when some job runs by itself', function () {
        $manual = Entries::of('GitLab CI', "before_script: composer install\ndefault:\n  before_script: composer dump-autoload\ntest:\n  when: manual\n  script: vendor/bin/phpunit\n");
        $auto = Entries::of('GitLab CI', "before_script: composer install\ntest:\n  script: vendor/bin/phpunit\n");
        $none = Entries::of('GitLab CI', "before_script: composer install\n");
        expect(Entries::gating($manual))->toBe([])
            ->and(Entries::nonGating($manual)['composer install'])->toBe('no job runs by itself')
            ->and(Entries::gating($auto))->toBe(['composer install', 'composer install', 'vendor/bin/phpunit'])
            ->and(Entries::gating($none))->toBe([]);
    });

    test('the global before_script counts only for a job that inherits it', function () {
        $global = static fn(string $jobs): array => Entries::of('GitLab CI', "before_script: composer install\ndefault:\n  before_script: composer dump-autoload\n{$jobs}");
        $cases = [
            "a:\n  before_script: echo own\n  script: vendor/bin/phpunit\n" => false,
            "a:\n  inherit:\n    default: false\n  script: vendor/bin/phpunit\n" => false,
            "a:\n  inherit:\n    default: [image]\n  script: vendor/bin/phpunit\n" => false,
            "a:\n  inherit:\n    default: [before_script]\n  script: vendor/bin/phpunit\n" => true,
            "a:\n  inherit:\n    default: true\n  script: vendor/bin/phpunit\n" => true,
            "a:\n  script: vendor/bin/phpunit\n" => true,
            "a:\n  before_script: echo own\n  script: vendor/bin/phpunit\nb:\n  script: vendor/bin/phpcs\n" => true,
            "a:\n  before_script: echo own\n  script: vendor/bin/phpunit\nb:\n  when: manual\n  script: vendor/bin/phpcs\n" => false,
            ".base:\n  before_script: echo base\na:\n  extends: .base\n  script: vendor/bin/phpunit\n" => false,
        ];
        foreach ($cases as $jobs => $inherits) {
            $entry = $global($jobs);
            expect(in_array('composer install', Entries::gating($entry), true))->toBe($inherits, $jobs)
                ->and(in_array('composer dump-autoload', Entries::gating($entry), true))->toBe($inherits, $jobs);
        }
    });
});

describe('walk: !reference with any key path and an index, by the status model alone', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    $commands = static fn(string $yaml): array => Entries::gating(CiConfigs::parseYamlFile('ci.yml', 'GitLab CI', $yaml)['entry']);
    $nonGating = static function (string $yaml): array {
        $entry = CiConfigs::parseYamlFile('ci.yml', 'GitLab CI', $yaml)['entry'];

        return array_map(static fn(array $command): string => ShellMarks::plain($command['text']), $entry['nonGating'] ?? []);
    };

    test('a named snippet, an index, a step of a nested list, before_script and after_script', function () use ($commands, $nonGating) {
        $hidden = ".s:\n  checks:\n    - vendor/bin/phpunit\n    - [vendor/bin/phpcs]\n  script:\n    - composer lint\n    - composer audit\n  nested:\n    deeper:\n      steps: [composer validate]\n";
        expect($commands($hidden . "test:\n  script:\n    - !reference [.s, checks]\n"))->toBe(['vendor/bin/phpunit', 'vendor/bin/phpcs'])
            ->and($commands($hidden . "test:\n  script:\n    - !reference [.s, script, 1]\n"))->toBe(['composer audit'])
            ->and($commands($hidden . "test:\n  script:\n    - !reference [.s, checks, 1, 0]\n"))->toBe(['vendor/bin/phpcs'])
            ->and($commands($hidden . "test:\n  script:\n    - !reference [.s, nested, deeper, steps]\n"))->toBe(['composer validate'])
            ->and($commands($hidden . "test:\n  script: x\n  before_script:\n    - !reference [.s, checks, 0]\n"))->toBe(['vendor/bin/phpunit', 'x'])
            ->and($nonGating($hidden . "test:\n  script: x\n  after_script:\n    - !reference [.s, script, 0]\n"))->toBe(['composer lint'])
            ->and($commands($hidden . "test:\n  script:\n    - !reference [.s, missing]\n    - !reference [.s, checks, 9]\n"))->toBe([]);
    });

    test('a cycle ends, and a path over the bound is not followed', function () use ($commands) {
        expect($commands(".a:\n  script:\n    - !reference [.b, script]\n.b:\n  script:\n    - !reference [.a, script]\n    - composer lint\ntest:\n  script:\n    - !reference [.a, script]\n"))->toBe(['composer lint']);
        $deep = ".d:\n  a:\n    b:\n      c:\n        d:\n          e:\n            f:\n              g:\n                - composer lint\n.e:\n  a:\n    b:\n      c:\n        d:\n          e:\n            f:\n              g:\n                h:\n                  - composer lint\n";
        expect($commands($deep . "test:\n  script:\n    - !reference [.d, a, b, c, d, e, f, g]\n"))->toBe(['composer lint'])
            ->and($commands($deep . "test:\n  script:\n    - !reference [.e, a, b, c, d, e, f, g, h]\n"))->toBe([]);
    });

    test('rules: an index names one rule', function () use ($commands) {
        $hidden = ".r:\n  rules:\n    - when: manual\n    - if: \$X\n";
        expect($commands($hidden . "test:\n  rules: !reference [.r, rules, 0]\n  script: vendor/bin/phpunit\n"))->toBe([])
            ->and($commands($hidden . "test:\n  rules: !reference [.r, rules, 1]\n  script: vendor/bin/phpunit\n"))->toBe(['vendor/bin/phpunit'])
            ->and($commands($hidden . "test:\n  rules:\n    - !reference [.r, rules, 1]\n  script: vendor/bin/phpunit\n"))->toBe(['vendor/bin/phpunit'])
            ->and($commands($hidden . "test:\n  rules: !reference [.r, rules, 7]\n  script: vendor/bin/phpunit\n"))->toBe([]);
    });
});

describe('walk: the script items of a job are one value, by the status model alone', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('a status captured in one script item is exited with in a later one', function () {
        $level = static fn(string $exit): string => Levels::of([
            'composer.json' => '{"name":"a/b"}',
            '.gitlab-ci.yml' => "test:\n  script:\n    - set +e\n    - %C || rc=\$?\n    - echo reported\n    - exit {$exit}\n",
        ]);
        expect($level('$rc'))->toBe('structurally-wired')
            ->and($level('0'))->not->toBe('structurally-wired');
    });
});

describe('walk: trigger jobs', function () {
    test('a trigger job runs no script', function () {
        $entry = CiConfigs::parseYamlFile('.gitlab-ci.yml', 'GitLab CI', "t:\n  trigger: other/project\n  script: vendor/bin/phpstan analyse\n")['entry'];
        expect($entry['commands'])->toBe([])
            ->and($entry['nonGating'][0]['why'] ?? null)->toBe('trigger: makes the job a trigger job, which runs no script')
            ->and($entry['externals'])->toBe(['trigger: project']);
    });

    test('a child pipeline and a downstream project are recorded, never followed', function () {
        $yaml = "child:\n  trigger:\n    include: ci/php.yml\nproject:\n  trigger:\n    project: group/other\nshort:\n  trigger: group/short\nplain:\n  script: echo ok\n";
        $entry = CiConfigs::parseYamlFile('.gitlab-ci.yml', 'GitLab CI', $yaml)['entry'];
        expect($entry['externals'])->toBe(['trigger: include', 'trigger: project']);
        expect(Levels::result(['.gitlab-ci.yml' => $yaml], 'ci-pipeline')['notes'])->toContain('.gitlab-ci.yml: trigger: include is not followed');
    });
});

describe('walk: documents and aliases', function () {
    test('reads the configuration document after a spec header document', function () {
        $spec = "spec:\n  inputs:\n    php:\n      default: '8.3'\n---\ntest:\n  script:\n    - vendor/bin/phpunit\n";
        expect(Levels::of(['.gitlab-ci.yml' => $spec], 'test-script'))->toBe('structurally-wired')
            ->and(Levels::of(['.gitlab-ci.yml' => "---\ntest:\n  script: vendor/bin/pest\n"], 'test-script'))->toBe('structurally-wired');
    });

    test('does not read several documents of any other provider', function () {
        $pipeline = Levels::result(['.travis.yml' => "script: vendor/bin/phpunit\n---\nscript: vendor/bin/pest\n"], 'ci-pipeline');
        expect($pipeline['evidence'])->toBe('unknown')
            ->and($pipeline['notes'])->toContain('several YAML documents');
    });

    test('reads a file with far more collection aliases than the parser default of 128', function () {
        $yaml = ".setup: &setup\n  - composer install\n";
        for ($i = 0; $i < 300; $i++) {
            $yaml .= "job{$i}:\n  before_script: *setup\n  script: echo {$i}\n";
        }
        $yaml .= "unit:\n  script: vendor/bin/phpunit\n";
        expect(Levels::of(['.gitlab-ci.yml' => $yaml], 'test-script'))->toBe('structurally-wired');
    });

    test('names the alias limit in the note of ci-pipeline when a file exceeds it', function () {
        $yaml = ".setup: &setup\n  - composer install\n";
        for ($i = 0; $i <= ConfigText::MAX_YAML_ALIASES; $i++) {
            $yaml .= "j{$i}:\n  script: *setup\n";
        }
        $pipeline = Levels::result(['.gitlab-ci.yml' => $yaml], 'ci-pipeline');
        expect(strlen($yaml))->toBeLessThan(1048576)
            ->and($pipeline['evidence'])->toBe('unknown')
            ->and($pipeline['notes'])->toContain('too many YAML aliases (the limit is ' . ConfigText::MAX_YAML_ALIASES . ')');
    });
});
