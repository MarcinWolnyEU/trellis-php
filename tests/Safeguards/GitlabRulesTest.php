<?php

declare(strict_types=1);

use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\GitlabRules;
use Trellis\Tests\Safeguards\Support\Entries;
use Trellis\Tests\Safeguards\Support\Levels;

// The rules of a GitLab job and of workflow: (read in order, the first that matches decides), a rules: that is a !reference, a job
// that needs a job that does not run by itself, and the if: of a rule with the variables of the file as constants. The describes
// that lift the credit gate pin the commands of the file that gate and those that do not, with the reason, as the status model
// alone gives them; the last describe reads the level of a whole inspection.
// No upstream test: GitlabRules has no upstream file.

// every test starts with an unspent YAML budget
beforeEach(fn() => ConfigText::resetBudget());

describe('rules are read in order, the first that matches decides', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    $job = static fn(string $rules): array => Entries::of('GitLab CI', "a:\n  rules:\n{$rules}  script: vendor/bin/phpunit\n");

    test('job: a rule after the first unconditional one is never reached', function () use ($job) {
        $cases = [
            "    - when: never\n    - if: \$X\n" => false,
            "    - when: manual\n    - if: \$X\n" => false,
            "    - when: never\n    - when: always\n" => false,
            "    - if: \$X\n      when: never\n    - when: on_success\n" => true,
            "    - if: \$X\n    - when: never\n" => true,
            "    - if: \$X\n      when: manual\n    - when: never\n" => false,
            "    - if: \$X\n      when: manual\n    - changes: [src/**]\n" => true,
            "    - exists: [composer.json]\n      when: never\n    - if: \$Y\n" => true,
            "    - when: on_success\n    - when: never\n" => true,
            "    - when: delayed\n      start_in: 5 minutes\n" => true,
            "    - when: on_failure\n" => false,
            "    - if: \$X\n      when: on_failure\n    - when: always\n" => true,
            "    - if: \$X\n      when: manual\n    - if: \$Y\n      when: never\n" => false,
        ];
        foreach ($cases as $rules => $gates) {
            $entry = $job($rules);
            expect(Entries::gating($entry) === ['vendor/bin/phpunit'])->toBe($gates, $rules);
        }
        $empty = Entries::of('GitLab CI', "a:\n  rules: []\n  script: vendor/bin/phpunit\n");
        expect(Entries::gating($empty))->toBe([]);
    });

    test('workflow: the same reading, so an unconditional never ends it', function () {
        $workflow = static fn(string $rules): array => Entries::of('GitLab CI', "workflow:\n  rules:\n{$rules}job:\n  script: vendor/bin/phpunit\n");
        $cases = [
            "    - when: never\n    - if: \$X\n" => false,
            "    - when: never\n    - when: always\n" => false,
            "    - if: \$X\n      when: never\n    - when: always\n" => true,
            "    - if: \$X\n    - when: never\n" => true,
            "    - if: \$X\n      when: never\n    - if: \$Y\n      when: never\n" => false,
            "    - when: always\n    - when: never\n" => true,
        ];
        foreach ($cases as $rules => $creates) {
            expect(Entries::gating($workflow($rules)) === ['vendor/bin/phpunit'])->toBe($creates, $rules);
        }
        expect(Entries::nonGating($workflow("    - when: never\n    - if: \$X\n"))['vendor/bin/phpunit'])->toContain('never creates the pipeline');
    });

    test('workflow: rules whose every rule is when: never creates no pipeline, any other rule can', function () {
        $jobs = "job:\n  script: vendor/bin/phpunit\nbefore_script: composer install\n";
        $never = Entries::of('GitLab CI', "workflow:\n  rules:\n    - if: \$X\n      when: never\n    - when: never\n" . $jobs);
        $open = Entries::of('GitLab CI', "workflow:\n  rules:\n    - if: \$X\n      when: never\n    - when: always\n" . $jobs);
        $referenced = Entries::of('GitLab CI', ".no:\n  rules:\n    - when: never\nworkflow:\n  rules: !reference [.no, rules]\n" . $jobs);
        $unresolved = Entries::of('GitLab CI', "workflow:\n  rules: !reference [.nope, rules]\n" . $jobs);
        expect(Entries::gating($never))->toBe([])
            ->and(Entries::nonGating($never)['vendor/bin/phpunit'])->toContain('never creates the pipeline')
            // the global before_script is also read in front of the script of the job that takes it
            ->and(Entries::gating($open))->toBe(['composer install', 'vendor/bin/phpunit', 'composer install'])
            ->and(Entries::gating($referenced))->toBe([])
            ->and(Entries::gating($unresolved))->toBe([])
            ->and(Entries::nonGating($unresolved)['vendor/bin/phpunit'])->toContain('workflow:rules could not be resolved');
    });
});

describe('a rules: that is a !reference', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('rules: !reference [.manual, rules] takes the rules of that job', function () {
        $hidden = ".manual:\n  rules:\n    - when: manual\n";
        $entry = Entries::of('GitLab CI', $hidden . "a:\n  rules: !reference [.manual, rules]\n  script: vendor/bin/phpunit\nb:\n  rules:\n    - !reference [.manual, rules]\n  script: vendor/bin/phpcs\nc:\n  rules:\n    - if: \$CI_COMMIT_BRANCH\n    - !reference [.manual, rules]\n  script: composer lint\n");
        expect(Entries::gating($entry))->toBe(['composer lint'])
            ->and(array_keys(Entries::nonGating($entry)))->toBe(['vendor/bin/phpunit', 'vendor/bin/phpcs']);
    });

    test('!reference with any key path, a bounded number of steps', function () {
        $hidden = ".x:\n  custom:\n    - when: manual\n  nested:\n    auto:\n      - if: \$X\n    deeper:\n      - if: \$X\n        when: never\n      - when: manual\n  open:\n    - if: \$X\n  loop: !reference [.x, loop]\n";
        $cases = [
            'rules: !reference [.x, custom]' => false,
            'rules: !reference [.x, nested, deeper]' => false,
            'rules: !reference [.x, nested, auto]' => true,
            'rules: !reference [.x, open]' => true,
            'rules: !reference [.x, missing]' => false,
            'rules: !reference [.x, nested, nope]' => false,
            'rules: !reference [.x, loop]' => false,
            'rules: !reference [.x, custom, 0]' => false,
            "rules:\n    - !reference [.x, open]\n    - when: never" => true,
        ];
        foreach ($cases as $rules => $gates) {
            $entry = Entries::of('GitLab CI', $hidden . "a:\n  {$rules}\n  script: vendor/bin/phpunit\n");
            expect(Entries::gating($entry) === ['vendor/bin/phpunit'])->toBe($gates, $rules);
        }
        $entry = Entries::of('GitLab CI', $hidden . "a:\n  rules: !reference [.x, missing]\n  script: vendor/bin/phpunit\n");
        expect(Entries::nonGating($entry)['vendor/bin/phpunit'])->toContain('could not be resolved');
    });

    test('a !reference that cannot be resolved makes the job non-gating', function () {
        $entry = Entries::of('GitLab CI', "a:\n  rules: !reference [.missing, rules]\n  script: vendor/bin/phpunit\nb:\n  rules:\n    - !reference [.hidden, script]\n  script: vendor/bin/phpcs\n.hidden:\n  script: x\nc:\n  rules: !reference [c, rules]\n  script: composer lint\n");
        expect(Entries::gating($entry))->toBe([])
            ->and(array_keys(Entries::nonGating($entry)))->toBe(['vendor/bin/phpunit', 'vendor/bin/phpcs', 'composer lint'])
            ->and(Entries::nonGating($entry)['vendor/bin/phpunit'])->toContain('could not be resolved');
    });
});

describe('a job that needs a job that does not run by itself', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('needs a manual job, directly or through a job, and needs a job that runs', function () {
        $entry = Entries::of('GitLab CI', "gate:\n  when: manual\n  script: vendor/bin/phpunit\nwaits:\n  needs: [gate]\n  script: vendor/bin/phpcs\nlater:\n  needs:\n    - job: waits\n  script: composer lint\nfree:\n  script: composer test\nafter:\n  needs: [free]\n  script: composer audit\n");
        expect(Entries::gating($entry))->toBe(['composer test', 'composer audit'])
            ->and(array_keys(Entries::nonGating($entry)))->toBe(['vendor/bin/phpunit', 'vendor/bin/phpcs', 'composer lint'])
            ->and(Entries::nonGating($entry)['vendor/bin/phpcs'])->toContain('does not run by itself');
    });

    test('a needs cycle ends', function () {
        $entry = Entries::of('GitLab CI', "a:\n  needs: [b]\n  script: vendor/bin/phpunit\nb:\n  needs: [a]\n  script: vendor/bin/phpcs\n");
        expect(Entries::gating($entry))->toBe(['vendor/bin/phpunit', 'vendor/bin/phpcs']);
    });
});

describe('the if: of a rule, with the variables of the file as constants', function () {
    test('the rules are read in order: a rule that cannot match is skipped, one that always matches ends the reading', function () {
        // `GitlabRules::never()` takes the job, its rules and the scope of its conditions, and reads the rules in one world at a time
        $scope = ['cells' => [['SKIP' => '1']], 'top' => ['SKIP' => '1'], 'workflow' => null];
        $auto = static fn(array $rules): bool => GitlabRules::never([], $rules, $scope) === null;
        expect($auto([['if' => '$SKIP != "1"']]))->toBeFalse()
            ->and($auto([['if' => '$SKIP == "1"']]))->toBeTrue()
            ->and($auto([['if' => '$SKIP != "1"'], ['if' => '$CI_COMMIT_BRANCH']]))->toBeTrue()
            ->and($auto([['if' => '$SKIP == "1"', 'when' => 'never'], ['when' => 'on_success']]))->toBeFalse()
            ->and($auto([['if' => '$SKIP == "0"', 'when' => 'never'], ['when' => 'on_success']]))->toBeTrue()
            ->and($auto([['if' => '$SKIP == "1"', 'changes' => ['src/**'], 'when' => 'never'], ['when' => 'on_success']]))->toBeTrue()
            ->and($auto([['if' => '$SKIP != "1"', 'exists' => ['x']], ['when' => 'manual']]))->toBeFalse()
            ->and($auto([['if' => '$OTHER', 'when' => 'never'], ['if' => '$SKIP']]))->toBeTrue()
            // the same variable in two rules is one value: the second rule matches only where the first one did
            ->and($auto([['if' => '$OTHER', 'when' => 'never'], ['if' => '$OTHER']]))->toBeFalse()
            ->and($auto([['if' => '$OTHER == "a"', 'when' => 'never'], ['if' => '$OTHER =~ /^a$/']]))->toBeFalse()
            ->and($auto([['if' => '$OTHER == "a"', 'when' => 'never'], ['if' => '$OTHER =~ /^a/']]))->toBeTrue()
            ->and($auto([['if' => '$SKIP == "1"', 'needs' => ['x']]]))->toBeFalse()
            ->and(GitlabRules::never([], [['if' => '$SKIP != "1"']], $scope))->toContain('with the variables the file sets')
            ->and(GitlabRules::never([], [['when' => 'manual']], $scope))->toStartWith('no pipeline the file allows adds the job by itself')
            ->and(GitlabRules::never([], [], $scope))->toBe('rules: is empty, so the job never runs')
            ->and(GitlabRules::never([], [['if' => '$X =~ /(?!a)b/']], $scope))->toStartWith('a condition (rules: if, only: variables, workflow: rules) is in a form that is not evaluated')
            ->and(GitlabRules::noPipeline([['if' => '$X', 'when' => 'never'], ['if' => '$X']], []))->toBe('workflow:rules never creates the pipeline')
            ->and(GitlabRules::noPipeline([['if' => '$X', 'when' => 'never'], ['when' => 'always']], []))->toBeNull()
            ->and(GitlabRules::allowFailure([['if' => '$X'], ['allow_failure' => ['exit_codes' => 8]]]))->toBe('rules: allow_failure')
            ->and(GitlabRules::allowFailure([['allow_failure' => false]]))->toBeNull();
    });

    test('a job that a variable of the file, or an only: or except: that leaves no pipeline, switches off does not gate', function () {
        $skip = "variables:\n  SKIP_PHPSTAN: \"1\"\n";
        expect(Levels::ofGitlabJob('%C', "  rules:\n    - if: \$SKIP_PHPSTAN != \"1\"\n", $skip))->toBe('configured')
            ->and(Levels::ofGitlabJob('%C', "  rules:\n    - if: \$SKIP_PHPSTAN != \"1\"\n", "variables:\n  SKIP_PHPSTAN: \"0\"\n"))->toBe('structurally-wired')
            ->and(Levels::ofGitlabJob('%C', "  rules:\n    - if: \$SKIP_PHPSTAN != \"1\"\n"))->toBe('structurally-wired')
            ->and(Levels::ofGitlabJob('%C', "  variables:\n    SKIP_PHPSTAN: \"1\"\n  rules:\n    - if: \$SKIP_PHPSTAN != \"1\"\n"))->toBe('configured')
            ->and(Levels::ofGitlabJob('%C', "  variables:\n    SKIP_PHPSTAN: \"0\"\n  rules:\n    - if: \$SKIP_PHPSTAN != \"1\"\n", $skip))->toBe('structurally-wired')
            ->and(Levels::ofGitlabJob('%C', "  extends: .base\n  rules:\n    - if: \$SKIP_PHPSTAN != \"1\"\n", ".base:\n  variables:\n    SKIP_PHPSTAN: \"1\"\n"))->toBe('configured')
            ->and(Levels::ofGitlabJob('%C', "  rules:\n    - if: \$SKIP_PHPSTAN == \"1\"\n      when: never\n    - when: on_success\n", $skip))->toBe('configured')
            ->and(Levels::ofGitlabJob('%C', "  rules:\n    - if: '\"1\" == \"2\"'\n"))->toBe('configured')
            ->and(Levels::ofGitlabJob('%C', "  except:\n    variables:\n      - \$DISABLE_PHPSTAN == \"1\"\n", "variables:\n  DISABLE_PHPSTAN: 1\n"))->toBe('configured')
            ->and(Levels::ofGitlabJob('%C', "  except:\n    variables:\n      - \$DISABLE_PHPSTAN == \"1\"\n", "variables:\n  DISABLE_PHPSTAN: 0\n"))->toBe('structurally-wired')
            ->and(Levels::ofGitlabJob('%C', "  only:\n    variables:\n      - \$RUN == \"1\"\n", "variables:\n  RUN: \"0\"\n"))->toBe('configured')
            ->and(Levels::ofGitlabJob('%C', "  only:\n    variables:\n      - \$RUN == \"1\"\n      - \$CI_COMMIT_TAG\n", "variables:\n  RUN: \"0\"\n"))->toBe('structurally-wired')
            ->and(Levels::ofGitlabJob('%C', "  only: []\n"))->toBe('configured')
            ->and(Levels::ofGitlabJob('%C', "  only:\n    refs: []\n"))->toBe('configured')
            ->and(Levels::ofGitlabJob('%C', "  except: [branches, tags, merge_requests]\n"))->toBe('configured')
            ->and(Levels::ofGitlabJob('%C', "  except: [branches, tags]\n"))->toBe('configured')
            ->and(Levels::ofGitlabJob('%C', "  only: [merge_requests]\n  except: [merge_requests]\n"))->toBe('configured')
            ->and(Levels::ofGitlabJob('%C', "  except: [branches]\n"))->toBe('structurally-wired')
            ->and(Levels::ofGitlabJob('%C', "  only: [main]\n  except: [branches]\n"))->toBe('structurally-wired')
            ->and(Levels::ofGitlabJob('%C', "  only: [branches]\n  except: [main]\n"))->toBe('structurally-wired');
    });

    test('a constant workflow: rules: creates no pipeline, and a variable a rule sets is no constant', function () {
        expect(Levels::ofGitlabJob('%C', '', "workflow:\n  rules:\n    - if: '\"a\" == \"b\"'\n"))->toBe('configured')
            ->and(Levels::ofGitlabJob('%C', '', "variables:\n  RUN: \"0\"\nworkflow:\n  rules:\n    - if: \$RUN == \"1\"\n"))->toBe('configured')
            ->and(Levels::ofGitlabJob('%C', '', "variables:\n  RUN: \"1\"\nworkflow:\n  rules:\n    - if: \$RUN == \"1\"\n"))->toBe('structurally-wired')
            // a variable a workflow: rule sets has a value that is not read in the conditions of a job, and a value with a `$` in it is not
            // read either: both cost the credit of the job
            ->and(Levels::ofGitlabJob('%C', "  rules:\n    - if: \$RUN == \"1\"\n", "variables:\n  RUN: \"0\"\nworkflow:\n  rules:\n    - if: \$CI_COMMIT_TAG\n      variables:\n        RUN: \"1\"\n    - when: always\n"))->toBe('configured')
            ->and(Levels::ofGitlabJob('%C', "  rules:\n    - if: \$CI_COMMIT_TAG\n      variables:\n        RUN: \"1\"\n    - if: \$RUN == \"1\"\n", "variables:\n  RUN: \"0\"\n"))->toBe('structurally-wired')
            ->and(Levels::ofGitlabJob('%C', "  inherit:\n    variables: false\n  rules:\n    - if: \$RUN == \"1\"\n", "variables:\n  RUN: \"0\"\n"))->toBe('structurally-wired')
            ->and(Levels::ofGitlabJob('%C', "  rules:\n    - if: \$RUN == \"1\"\n", "variables:\n  RUN: \$OTHER\n"))->toBe('configured')
            ->and(Levels::ofGitlabJob('%C', "  rules:\n    - if: \$RUN == \"1\"\n", "variables:\n  RUN:\n    value: \"0\"\n    description: run it\n"))->toBe('configured');
    });
});
