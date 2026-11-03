<?php

declare(strict_types=1);

use Trellis\Safeguards\CiConditions;

// No upstream test: a condition of GitLab or Travis is evaluated over worlds of its variables, not atom by atom (`CiConditions`). A variable
// the file sets is a constant, a predefined constant of the CI has its documented value, and every other variable takes each literal it
// is compared with, texts written out of each pattern it is matched against, `''`, unset and one fresh text; two atoms over one variable
// are therefore read together. A form outside the grammar, or more than `CiConditions::MAX_WORLDS` worlds, is UNREAD: the job or the
// build that depends on it costs the credit.

describe('GitLab conditions over worlds', function () {
    test('a comparison of values that are written out is what it is', function () {
        $c = ['SKIP' => '1', 'EMPTY' => '', 'MODE' => 'full'];
        foreach ([
            ['$SKIP == "1"', CiConditions::CAN_BE_TRUE], ['$SKIP != "1"', CiConditions::CAN_BE_FALSE], ["\$SKIP == '1'", CiConditions::CAN_BE_TRUE], ['$SKIP == "0"', CiConditions::CAN_BE_FALSE], ['"1" == "2"', CiConditions::CAN_BE_FALSE], ['"a" == "a"', CiConditions::CAN_BE_TRUE], ['"a" != "b"', CiConditions::CAN_BE_TRUE], ['$SKIP == $SKIP', CiConditions::CAN_BE_TRUE],
            ['$SKIP == $MODE', CiConditions::CAN_BE_FALSE], ['$SKIP', CiConditions::CAN_BE_TRUE], ['$EMPTY', CiConditions::CAN_BE_FALSE], ['$EMPTY == ""', CiConditions::CAN_BE_TRUE], ['$EMPTY == null', CiConditions::CAN_BE_FALSE], ['$SKIP != null', CiConditions::CAN_BE_TRUE], ['null == null', CiConditions::CAN_BE_TRUE], ['${SKIP} == "1"', CiConditions::CAN_BE_TRUE],
            ['$SKIP == "1" && $MODE == "full"', CiConditions::CAN_BE_TRUE], ['$SKIP == "1" && $MODE == "quick"', CiConditions::CAN_BE_FALSE], ['$SKIP == "0" || $MODE == "full"', CiConditions::CAN_BE_TRUE], ['$SKIP == "0" || $MODE == "quick"', CiConditions::CAN_BE_FALSE],
            ['($SKIP == "0" || $MODE == "full") && $SKIP', CiConditions::CAN_BE_TRUE], ['$SKIP == "0" || $SKIP == "1" && $MODE == "quick"', CiConditions::CAN_BE_FALSE], ['$MODE =~ /^full$/', CiConditions::CAN_BE_TRUE], ['$MODE =~ /^(quick|fast)$/', CiConditions::CAN_BE_FALSE],
            ['$MODE !~ /^full$/', CiConditions::CAN_BE_FALSE], ['$MODE =~ /^fu\.l$/', CiConditions::CAN_BE_FALSE], ['"8.3" =~ /^8\.3$/', CiConditions::CAN_BE_TRUE], ['"803" =~ /^8\.3$/', CiConditions::CAN_BE_FALSE], ['$MODE =~ /FULL/i', CiConditions::CAN_BE_TRUE], ['$MODE =~ /ul/', CiConditions::CAN_BE_TRUE], ['"1"', CiConditions::CAN_BE_TRUE], ['""', CiConditions::CAN_BE_FALSE], ['null', CiConditions::CAN_BE_FALSE],
        ] as [$expression, $bits]) {
            expect(CiConditions::gitlab($expression, $c))->toBe($bits, $expression);
        }
    });

    test('a variable the file does not set can be either, and every form that is not listed is not read', function () {
        $c = ['SKIP' => '1'];
        foreach (['$CI_COMMIT_BRANCH == "main"', '$OTHER', '$OTHER == null', '$OTHER != "1"', '$SKIP == $OTHER', '$CI_PIPELINE_SOURCE == "merge_request_event" || $OTHER'] as $expression) {
            expect(CiConditions::gitlab($expression, $c))->toBe(CiConditions::EITHER, $expression);
        }
        // (a form that is not read is UNREAD, which costs the credit of the job, not EITHER; `\d` and a class are read)
        foreach (['$SKIP =~ $PATTERN', '$SKIP =~ /1/x', '!$SKIP', '$SKIP == 1', '$SKIP === "1"', 'SKIP == "1"', '$SKIP == "1" &&', '($SKIP == "1"', '$SKIP == "1")', '$SKIP "1"', '', '   ',
            str_repeat('$SKIP || ', 400) . '$SKIP'] as $expression) {
            expect(CiConditions::gitlab($expression, $c))->toBe(CiConditions::UNREAD, $expression);
        }
        expect(CiConditions::gitlab('$SKIP =~ /\d+/', $c))->toBe(CiConditions::CAN_BE_TRUE)
            ->and(CiConditions::gitlab('$SKIP =~ /[0-9]/', $c))->toBe(CiConditions::CAN_BE_TRUE)
            ->and(CiConditions::gitlab(null, $c))->toBe(CiConditions::UNREAD)
            ->and(CiConditions::gitlab(['$SKIP'], $c))->toBe(CiConditions::UNREAD)
            ->and(CiConditions::gitlab(true, $c))->toBe(CiConditions::UNREAD)
            // an unknown part does not hide a part that decides
            ->and(CiConditions::gitlab('$OTHER && $SKIP != "1"', $c))->toBe(CiConditions::CAN_BE_FALSE)
            ->and(CiConditions::gitlab('$OTHER || $SKIP == "1"', $c))->toBe(CiConditions::CAN_BE_TRUE)
            ->and(CiConditions::gitlab('$OTHER || $SKIP != "1"', $c))->toBe(CiConditions::EITHER);
    });

    test('correlated atoms and the predefined constants are read together', function () {
        foreach ([
            ['$CI == null', CiConditions::CAN_BE_FALSE], ['$GITLAB_CI == "false"', CiConditions::CAN_BE_FALSE], ['$GITLAB_CI == "true"', CiConditions::CAN_BE_TRUE], ['$CI', CiConditions::CAN_BE_TRUE], ['$X == "a" && $X == "b"', CiConditions::CAN_BE_FALSE],
            ['$A != null && $A == null', CiConditions::CAN_BE_FALSE], ['$A == null || $A != null', CiConditions::CAN_BE_TRUE], ['$X == "a" || $X == "b"', CiConditions::EITHER], ['$X =~ /^f[u]ll$/', CiConditions::EITHER],
            ['$X =~ /^a/ && $X != "a"', CiConditions::EITHER], ['$X =~ /^a$/ && $X != "a"', CiConditions::CAN_BE_FALSE], ['$CI_PIPELINE_SOURCE == "nope"', CiConditions::CAN_BE_FALSE],
            ['$CI_PIPELINE_SOURCE == "push"', CiConditions::EITHER], ['$CI_PIPELINE_SOURCE == "push" && $CI_PIPELINE_SOURCE == "schedule"', CiConditions::CAN_BE_FALSE],
        ] as [$expression, $bits]) {
            expect(CiConditions::gitlab($expression, []))->toBe($bits, $expression);
        }
        expect(CiConditions::gitlab('$X =~ /^f[u]ll$/', ['X' => 'skip']))->toBe(CiConditions::CAN_BE_FALSE)
            ->and(CiConditions::gitlab('$X =~ /^f[u]ll$/', ['X' => 'full']))->toBe(CiConditions::CAN_BE_TRUE);
    });

    test('a value the worlds cannot hold is unread, and CI_SERVER is not taken for a constant', function () {
        foreach (['$X =~ /(?!a)b/', '!$X', '$X =~ /[[:alpha:]]/', '$X =~ /(a)\1/', '$CI_SERVER == "yes"', '$X == 1'] as $expression) {
            expect(CiConditions::gitlab($expression, []))->toBe(CiConditions::UNREAD, $expression);
        }
        expect(CiConditions::gitlab('$X == "1"', ['X' => CiConditions::OPAQUE]))->toBe(CiConditions::UNREAD);
    });

    test('the predefined variables of a pipeline are read together: a tag, a branch and a merge request exclude each other', function () {
        // (GitLab docs, predefined variables: CI_COMMIT_BRANCH "Not available in merge request pipelines or tag pipelines", CI_COMMIT_TAG
        // "Available only in pipelines for tags"; a name GitLab gives is never empty; a variable of a job is not read in a rule)
        foreach ([
            ['$CI_COMMIT_TAG && $CI_COMMIT_BRANCH', CiConditions::CAN_BE_FALSE], ['$CI_PIPELINE_SOURCE == "merge_request_event" && $CI_COMMIT_BRANCH', CiConditions::CAN_BE_FALSE],
            ['$CI_MERGE_REQUEST_IID && $CI_COMMIT_TAG', CiConditions::CAN_BE_FALSE], ['$CI_MERGE_REQUEST_IID && $CI_PIPELINE_SOURCE == "push"', CiConditions::CAN_BE_FALSE], ['$CI_COMMIT_BRANCH == ""', CiConditions::CAN_BE_FALSE],
            ['$CI_COMMIT_TAG || $CI_COMMIT_BRANCH', CiConditions::EITHER], ['$CI_PIPELINE_SOURCE == "merge_request_event" || $CI_COMMIT_BRANCH == "main"', CiConditions::EITHER],
        ] as [$expression, $bits]) {
            expect(CiConditions::gitlab($expression, []))->toBe($bits, $expression);
        }
        foreach (['$CI_JOB_NAME == "other"', '$CI_JOB_STAGE == "deploy"', '$CI_NODE_INDEX == "1"'] as $expression) {
            expect(CiConditions::gitlab($expression, []))->toBe(CiConditions::UNREAD, $expression);
        }
    });

    test('more worlds than the budget is unread', function () {
        $wide = implode(' || ', array_map(static fn(int $i): string => "\$V{$i} == \"a{$i}\" || \$V{$i} == \"b{$i}\"", range(0, 7)));
        expect(CiConditions::gitlab($wide, []))->toBe(CiConditions::UNREAD)
            ->and(CiConditions::gitlab('$V0 == "a" || $V1 == "b"', []))->toBe(CiConditions::EITHER);
    });

    test('a pattern over a variable that is not set is matched against the empty text, and one that matches it decides nothing', function () {
        expect(CiConditions::gitlab('$NOPE !~ /.*/', []))->toBe(CiConditions::UNREAD)
            ->and(CiConditions::gitlab('$NOPE =~ /^x$/', []))->toBe(CiConditions::EITHER)
            ->and(CiConditions::gitlab('$X =~ /./', []))->toBe(CiConditions::UNREAD);
    });
});

describe('Travis conditions over worlds', function () {
    test('a comparison of values that are written out is what it is', function () {
        $c = ['RUN' => '0', 'MODE' => 'full'];
        foreach ([
            ['1 = 2', CiConditions::CAN_BE_FALSE], ['1 = 1', CiConditions::CAN_BE_TRUE], ['1 == 1', CiConditions::CAN_BE_TRUE], ['1 != 1', CiConditions::CAN_BE_FALSE], ['"a" = a', CiConditions::CAN_BE_TRUE], ['env(RUN) = 1', CiConditions::CAN_BE_FALSE], ['env(RUN) = 0', CiConditions::CAN_BE_TRUE], ['env(RUN) != 0', CiConditions::CAN_BE_FALSE], ['env( RUN ) = "0"', CiConditions::CAN_BE_TRUE],
            ['env(MODE) IN (full, quick)', CiConditions::CAN_BE_TRUE], ['env(MODE) IN (quick, fast)', CiConditions::CAN_BE_FALSE], ['env(MODE) NOT IN (quick, fast)', CiConditions::CAN_BE_TRUE], ['env(MODE) not in (full)', CiConditions::CAN_BE_FALSE], ['env(MODE) IS present', CiConditions::CAN_BE_TRUE],
            ['env(MODE) IS blank', CiConditions::CAN_BE_FALSE], ['env(MODE) IS NOT present', CiConditions::CAN_BE_FALSE], ['env(MODE) is not blank', CiConditions::CAN_BE_TRUE], ['true', CiConditions::CAN_BE_TRUE], ['false', CiConditions::CAN_BE_FALSE], ['NOT true', CiConditions::CAN_BE_FALSE], ['!true', CiConditions::CAN_BE_FALSE], ['NOT (1 = 2)', CiConditions::CAN_BE_TRUE],
            ['env(RUN) = 1 OR env(MODE) = full', CiConditions::CAN_BE_TRUE], ['env(RUN) = 1 || env(MODE) = quick', CiConditions::CAN_BE_FALSE], ['env(RUN) = 0 AND env(MODE) = full', CiConditions::CAN_BE_TRUE], ['env(RUN) = 0 && env(MODE) = quick', CiConditions::CAN_BE_FALSE],
            ['branch = master AND env(RUN) = 1', CiConditions::CAN_BE_FALSE], ['branch = master OR env(RUN) = 0', CiConditions::CAN_BE_TRUE], ['(env(RUN) = 1 OR 1 = 1) AND env(MODE) = full', CiConditions::CAN_BE_TRUE],
        ] as [$condition, $bits]) {
            expect(CiConditions::travis($condition, $c))->toBe($bits, $condition);
        }
        expect(CiConditions::travis(false, $c))->toBe(CiConditions::CAN_BE_FALSE)
            ->and(CiConditions::travis(true, $c))->toBe(CiConditions::CAN_BE_TRUE);
    });

    test('an attribute of the build and a variable the file does not set can be either, and every form that is not listed is not read', function () {
        $c = ['RUN' => '0'];
        foreach (['branch = master', 'type = pull_request', 'branch = master AND type = push', 'tag IS present', 'tag IS blank', 'branch IN (master, dev)', 'env(OTHER) = 1', 'env(OTHER) IS present',
            'env(RUN) = env(OTHER)', 'branch =~ ^release', 'fork = true', 'os = linux', 'sender = x', 'commit_message =~ skip'] as $condition) {
            expect(CiConditions::travis($condition, $c))->toBe(CiConditions::EITHER, $condition);
        }
        // (a form that is not read is UNREAD, which costs the credit, not EITHER; a pattern of the read subset is evaluated)
        foreach (['env(RUN) IS odd', 'env(RUN) = 0 AND', '(env(RUN) = 0', 'env(RUN) = 0)', 'env(RUN) IN 0', 'env(RUN) IN (0', 'concat(a, b) = ab', 'env(RUN) = 0 XOR true', '',
            str_repeat('1 = 1 OR ', 300) . '1 = 1'] as $condition) {
            expect(CiConditions::travis($condition, $c))->toBe(CiConditions::UNREAD, $condition);
        }
        expect(CiConditions::travis('env(RUN) =~ ^0$', $c))->toBe(CiConditions::CAN_BE_TRUE)
            ->and(CiConditions::travis(null, $c))->toBe(CiConditions::UNREAD)
            ->and(CiConditions::travis(['x'], $c))->toBe(CiConditions::UNREAD);
    });

    test('correlated atoms, the documented value sets and env() are read together', function () {
        foreach ([
            ['type = push AND type = cron', [], CiConditions::CAN_BE_FALSE], ['type = never', [], CiConditions::CAN_BE_FALSE], ['type IN (push, cron)', [], CiConditions::EITHER], ['branch IN (a) AND branch IN (b)', [], CiConditions::CAN_BE_FALSE],
            ['env(X) = 1', ['X' => '1'], CiConditions::CAN_BE_TRUE], ['env(X) = 1', [], CiConditions::EITHER], ['env(X) = 1 AND env(X) = 2', [], CiConditions::CAN_BE_FALSE], ['os = linux AND os = osx', [], CiConditions::CAN_BE_FALSE],
            ['NOT (branch = a) AND branch = a', [], CiConditions::CAN_BE_FALSE], ['branch =~ ^a AND branch != a', [], CiConditions::EITHER], ['fork = maybe', [], CiConditions::CAN_BE_FALSE],
        ] as [$condition, $fixed, $bits]) {
            expect(CiConditions::travis($condition, $fixed))->toBe($bits, $condition);
        }
    });

    test('a pattern over a variable that is not set can be either, and a condition that reads draft, which is not evaluated, is not read', function () {
        expect(CiConditions::travis('env(NOPE) =~ /x/', []))->toBe(CiConditions::EITHER)
            ->and(CiConditions::travis('draft != true', []))->toBe(CiConditions::UNREAD);
    });
});
