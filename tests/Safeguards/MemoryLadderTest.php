<?php

declare(strict_types=1);

use Trellis\Safeguards\CiBudget;
use Trellis\Safeguards\CiLimitError;
use Trellis\Safeguards\CiPatterns;
use Trellis\Safeguards\CiRegex;
use Trellis\Safeguards\GithubWorlds;
use Trellis\Safeguards\GitlabJobs;
use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Safeguards\Support\ChildRuns;
use Trellis\Tests\Safeguards\Support\Ladders;
use Trellis\Tests\Safeguards\Support\SizedCi;
use Trellis\Tests\Support\TempDir;

// No upstream test: what an inspection counts before it builds it (the samples of a pattern, the cells of a matrix, the worlds of
// conditions), held in a child PHP at 128M (ChildRuns). The heavy repositories are small files whose product, once built, exhausts
// the memory or takes seconds; a doubling ladder (Ladders) grows one size and holds every rung to no fatal, under 2 s, and at most
// 2.3 times the rung before plus 0.5 s of scheduler noise.

describe('the heavy repositories read without a fatal', function () {
    // (`^` and `$` around `a+` in `$depth` groups of `+`: the `.gitlab-ci.yml` of 26 groups has 179 bytes)
    $deep = static fn(int $depth): string => '^' . str_repeat('(', $depth) . 'a+' . str_repeat(')+', $depth) . '$';
    $gitlab = static fn(int $depth): array => ['.gitlab-ci.yml' => "phpstan:\n  rules:\n    - if: '\$CI_COMMIT_BRANCH =~ /" . $deep($depth) . "/'\n  script:\n    - vendor/bin/phpstan analyse\n"];
    $composer = ['composer.json' => ChildRuns::COMPOSER];
    $onPush = static fn(int $events): array => SizedCi::matrixWorkflow(SizedCi::onWithEvents($events), "      - if: github.event_name == 'push'\n        run: vendor/bin/phpstan analyse\n") + $composer;
    $never = static fn(int $steps): array => SizedCi::matrixWorkflow('[' . SizedCi::EVENTS . ']', str_repeat('      - if: "' . SizedCi::neverIf() . "\"\n        run: echo 0\n", $steps)
        . "      - run: vendor/bin/phpstan analyse\n") + $composer;
    $repositories = [
        'a GitLab rules: if: of 26 nested groups' => [$gitlab(26), 'configured'],
        'a GitLab rules: if: of 31 nested groups' => [$gitlab(31), 'configured'],
        'a Travis if: of 26 nested groups' => [['.travis.yml' => "language: php\njobs:\n  include:\n    - if: branch =~ /" . $deep(26) . "/\n      script: vendor/bin/phpstan analyse\n"], 'configured'],
        'a CircleCI branch filter of 26 nested groups' => [['.circleci/config.yml' => "version: 2.1\njobs:\n  lint:\n    docker: [{image: php}]\n    steps: [checkout, {run: vendor/bin/phpstan analyse}]\n"
            . "workflows:\n  w:\n    jobs:\n      - lint:\n          filters: {branches: {only: /" . $deep(26) . "/}}\n"], 'configured'],
        'a Semaphore run: when: of 26 nested groups' => [['.semaphore/semaphore.yml' => "version: v1.0\nname: ci\nagent:\n  machine:\n    type: e1-standard-2\nblocks:\n  - name: check\n    run:\n"
            . "      when: \"branch =~ '" . $deep(26) . "'\"\n    task:\n      jobs:\n        - name: phpstan\n          commands:\n            - vendor/bin/phpstan analyse\n"], 'configured'],
        '64 cells by 5,001 events under one if:' => [$onPush(5000), 'configured'],
        '64 cells by 6,001 events under one if:' => [$onPush(6000), 'configured'],
        '64 cells by 29 events under one 2 KB if: that never holds' => [$never(1), 'structurally-wired'],
        '64 cells by 29 events under two such if:s, at the limit of the work meter' => [$never(2), 'structurally-wired'],
        '64 cells by 29 events under four such if:s, over the work meter' => [$never(4), 'unknown'],
        '3,200 included Travis jobs by 3,200 allow_failures entries' => [SizedCi::travisAllowFailures(3200) + $composer, 'unknown'],
    ];
    foreach ($repositories as $label => [$files, $level]) {
        test("reads {$label} as {$level} in under 2 s", function () use ($files, $level) {
            $run = ChildRuns::typecheck($files);
            expect($run['exit'])->toBe(0, $run['raw'])
                ->and($run['clean'])->toBeTrue($run['raw'])
                ->and($run['level'])->toBe($level)
                ->and($run['seconds'])->toBeLessThan(2.0);
        });
    }

    test('passes a GitLab rules: if: of 31 nested groups through `trellis audit --json` at the CLI default: exit 0 and a report', function () use ($gitlab) {
        $repo = TempDir::create('trellis-safeguards-cli-');
        $db = TempDir::create('trellis-safeguards-db-');
        try {
            TempDir::write($repo, $gitlab(31));
            $run = Cli::spawn(['audit', $repo, '--json', '--quiet'], ['TRELLIS_DB' => "{$db}/trellis.db"]);
            $report = json_decode($run['stdout'], true);
            expect($run['code'])->toBe(0, $run['stderr'])
                ->and($report)->toBeArray()
                ->and(array_column($report['safeguards'], 'evidence', 'id')['typecheck-script'])->toBe('configured');
        } finally {
            TempDir::remove($repo);
            TempDir::remove($db);
        }
    });

    test('a file of 3,000 rules over two variables is not evaluated, and its worlds are not built (CiConditions)', function () {
        $yaml = "phpstan:\n  rules:\n";
        foreach (['X', 'Y'] as $name) {
            for ($i = 0; $i < 1500; $i++) {
                $yaml .= "    - if: '\${$name} == \"v{$i}\"'\n";
            }
        }
        $run = ChildRuns::typecheck(['.gitlab-ci.yml' => $yaml . "  script:\n    - vendor/bin/phpstan analyse\n"]);
        expect($run['exit'])->toBe(0, $run['raw'])
            ->and($run['level'])->toBe('configured')
            ->and($run['seconds'])->toBeLessThan(2.0);
    });

    test('a CircleCI filter of 8,000 equal entries beside 8,000 patterns asks each name once', function () {
        $only = implode(', ', array_fill(0, 8000, '/a/'));
        $ignore = implode(', ', array_map(static fn(int $i): string => "/b{$i}/", range(1, 8000)));
        $run = ChildRuns::typecheck(['.circleci/config.yml' => "version: 2.1\njobs:\n  lint:\n    docker: [{image: php}]\n    steps: [checkout, {run: vendor/bin/phpstan analyse}]\n"
            . "workflows:\n  w:\n    jobs:\n      - lint:\n          filters: {branches: {only: [{$only}], ignore: [{$ignore}]}}\n"]);
        // (every name asked of every pattern takes half a minute; the whole inspection of this 95 KB file is linear)
        expect($run['exit'])->toBe(0, $run['raw'])
            ->and($run['seconds'])->toBeLessThan(10.0);
    });
});

describe('a sample is counted before it is written', function () {
    $samples = static fn(string $pattern): ?array => CiRegex::within(null, static fn(): ?array => CiPatterns::samples($pattern, (string) CiPatterns::compile($pattern)));

    test('a pattern whose sample is longer than a text that is run is not read, at any depth', function () use ($samples) {
        foreach ([13, 26, 31, 64] as $depth) {
            $pattern = SizedCi::nestedPattern('(', ')+', $depth);
            expect(CiPatterns::compile($pattern))->not->toBeNull()
                ->and($samples($pattern))->toBeNull((string) $depth);
        }
        expect($samples(SizedCi::nestedPattern('(', '){1}', 40)))->toBeNull()
            ->and($samples(SizedCi::nestedPattern('(', '){1,}', 40)))->toBeNull()
            ->and($samples(SizedCi::nestedPattern('(', '|b)+', 40)))->toBeNull();
    });

    test('reads a pattern whose samples are short', function () use ($samples) {
        expect($samples('^((a+)+)+$'))->toBe(['a', 'aaaaaaaa'])
            ->and($samples('^(main|v\d+)$'))->toBe(['main', 'v1'])
            ->and($samples('^(a{2}){3}$'))->toBe(['aaaaaa'])
            ->and($samples('^(a{9}){9}$'))->toBe([str_repeat('a', 81)])
            // (the text after the sample runs into PCRE's step limit, and the pattern is not read)
            ->and($samples(SizedCi::nestedPattern('(', ')+', 6)))->toBeNull();
    });

    test('reads a pattern whose long text stands in an alternative no sample is written from', function () use ($samples) {
        expect($samples('^(b|' . substr(SizedCi::nestedPattern('(', ')+', 20), 1, -1) . ')$'))->toBe(['b', 'a'])
            ->and($samples('^(b|' . substr(SizedCi::nestedPattern('(', ')+', 30), 1, -1) . ')$'))->toBe(['b', 'a']);
    });

    test('counts a text too long to run against the budget of the inspection, as its run was counted', function () {
        $long = 'a' . str_repeat('a', 4000);
        $fresh = CiRegex::within(new CiRegex(), static fn(): ?bool => CiRegex::matches('~^' . $long . '$~', $long));
        $spent = CiRegex::within(new CiRegex(), static function () use ($long): ?bool {
            // (2^21 + 2^20 + … + 2^13 bytes of samples that are not written, nor run: 4,186,112 of the 4,194,304 bytes an inspection runs over)
            for ($depth = 21; $depth >= 13; $depth--) {
                $pattern = SizedCi::nestedPattern('(', ')+', $depth);
                expect(CiPatterns::samples($pattern, (string) CiPatterns::compile($pattern)))->toBeNull();
            }

            return CiRegex::matches('~^' . $long . '$~', $long);
        });
        expect($fresh)->toBeTrue()
            ->and($spent)->toBeNull();
    });

    // doubling ladders at 128M in every position that reaches a sample, by every way a pattern grows
    $ladders = [
        'nesting depth of + (plus)' => static fn(int $n): string => SizedCi::nestedPattern('(', ')+', $n),
        'nesting depth of * (star)' => static fn(int $n): string => SizedCi::nestedPattern('(', ')*', $n),
        'nesting depth of {1,} (one or more)' => static fn(int $n): string => SizedCi::nestedPattern('(', '){1,}', $n),
        'nesting depth of {2} (two)' => static fn(int $n): string => SizedCi::nestedPattern('(', '){2}', $n),
        'nesting depth of (a|b) (alternatives)' => static fn(int $n): string => SizedCi::nestedPattern('(', '|b)+', $n),
        'alternation width' => static fn(int $n): string => '^(' . implode('|', array_fill(0, $n, '(a+)+')) . ')+$',
        'counts' => static fn(int $n): string => '^((a{' . $n . '}){' . $n . '})+$',
    ];
    foreach (Ladders::patternPositions() as $position => $files) {
        foreach ($ladders as $ladder => $pattern) {
            test("{$position} {$ladder} 8, 16, 32, 64, 128: no fatal, under 2 s, at most x2.3 per doubling", function () use ($files, $pattern) {
                $last = null;
                foreach ([8, 16, 32, 64, 128] as $n) {
                    $run = ChildRuns::typecheck($files($pattern($n)));
                    expect($run['exit'])->toBe(0, "{$n}: {$run['raw']}")
                        ->and($run['clean'])->toBeTrue("{$n}: {$run['raw']}")
                        ->and($run['level'])->not->toBe('none')
                        ->and($run['seconds'])->toBeLessThan(2.0, (string) $n);
                    $seconds = $run['seconds'];
                    if ($last !== null && $seconds > 2.3 * $last) {
                        // (a ratio over 2.3 is decided by the least of three runs of both rungs)
                        [$last, $seconds] = [ChildRuns::leastSeconds($files($pattern(intdiv($n, 2))), 3), ChildRuns::leastSeconds($files($pattern($n)), 3)];
                    }
                    expect($last === null || $seconds <= 2.3 * $last)->toBeTrue("{$n}: {$seconds} s after {$last} s");
                    $last = $seconds;
                }
            });
        }
    }
});

describe('a matrix is counted before it is built', function () {
    test('lists each event of on: once', function () {
        expect(GithubWorlds::events(['push', 'pull_request', 'push', 'push']))->toBe(['push', 'pull_request'])
            ->and(GithubWorlds::events(['push' => null, 'workflow_dispatch' => null]))->toBe(['push']);
    });

    test('reads a GitHub matrix of 64 keys, and a wider one is a limit of the file', function () {
        $budget = new CiBudget();
        $lists = static fn(int $n): array => array_combine(array_map(static fn(int $i): string => "k{$i}", range(1, $n)), array_fill(0, $n, ['v']));
        $cells = GithubWorlds::cells(['strategy' => ['matrix' => $lists(64)]], $budget);
        expect($cells)->toHaveCount(1)
            ->and($cells[0] ?? [])->toHaveCount(64)
            ->and(GithubWorlds::cells(['strategy' => ['matrix' => $lists(2) + ['include' => [['e1' => 'v'], ['e1' => 'w', 'e2' => 'v']]]]], $budget))->toHaveCount(1)
            ->and(static fn() => GithubWorlds::cells(['strategy' => ['matrix' => $lists(65)]], $budget))->toThrow(CiLimitError::class, 'more than 64 keys')
            ->and(static fn() => GithubWorlds::cells(['strategy' => ['matrix' => $lists(63) + ['include' => [['e1' => 'v'], ['e2' => 'v']]]]], $budget))
            ->toThrow(CiLimitError::class, 'more than 64 keys');
    });

    test('reads a GitLab matrix entry of 64 variables, and not one of 65', function () {
        $entry = static fn(int $n): array => array_combine(array_map(static fn(int $i): string => "K{$i}", range(1, $n)), array_fill(0, $n, 'v'));
        expect(GitlabJobs::cells(['matrix' => [$entry(64)]], new CiBudget()))->toHaveCount(1)
            ->and(GitlabJobs::cells(['matrix' => [$entry(65)]], new CiBudget()))->toBeNull();
    });

    $versions = '[' . implode(', ', array_map(static fn(int $i): string => "\"7.{$i}\"", range(1, 60))) . ']';
    $travis = static fn(int $n): array => ['.travis.yml' => "language: php\nphp: {$versions}\nenv:\n  jobs:\n"
        . implode('', array_map(static fn(int $i): string => "    - V{$i}=1\n", range(1, $n))) . "script: vendor/bin/phpstan analyse\n"];
    $five = "        a1: [x, y]\n        a2: [x, y]\n        a3: [x, y]\n        a4: [x, y]\n        a5: [x, y]\n";
    $sixtyFour = $five . "        a6: [x, y]\n";
    $github = static fn(string $on, string $matrix, int $steps = 1): array => ['.github/workflows/ci.yml' => "on: {$on}\njobs:\n  t:\n    runs-on: ubuntu-latest\n"
        . "    strategy:\n      matrix:\n{$matrix}    steps:\n" . str_repeat("      - if: matrix.a1 == 'x'\n        run: vendor/bin/phpstan analyse\n", $steps)];
    $instances = "  parallel:\n    matrix:\n      - A1: [x, y]\n        A2: [x, y]\n        A3: [x, y]\n        A4: [x, y]\n        A5: [x, y]\n        A6: [x, y]\n";
    $gitlab = static fn(string $before, string $job): array => ['.gitlab-ci.yml' => "{$before}phpstan:\n{$job}  rules:\n    - if: '\$A1 == \"x\"'\n"
        . "  script:\n    - vendor/bin/phpstan analyse\n"];
    $thirty = '[push, pull_request, pull_request_target, create, delete, deployment, deployment_status, discussion, discussion_comment, fork, gollum, '
        . 'issue_comment, issues, label, merge_group, milestone, page_build, public, pull_request_review, pull_request_review_comment, registry_package, '
        . 'release, repository_dispatch, status, watch, workflow_run, check_run, check_suite, branch_protection_rule, image_version]';

    test('reads 60 versions by 6,000 entries of env.jobs (83 KB) as more jobs than are read, without a fatal', function () use ($travis) {
        // (the 360,000 jobs, once built, exhaust 128M; 1,500 entries read `configured` at a 42 MB peak)
        $run = ChildRuns::typecheck($travis(6000));
        expect($run['exit'])->toBe(0, $run['raw'])
            ->and($run['level'])->toBe('configured')
            ->and($run['seconds'])->toBeLessThan(2.0);
    });

    $ladders = [
        'Travis: 60 versions of php: by n entries of env.jobs' => $travis,
        'Travis: 60 versions of php: by n values of os:' => static fn(int $n): array => ['.travis.yml' => "language: php\nphp: {$versions}\nos: " . SizedCi::flowItems('o', $n)
            . "\nscript: vendor/bin/phpstan analyse\n"],
        'GitHub: a strategy: matrix: of 60 by n values' => static fn(int $n): array => $github('push', '        a1: ' . SizedCi::flowItems('a', 60) . "\n        y: "
            . SizedCi::flowItems('b', $n) . "\n"),
        'CircleCI: a matrix: parameters: of 60 by n values' => static fn(int $n): array => ['.circleci/config.yml' => "version: 2.1\njobs:\n  lint:\n"
            . "    parameters:\n      x: {type: string}\n      y: {type: string}\n    docker: [{image: php}]\n    steps: [checkout, {run: vendor/bin/phpstan analyse}]\n"
            . "workflows:\n  w:\n    jobs:\n      - lint:\n          matrix:\n            parameters:\n              x: " . SizedCi::flowItems('a', 60) . "\n              y: "
            . SizedCi::flowItems('b', $n) . "\n"],
        'GitHub: 64 cells by n events of on: (each event is one)' => static fn(int $n): array => $github('[' . implode(', ', array_fill(0, $n, 'push')) . ']', $sixtyFour),
        'GitHub: 64 cells, 30 events and n/8 steps whose if: reads the matrix (the runs of a file are counted)' => static fn(int $n): array => $github(
            $thirty,
            $sixtyFour,
            intdiv($n, 8),
        ),
        'GitHub: 64 cells beside n lists of one value (the keys are counted)' => static fn(int $n): array => $github('push', $sixtyFour
            . implode('', array_map(static fn(int $i): string => "        k{$i}: [v]\n", range(1, $n)))),
        'GitHub: 32 cells and n include entries of a new key each (the keys are counted)' => static fn(int $n): array => $github('push', $five
            . "        include:\n" . implode('', array_map(static fn(int $i): string => "          - {e{$i}: v}\n", range(1, $n)))),
        'GitLab: 64 instances beside n variables of one value in the entry (the variables are counted)' => static fn(int $n): array => $gitlab('', $instances
            . implode('', array_map(static fn(int $i): string => "        K{$i}: v\n", range(1, $n)))),
    ];
    foreach ($ladders as $ladder => $files) {
        test("{$ladder}, n = 1,500 to 12,000: no fatal, under 2 s, at most x2.3 per doubling", function () use ($files) {
            Ladders::climb($files, [1500, 3000, 6000, 12000]);
        });
    }

    test('GitLab: 64 instances by n variables of the file (joined one instance at a time), n = 3,000 to 24,000: no fatal, under 2 s, at most x2.3 per doubling', function () use ($gitlab, $instances) {
        // (joined for all the instances at once, 24,000 variables exhaust 128M)
        Ladders::climb(static fn(int $n): array => $gitlab("variables:\n" . implode('', array_map(static fn(int $i): string => "  V{$i}: v\n", range(1, $n))), $instances), [3000, 6000, 12000, 24000]);
    });
});

describe('doubling ladders at 128M', function () {
    $jobs = static fn(string $on, int $n, string $if): array => ['.github/workflows/ci.yml' => "on: {$on}\njobs:\n  t:\n    runs-on: ubuntu-latest\n    steps:\n      - run: vendor/bin/phpunit\n"
        . implode('', array_map(static fn(int $j): string => "  j{$j}:\n    if: {$if}\n    runs-on: ubuntu-latest\n    steps:\n      - run: vendor/bin/phpstan analyse\n", range(1, $n)))];
    $ladders = [
        'GitHub: one step of 64 cells by n events, n = 1,000 to 8,000' => [static fn(int $n): array => SizedCi::matrixWorkflow(SizedCi::onWithEvents($n), "      - run: vendor/bin/phpunit\n      - if: github.event_name == 'zz'\n        run: vendor/bin/phpstan analyse\n"), [1000, 2000, 4000, 8000]],
        'GitHub: n steps of a 2 KB if: that never holds, 29 events and 64 cells, n = 1 to 32' => [static fn(int $n): array => SizedCi::matrixWorkflow('[' . SizedCi::EVENTS . ']', "      - run: vendor/bin/phpunit\n"
            . str_repeat('      - if: "' . SizedCi::neverIf() . "\"\n        run: vendor/bin/phpstan analyse\n", $n)), [1, 2, 4, 8, 16, 32]],
        'GitHub: n steps of a short if: that never holds, 29 events and 64 cells, n = 70 to 280' => [static fn(int $n): array => SizedCi::matrixWorkflow('[' . SizedCi::EVENTS . ']', str_repeat("      - if: github.event_name == 'zz'\n        run: echo 0\n", $n)
            . "      - if: matrix.a == 7\n        run: vendor/bin/phpstan analyse\n"), [70, 140, 280]],
        'GitHub: n jobs whose if: never holds by n events, n = 250 to 2,000' => [static fn(int $n): array => $jobs(SizedCi::onWithEvents($n), $n, "github.event_name == 'zz'"), [250, 500, 1000, 2000]],
        'GitHub: n steps whose if: never holds by n events, n = 128 to 1,024' => [static fn(int $n): array => ['.github/workflows/ci.yml' => "on: " . SizedCi::onWithEvents($n) . "\njobs:\n  t:\n    runs-on: ubuntu-latest\n    steps:\n      - run: vendor/bin/phpunit\n"
            . str_repeat("      - if: github.event_name == 'zz'\n        run: vendor/bin/phpstan analyse\n", $n)], [128, 256, 512, 1024]],
        'Travis: n included jobs by n allow_failures entries, n = 400 to 3,200' => [SizedCi::travisAllowFailures(...), [400, 800, 1600, 3200]],
        'Travis: n included jobs whose if: never holds, beside a build if: of 60 atoms, n = 250 to 2,000' => [static fn(int $n): array => ['.travis.yml' => "language: php\nphp: ['8.3']\nif: "
            . implode(' AND ', array_map(static fn(int $i): string => "branch != b{$i}", range(0, 59))) . "\nscript: vendor/bin/phpunit\njobs:\n  include:\n"
            . implode('', array_map(static fn(int $i): string => "    - {stage: test, if: branch = zz{$i} AND branch = yy{$i}, script: vendor/bin/phpstan analyse}\n", range(0, $n - 1)))], [250, 500, 1000, 2000]],
    ];
    foreach ($ladders as $ladder => [$files, $rungs]) {
        test("{$ladder}: no fatal, under 2 s, at most x2.3 per doubling", function () use ($files, $rungs) {
            Ladders::climbWithComposer($files, $rungs);
        });
    }

    // The families of Ladders::files(): the readings are the 14 results as letters (W wired, c configured, - absent, u unknown).
    test('64 GitLab variables of 4,000 bytes by 125 to 2,000 jobs, built once', function () {
        // (the rungs to 1,000 read wired; at 2,000 the bytes given to the jobs spend the work meter)
        $letters = Ladders::climbFamily('gitlab variables', [125, 250, 500, 1000, 2000]);
        expect(array_slice($letters, 0, 4))->toBe(array_fill(0, 4, '---W----W-----'))
            ->and($letters[2000])->toBe('--uuuuuuuuuuuu');
    });

    test('40 GitHub env values of 8,000 bytes mentioned by 25 to 800 steps', function () {
        expect(array_unique(Ladders::climbFamily('github env values', [25, 50, 100, 200, 400, 800])))->toBe([25 => '---W----W-----']);
    });

    test('one alias of 100,000 bytes in 16 to 512 included Travis jobs and allow_failures entries', function () {
        $letters = Ladders::climbFamily('travis aliased env', [16, 32, 64, 128, 256, 512]);
        expect($letters[256])->toBe('---Wc---W-----')
            ->and($letters[512])->toBe('--uuuuuuuuuuuu');
    });

    test('500 to 4,000 GitHub steps whose if: does not parse, by three times as many env entries', function () {
        expect(array_unique(Ladders::climbFamily('unparsed ifs', [500, 1000, 2000, 4000])))->toBe([500 => '---W----W-----']);
    });

    test('compares two Travis texts of 120 KB that differ at the end, in 64 to 1,024 jobs and allow_failures entries', function () {
        $letters = Ladders::climbFamily('travis texts', [64, 128, 256, 512, 1024], 64 << 20);
        expect($letters[512])->toBe('---Wc---W-----')
            ->and($letters[1024])->toBe('--uuuuuuuuuuuu');
    });

    test('reads 1 to 16 workflows of 45 distinct if:s of 2 KB under 64 MB', function () {
        // (the parses of 4 workflows fit the meter; from 6 on they spend it, a limit of the cache's charges)
        $letters = Ladders::climbFamily('distinct ifs', [1, 2, 4, 6, 8, 16], 64 << 20);
        expect($letters[4])->toBe('---W----W-----')
            ->and($letters[16])->toBe('--uuuuuucuuuuu');
    });

    test('reads 1 to 4 GitLab includes of 262 distinct conditions under 64 MB', function () {
        // (the peak is the subject; the time is item 28's of LOOSE_ENDS.md: the 4-include rung takes 1.5 s on a quiet machine and 2.1 to
        // 2.3 s, the least of three, under load, so its bound is 3 s, not 2 s)
        expect(array_unique(Ladders::climbFamily('gitlab includes', [1, 2, 4], 64 << 20, 3.0)))->toBe([1 => '--uuuuuuuuuuuu']);
    });
});
