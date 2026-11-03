<?php

declare(strict_types=1);

use Trellis\Tests\Safeguards\Support\Levels;
use Trellis\Tests\Safeguards\Support\Steps;

// No upstream test: what may stand in front of a check that is still credited. A test is a guard only when it can hold (`GrammarTests`)
// and asks about the project, not about the CI; at most one test stands on the way to a check; a `cd` is a guard only into a literal
// directory of the checkout. And `cs2pr`, the reporter after a check in a pipe, which keeps the credit only when it reads the pipe.

describe('a test is a guard only when it can hold', function () {
    foreach ([
        '[ "$PHP_VERSION" -ge 8 ]', '[ "$PHP_VERSION" -lt 9 ]', '[ "$SKIP" -eq 1 ]', '[ "$SKIP" -ne 0 ]', '[ "$SKIP" -le -1 ]', '[ 1 -eq "$SKIP" ]', '[ "$PHP_VERSION" = 8.3 ]', '[ "$PHP_VERSION" != 8.1 ]',
        '[[ $SKIP -eq 1 ]]', '[ -f composer.json ]', '[ -s composer.json ]', '[ -r composer.json ]', '[ -e composer.json ]', '[ -d src ]', '[ -d build/ ]', '[ -e build/ ]', '[ -r build/ ]', '[ -e src/ ]',
        '[ -d src/Foo/ ]', '[ -d src/Foo ]', '[ -f src/a.php ]', '[ -e src/Foo ]', '[ -x vendor/bin/phpstan ]', '[ -f vendor/bin/phpstan ]', '[ ! -f composer.json ]', '[ ! -d build/ ]', 'test -d src',
    ] as $k => $test) {
        test("credits ({$k}) {$test} as a guard", function () use ($test) {
            expect(Steps::wiredInGithub($test . " && %C\necho done"))->toBeTrue();
        });
    }

    foreach ([
        // an integer operator with a literal that is no integer: an error, and false, in every environment
        '[ "$PHP_VERSION" -ge 8.1 ]', '[ "$PHP_VERSION" -eq 8.3 ]', 'test "$PHP" -ne x', '[ "$DB" -eq mysql ]', '[ "$SKIP" -eq 01 ]', '[ "$SKIP" -eq 0x1 ]', '[ "$SKIP" -ne 99999999999999999999 ]',
        '[ "$SKIP" -eq +1 ]', '[ "$SKIP" -eq " 1" ]', '[ "$SKIP" -eq 1.0 ]', '[ x -eq "$SKIP" ]', '[[ $SKIP -eq 08 ]]', '[[ $PHP_VERSION -ge 8.1 ]]', '[[ $DB -eq mysql ]]', '[ "$SKIP" -eq "" ]', '[ "$SKIP" -eq 1e0 ]',
        // a file test of a path of the other kind, or with a slash at the end
        '[ -f build/ ]', '[ -s build/ ]', '[ -x build/ ]', '[[ -L src/ ]]', '[ -L src ]', '[ -h src ]', '[ -f src ]', '[ -s src ]', '[ -x src ]', '[ -w src ]', '[ -d composer.json ]', '[ -x composer.json ]',
        '[ -w composer.json ]', '[ -L composer.json ]', '[ -f composer.json/ ]', '[ -e composer.json/ ]', '[ -d vendor/bin/phpstan ]', '[ -L vendor/bin/phpstan ]', '[ -h vendor/bin/phpstan ]', '[ -x vendor/bin/ ]',
        '[ -f src/a.php/ ]', '[ -d src/a.php ]', '[ -f src/Foo ]', '[ -s tests/unit ]', 'test -f build/', '[[ -f build/ ]]', '[ ! -L src ]', '[ -b src ]', '[ -p src ]', '[ -S src ]', '[ -t 1 ]', '[ -O composer.json ]', '[ -N composer.json ]', '[ -k src ]',
        // a comparison of literals, and a test of nothing
        '[ 1 = 1 ]', '[ a != b ]', '[ 1 -eq 1 ]', '[ -n x ]', '[ -z "" ]', '[ "$A" = "$B" ]',
        // `-n` of a word without quotes holds for an empty value too; and a test with a `!` in front of an order
        '[ -n $SKIP ]', 'test -n $SKIP', '[ ! -n $SKIP ]', 'test ! $SKIP -ne true', 'test ! "$SKIP" -ne 8.1',
        // … and a test that holds only when the installed tools are missing
        '[ ! -e vendor/bin/phpstan ]', '[ ! -x vendor/bin/phpstan ]', '[ ! -d vendor ]', 'test ! -f vendor/autoload.php',
    ] as $k => $test) {
        test("credits nothing behind ({$k}) {$test}", function () use ($test) {
            // (in the middle of a script; at its end, where a list that fails is the status of the script; and at the end of a branch that a guard skips)
            expect(Steps::wiredInShells($test . " && %C\necho done"))->toBe(Steps::NOT_WIRED)
                ->and(Steps::wiredInShells('if ' . $test . "; then %C; fi\necho done"))->toBe(Steps::NOT_WIRED)
                ->and(Steps::wiredInShells($test . ' && %C'))->toBe(Steps::NOT_WIRED)
                ->and(Steps::wiredInShells('if [ -n "$CI" ]; then ' . $test . ' && %C; fi'))->toBe(Steps::NOT_WIRED)
                ->and(Steps::wiredInShells("if [ -f artisan ]; then\n  echo x\nelse\n  " . $test . " && %C\nfi"))->toBe(Steps::NOT_WIRED);
        });
    }

    test('credits no check in the arms after a test of a file under vendor/, which run without the installed tools', function () {
        expect(Steps::wiredInShells("if [ -e vendor/bin/phpstan ]; then echo x; else %C; fi\necho done"))->toBe(Steps::NOT_WIRED)
            ->and(Steps::wiredInShells("if [ -x vendor/bin/phpstan ]; then echo x; elif [ -n \"\$CI\" ]; then %C; fi\necho done"))->toBe(Steps::NOT_WIRED)
            ->and(Steps::wiredInShells("[ -e vendor/bin/phpstan ] || %C\necho done"))->toBe(Steps::NOT_WIRED)
            // the check where the tool is, and a copy of it in every branch, are credited
            ->and(Steps::wiredInGithub("if [ -x vendor/bin/phpstan ]; then %C; else echo skip; fi\necho done"))->toBeTrue()
            ->and(Steps::wiredInGithub("if [ -x vendor/bin/phpstan ]; then %C; else %C --no-progress; fi\necho done"))->toBeTrue()
            ->and(Steps::wiredInGithub("if [ -f composer.json ]; then echo x; else %C; fi\necho done"))->toBeTrue()
            ->and(Steps::wiredInGithub("if [ -n \"\$SKIP\" ]; then echo x; else %C; fi\necho done"))->toBeTrue()
            ->and(Steps::wiredInGithub("[[ -n \$SKIP ]] && %C\necho done"))->toBeTrue()
            ->and(Steps::wiredInGithub("[ -z \$SKIP ] && %C\necho done"))->toBeTrue()
            // a plain command in front of the check at the end of a script still gates with it
            ->and(Steps::wiredInGithub('composer install && %C'))->toBeTrue();
    });
});

describe('the variables of a CI are not a guard on the project', function () {
    foreach (['GITHUB_REF', 'GITHUB_EVENT_NAME', 'GITHUB_REF_NAME', 'GITHUB_REPOSITORY_OWNER', 'GITHUB_ACTIONS', 'CI_COMMIT_REF_NAME', 'CI_COMMIT_BRANCH', 'CI_MERGE_REQUEST_ID', 'CI_PIPELINE_SOURCE', 'GITLAB_CI', 'TRAVIS_BRANCH', 'BUILD_NUMBER', 'JOB_NAME', 'JENKINS_URL', 'RUNNER_OS', 'CIRCLE_BRANCH', 'CIRCLECI', 'BITBUCKET_BRANCH', 'SEMAPHORE_GIT_BRANCH', 'DRONE_BRANCH', 'BUILDKITE_BRANCH', 'TEAMCITY_VERSION', 'APPVEYOR', 'CONTINUOUS_INTEGRATION', 'CI', 'HOME', 'USER', 'PWD', 'PATH', 'SHELL', 'HOSTNAME', 'RANDOM', 'UID', 'BASH_VERSION', 'OSTYPE'] as $k => $name) {
        test("leaves ({$k}) a check behind a test of {$name} configured", function () use ($name) {
            expect(Steps::wiredInShells("[ -z \"\${$name}\" ] && %C\necho done")[0])->toBeFalse();
        });
    }

    test('credits a check behind a variable of the project or of a matrix', function () {
        foreach (['SKIP', 'PHP_VERSION', 'DB', 'COVERAGE', 'RUN_PHPSTAN', 'MODE', 'MATRIX_PHP', 'LINT'] as $name) {
            expect(Steps::wiredInShells("[ -n \"\${$name}\" ] && %C\necho done")[0])->toBeTrue($name);
        }
    });

    test('a lower-case name is the script\'s own: a test of it is no guard', function () {
        foreach (['out', 'rc', 'status', 'x'] as $name) {
            expect(Steps::wiredInBashShells(Steps::withCheck("[ -n \"\${$name}\" ] && %C\necho done")))->toBe([false, false, false], $name);
        }
    });
});

describe('at most one test of the environment stands in front of a check', function () {
    test('credits nothing behind two tests in a row: they may be true together nowhere', function () {
        foreach (["[ -f composer.json ] && [ -d src ] && %C\necho done", "[ -n \"\$SKIP\" ] && exit 0\n[ -n \"\$LINT\" ] && exit 0\n%C", "if [ -f x ]; then\n  if [ -d src ]; then\n    %C\n  fi\nfi"] as $template) {
            expect(Steps::wiredInBashShells(Steps::withCheck($template)))->toBe([false, false, false], $template);
        }
        // a copy that no test decides keeps the kind credited, whatever the other copies are behind
        expect(Steps::wiredInGithub("%C\n[ -f composer.json ] && [ -d src ] && %C --other\necho done"))->toBeTrue();
    });

    test('counts a statement that may leave the script as one more test on the way to every check after it', function () {
        foreach ([
            "[ \"\$PHP\" ] && exit 3\nif [ \"\$PHP\" ]; then\n  %C\nfi", "[ -f composer.json ] || exit 1\n[ -n \"\$X\" ] && %C",
            "if [ -n \"\$SKIP\" ]; then exit 3; fi\n[ -n \"\$SKIP\" ] && %C\necho done", "if [ -z \"\$SKIP\" ]; then exit 3; fi\n[ -z \"\$SKIP\" ] && %C\necho done",
            "[ -n \"\$SKIP\" ] && true && exit 3\n[ -n \"\$SKIP\" ] && %C\necho done", "if [ -n \"\$SKIP\" ]; then echo x; exit 3; fi\nif [ -n \"\$SKIP\" ]; then %C; fi",
            "if [ -f composer.json ]; then exit 3; fi\n[ -f composer.json ] && %C\necho done", "if [ -n \"\$SKIP\" ]; then :; else exit 3; fi\n[ -z \"\$SKIP\" ] && %C\necho done",
            "if [ -n \"\$SKIP\" ]; then true || exit 3; fi\n[ -n \"\$SKIP\" ] && %C\necho done", "if [ -n \"\$SKIP\" ]; then if [ -n \"\$DB\" ]; then exit 3; fi; fi\n[ -n \"\$SKIP\" ] && %C\necho done",
            "for x in 1; do [ -n \"\$SKIP\" ] && exit 3; done\n[ -n \"\$SKIP\" ] && %C\necho done", "true || exit 3\n[ -n \"\$SKIP\" ] && %C\necho done",
            "[ -n \"\$SKIP\" ] && { echo x; exit 3; }\n[ -n \"\$SKIP\" ] && %C\necho done", "[ -n \"\$SKIP\" ] && exit 3\n[ -n \"\$SKIP\" ] && %C\necho done",
        ] as $template) {
            expect(Steps::wiredInShells($template))->toBe(Steps::NOT_WIRED, $template);
        }
        // (with no other test on the way the check stays credited when the exit fails the step; an `exit 0` passes without the check)
        expect(Steps::wiredInGithub("if [ -n \"\$SKIP\" ]; then exit 3; fi\n%C"))->toBeTrue()
            ->and(Steps::wiredInGithub("[ -n \"\$SKIP\" ] && exit 3\n%C"))->toBeTrue()
            ->and(Steps::wiredInGithub("[ \"\$PHP\" ] && exit 3\n%C"))->toBeTrue()
            ->and(Steps::wiredInGithub("[ -f composer.json ] || exit 1\n%C"))->toBeTrue()
            ->and(Steps::wiredInGithub("%C || exit 1\n[ -n \"\$SKIP\" ] && %C --other\necho done"))->toBeTrue()
            ->and(Steps::wiredInGithub("if [ -n \"\$SKIP\" ]; then exit 0; fi\n%C"))->toBeFalse();
    });
});

describe('a cd out of the checkout, and a path guard after a cd', function () {
    foreach (['cd src && %C', 'cd "src" && %C', "cd 'tests' && %C", 'cd ./src && %C', 'cd src/ && %C', 'cd -- src && %C', 'cd src/Foo && %C'] as $k => $template) {
        test("credits ({$k}) `{$template}` (a literal directory of the checkout) as a guard", function () use ($template) {
            expect(Steps::wiredInShells($template . "\necho done")[0])->toBeTrue();
        });
    }

    foreach (['cd .. && %C', 'cd ../src && %C', 'cd src/.. && %C', 'cd "$HOME" && %C', 'cd $HOME && %C', 'cd - && %C', 'cd ~ && %C', 'cd /tmp && %C', 'cd && %C', 'cd "$X" && %C', 'cd src/* && %C'] as $k => $template) {
        test("leaves ({$k}) `{$template}` configured: the directory is not one the checkout has", function () use ($template) {
            expect(Steps::wiredInShells($template . "\necho done"))->toBe(Steps::NOT_WIRED);
        });
    }

    test('reads no path or cd guard after any cd, and no second cd', function () {
        foreach ([
            "cd ..\n[ -f composer.json ] && %C\necho done", "cd ..\nif [ -d src ]; then\n  %C\nfi", "cd \"\$HOME\"\ncd build && %C\necho done", "cd ..\ncd src/ && %C\necho done",
            "cd src\n[ -f composer.json ] && %C\necho done", "cd src\ncd tests && %C\necho done", "cd src\nif [ -f composer.json ]; then %C; fi\necho done", "cd src\ntest -d tests && %C\necho done",
        ] as $template) {
            expect(Steps::wiredInShells($template)[0])->toBeFalse($template);
        }
    });

    test('keeps a check after a cd to a variable or to the parent credited when nothing guards it (a check that cannot be found fails the step)', function () {
        expect(Steps::wiredInShells("cd \"\$DIR\"\n%C")[0])->toBeTrue()
            ->and(Steps::wiredInShells("cd ..\n%C")[0])->toBeTrue()
            ->and(Steps::wiredInShells("cd /tmp\n%C")[0])->toBeFalse();
    });
});

describe('cs2pr is the reporter of a check only when it reads the pipe', function () {
    test('credits the stage before cs2pr when cs2pr reads the pipe: no file, no redirection, no option that lets errors pass', function () {
        foreach (['%C | cs2pr', '%C | cs2pr --colorize', '%C | cs2pr --prepend-filename', '%C | vendor/bin/cs2pr --prepend-filename'] as $template) {
            expect(Steps::wiredInGithub($template))->toBeTrue($template);
        }
        foreach (['%C | cs2pr report.xml', '%C | cs2pr --colorize report.xml', '%C | cs2pr x y', '%C | cs2pr a.xml b.xml', '%C | cs2pr < /dev/null', '%C | cs2pr < list.txt', '%C | cs2pr 2>&1',
            '%C | cs2pr > out', '%C | cs2pr -', '%C | cs2pr /dev/stdin', '%C | cs2pr --graceful-warnings', '%C | cs2pr --errors-as-warnings', '%C | cs2pr --unknown',
            '%C | vendor/bin/cs2pr report.xml', "%C | cs2pr <<< ''"] as $template) {
            expect(Steps::wiredInGithub($template))->toBeFalse($template);
        }
    });

    test('credits the stage before cs2pr only while its output goes down the pipe', function () {
        foreach (['2>&1 |', '2>/dev/null |', '2> err.txt |'] as $tail) {
            expect(Steps::wiredInShells("%C $tail cs2pr")[0])->toBeTrue($tail);
        }
        foreach (['&> log |', '> log |', '>&2 |', '2>&1 >/dev/null |', '1>log |', '2>log 1>&2 |'] as $tail) {
            expect(Steps::wiredInShells("%C $tail cs2pr")[0])->toBeFalse($tail);
        }
    });

    test('credits the stage before cs2pr only in the directory the script starts in: a tool that is not found reports nothing', function () {
        expect(Steps::wiredInGithub("cd src\n%C | cs2pr"))->toBeFalse()
            ->and(Steps::wiredInGithub("cd ..\n%C | cs2pr"))->toBeFalse()
            ->and(Steps::wiredInGithub("cd src && %C | cs2pr"))->toBeFalse()
            ->and(Levels::ofGithubStep('%C | cs2pr', "        working-directory: /tmp\n"))->toBe('configured')
            ->and(Levels::ofGithubStep('%C | cs2pr', "        working-directory: app\n"))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', "        working-directory: /tmp\n"))->toBe('structurally-wired');
    });
});
