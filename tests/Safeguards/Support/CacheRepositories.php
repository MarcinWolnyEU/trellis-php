<?php

declare(strict_types=1);

namespace Trellis\Tests\Safeguards\Support;

use InvalidArgumentException;

/**
 * Repositories for the values an inspection works out once and keeps: files that fill one cache and a later file the cache serves, and
 * repositories in which what a kept value is made of changes after its first reading. A file must read as it reads alone. Each
 * repository is a map of path and text. No upstream peer.
 */
final class CacheRepositories
{
    /** The caches of {@see self::filling()}, each with the methods that build the files that fill it and the later file. */
    private const CACHES = [
        'if trees' => ['conditionMemo', 'githubCondition'],
        'gitlab conditions' => ['conditionMemo', 'gitlabCondition'],
        'travis conditions' => ['conditionMemo', 'travisCondition'],
        'patterns' => ['conditionMemo', 'circleciFilter'],
        'pattern runs' => ['patternRuns', 'circleciFilter'],
        'values read once' => ['aliasedValue', 'laterWorkflow'],
        'variable words' => ['variableWords', 'variableWorkflow'],
        'travis texts' => ['travisTexts', 'jenkins'],
        'reference markers' => ['referenceMarkers', 'travis'],
        'shell analyses' => ['shellAnalyses', 'checkWorkflow'],
        'listings' => ['listings', 'travis'],
    ];

    /** @return list<string> the caches of {@see self::filling()} */
    public static function names(): array
    {
        return array_keys(self::CACHES);
    }

    /**
     * Files that fill one cache kept across the files of an inspection (or held for one file), and a later file that the cache serves
     * (`second`). The later file must read as it reads alone (or lower). The kept memo of conditions is filled past
     * {@see \Trellis\Safeguards\CiRegex::MAX_KEPT} by 70 distinct `if:`s of 2 KB that never hold, so the later file's conditions and
     * patterns are worked out again.
     *
     * @return array{fill: array<string, string>, second: array<string, string>}
     */
    public static function filling(string $name): array
    {
        [$fill, $second] = self::CACHES[$name] ?? throw new InvalidArgumentException($name);

        return ['fill' => self::{$fill}(), 'second' => self::{$second}()];
    }

    /**
     * A `.gitlab-ci.yml` whose check runs under bash, with `BASH_ENV` set by a rule of `workflow:` (`workflow rule`), by the file's
     * `variables:` (`variables`), or by nothing (`unset`).
     *
     * @return array<string, string>
     */
    public static function bashEnv(string $setBy): array
    {
        $head = match ($setBy) {
            'workflow rule' => "workflow:\n  rules:\n    - when: always\n      variables:\n        BASH_ENV: ./evil.sh\n",
            'variables' => "variables:\n  BASH_ENV: ./evil.sh\n",
            'unset' => '',
            default => throw new InvalidArgumentException($setBy),
        };

        return ['.gitlab-ci.yml' => $head . "lint:\n  script:\n    - " . Steps::CHECK . "\n"];
    }

    /**
     * For each value that is read once instead of again for each job, step or question, a repository in which what the value is made of
     * changes after the first reading: the next job's own `env:`, another matrix, an `exclude` before an `include`, a stage named twice,
     * the variables of `workflow:`, another value of a variable of the same name, another `working-directory`, the same `if:` under
     * another matrix. (In the texts below `%C` stands for the check; the files returned hold the check itself.)
     *
     * @return array<string, array<string, string>>
     */
    public static function readOnce(): array
    {
        $gh = static fn(string $jobs, string $head = ''): array => ['.github/workflows/ci.yml' => "on: [push, pull_request]\n{$head}jobs:\n{$jobs}"];
        $job = static fn(string $name, string $extra, string $run): string => "  {$name}:\n    runs-on: ubuntu-latest\n{$extra}    steps:\n      - run: {$run}\n";
        $matrix = "    strategy:\n      matrix:\n        a: [1, 2, 3]\n        exclude: [{a: 2}]\n        include: [{a: 3, extra: x}, {a: 2, extra: y}]\n";
        $gl = static fn(string $text): array => ['.gitlab-ci.yml' => $text];
        $tr = static fn(string $text): array => ['.travis.yml' => "language: php\n{$text}"];
        $bashEnv = "    env:\n      BASH_ENV: ./x.sh\n";

        return array_map(static fn(array $files): array => array_map(Steps::withCheck(...), $files), [
            // the modes of a job's env: the next job's own
            'github env modes, the later job sets BASH_ENV' => $gh($job('e', '', 'echo e') . $job('f', $bashEnv, '%C')),
            'github env modes, the earlier job sets BASH_ENV' => $gh($job('e', $bashEnv, 'echo e') . $job('f', '', '%C')),
            'github env modes, the workflow sets SHELLOPTS' => $gh($job('e', '', 'echo e') . $job('f', '', '%C'), "env:\n  SHELLOPTS: xtrace\n"),
            // the cells of a matrix (an entry's keys, the runner of a cell): exclude, then include
            'github matrix, an included key that holds' => $gh("  t:\n    runs-on: \${{ matrix.os }}\n{$matrix}        os: [ubuntu-latest]\n    steps:\n      - if: matrix.extra == 'x'\n        run: %C\n"),
            'github matrix, an included key of an excluded cell' => $gh("  t:\n    runs-on: ubuntu-latest\n{$matrix}    steps:\n      - if: matrix.extra == 'y' && matrix.a == 1\n        run: %C\n"),
            // an if: parsed once for the inspection: the same text under another matrix
            'github the same if: under two matrices' => $gh("  p:\n    runs-on: ubuntu-latest\n    strategy:\n      matrix:\n        a: [2]\n    steps:\n      - if: matrix.a == 1\n        run: %C\n"
                . "  q:\n    runs-on: ubuntu-latest\n    strategy:\n      matrix:\n        a: [1]\n    steps:\n      - if: matrix.a == 1\n        run: echo q\n"),
            // a working-directory read once: the next step's own
            'github a working-directory, then another' => $gh("  t:\n    runs-on: ubuntu-latest\n    steps:\n      - run: echo a\n        working-directory: src\n      - run: test -f x && %C\n        working-directory: /tmp\n"),
            // the words given to a command, built once: a variable of the same name with another value
            'github the words of env:, another value' => $gh("  t:\n    runs-on: ubuntu-latest\n    steps:\n      - run: vendor/bin/phpstan \$X\n        env:\n          X: --version\n      - run: vendor/bin/phpstan \$X\n        env:\n          X: analyse\n"),
            'gitlab the words of variables:, another value' => $gl("a:\n  variables:\n    X: --version\n  script: [vendor/bin/phpstan \$X]\nb:\n  variables:\n    X: analyse\n  script: [vendor/bin/phpstan \$X]\n"),
            // the variables the rules of workflow: set, after the file's (their modes are read after them)
            'gitlab workflow: rules set BASH_ENV' => self::bashEnv('workflow rule'),
            'gitlab workflow: rules set a variable a job rule reads' => $gl("workflow:\n  rules:\n    - when: always\n      variables:\n        X: '1'\nlint:\n  rules:\n    - if: \$X == '1'\n  script: [%C]\n"),
            // the place of each stage: a stage named twice, and names of digits
            'gitlab a stage named twice, a need on a later stage' => $gl("stages: [build, test, build, '1', '01']\nx:\n  stage: '01'\n  script: [echo x]\ny:\n  stage: '1'\n  needs: [x]\n  script: [%C]\n"),
            'gitlab a stage named twice, a need on an earlier stage' => $gl("stages: [build, test, build]\nx:\n  stage: build\n  script: [echo x]\ny:\n  stage: test\n  needs: [x]\n  script: [%C]\n"),
            // the needs of each job: a cycle
            'gitlab needs in a cycle' => $gl("x:\n  needs: [y]\n  script: [echo x]\ny:\n  needs: [x]\n  script: [%C]\n"),
            // the domains of a question: a variable read by two conditions
            'gitlab two rules over one variable' => $gl("variables:\n  A: '1'\nlint:\n  rules:\n    - if: \$A == '2' && \$B == 'x'\n      when: never\n    - if: \$B == 'y' || \$A == '1'\n  script: [%C]\n"),
            // env.global and the expansion keys: an included job reads them
            'travis env.global read by a job if:' => $tr("env:\n  global:\n    - A=1\nscript: vendor/bin/phpunit\njobs:\n  include:\n    - if: env(A) = 2\n      script: %C\n    - if: env(A) = 1\n      script: echo b\n"),
            'travis the first php of the root, allowed to fail' => $tr("php: ['8.2', '8.3']\nscript: vendor/bin/phpunit\njobs:\n  include:\n    - script: %C\n  allow_failures:\n    - php: '8.2'\n"),
            // the text of a value compared once: another job's env, and white space that compares the same
            'travis allow_failures by env, two jobs' => $tr("script: vendor/bin/phpunit\njobs:\n  include:\n    - {env: A=1, script: echo a}\n    - {env: A=2, script: %C}\n  allow_failures:\n    - env: A=1\n"),
            'travis allow_failures by env, white space' => $tr("script: vendor/bin/phpunit\njobs:\n  include:\n    - {env: 'A=1  B=2', script: %C}\n  allow_failures:\n    - env: 'A=1 B=2'\n"),
        ]);
    }

    /** A GitHub workflow of one job `a` with the steps. */
    private static function workflow(string $steps): string
    {
        return "on: push\njobs:\n  a:\n    runs-on: ubuntu-latest\n    steps:\n{$steps}";
    }

    /** The steps `$from` to `$to`, each with its own `if:` of 2 KB that never holds. */
    private static function neverSteps(int $from, int $to): string
    {
        return SizedCi::each('      - if: "' . str_repeat('!', 1989) . "success() && github.ref == 'refs/heads/f%1\$d'\"\n        run: echo f%1\$d\n", $from, $to);
    }

    /** @return array<string, string> two workflows of 35 distinct `if:`s each: more keys than the memo of conditions keeps */
    private static function conditionMemo(): array
    {
        return ['.github/workflows/a0.yml' => self::workflow(self::neverSteps(0, 34)), '.github/workflows/a1.yml' => self::workflow(self::neverSteps(35, 69))];
    }

    /** @return array<string, string> a workflow with an `if:` the memo held, and the check under an `if:` on the branch */
    private static function githubCondition(): array
    {
        return ['.github/workflows/b.yml' => self::workflow(self::neverSteps(69, 69) . "      - if: github.ref == 'refs/heads/main'\n        run: " . Steps::CHECK . "\n")];
    }

    /** @return array<string, string> a GitLab job whose rule compares the branch */
    private static function gitlabCondition(): array
    {
        return ['.gitlab-ci.yml' => "lint:\n  rules:\n    - if: '\$CI_COMMIT_BRANCH == \"main\"'\n  script:\n    - " . Steps::CHECK . "\n"];
    }

    /** @return array<string, string> a Travis build under a condition on the branch */
    private static function travisCondition(): array
    {
        return ['.travis.yml' => "language: php\nphp: ['8.3']\nif: branch = main\nscript: " . Steps::CHECK . "\n"];
    }

    /** @return array<string, string> the CircleCI file of the regex ledger, whose branch filter is a pattern */
    private static function circleciFilter(): array
    {
        return ['.circleci/config.yml' => LimitRepositories::regexLedger()['.circleci/config.yml']];
    }

    /** @return array<string, string> the GitLab file of the regex ledger without the job that spends the meter: its pattern runs alone */
    private static function patternRuns(): array
    {
        return ['.gitlab-ci.yml' => (string) preg_replace('~\Abust:.*?(?=^rx:)~sm', '', LimitRepositories::regexLedger()['.gitlab-ci.yml'])];
    }

    /** @return array<string, string> one aliased value of 100 lines of 900 bytes, run by 10 steps */
    private static function aliasedValue(): array
    {
        return ['.github/workflows/a.yml' => "on: push\njobs:\n" . SizedCi::aliasJob('c', SizedCi::quotedEchoes('c', 100, 900), 9)];
    }

    /** @return array<string, string> the later workflow: 249 echo lines, then the check */
    private static function laterWorkflow(): array
    {
        return SizedCi::laterFile();
    }

    /** @return array<string, string> 64 workflow `env` values of 1,000 bytes that 200 steps mention */
    private static function variableWords(): array
    {
        return ['.github/workflows/a.yml' => "on: push\nenv:\n" . SizedCi::each('  A%d: "' . str_repeat('v', 1000) . "\"\n", 0, 63)
            . "jobs:\n  a:\n    runs-on: ubuntu-latest\n    steps:\n" . str_repeat('      - run: echo' . SizedCi::each(' $A%d', 0, 63) . "\n", 200)];
    }

    /** @return array<string, string> a workflow with its own value of a variable of the same name, then the check */
    private static function variableWorkflow(): array
    {
        return ['.github/workflows/b.yml' => "on: push\nenv:\n  A0: x\njobs:\n  b:\n    runs-on: ubuntu-latest\n    steps:\n      - run: echo \$A0\n      - run: " . Steps::CHECK . "\n"];
    }

    /** @return array<string, string> 256 Travis jobs and `allow_failures` entries of two long texts */
    private static function travisTexts(): array
    {
        return Ladders::files('travis texts', 256);
    }

    /** @return array<string, string> a Jenkinsfile that runs the check */
    private static function jenkins(): array
    {
        return ['Jenkinsfile' => SizedCi::jenkins(0)];
    }

    /** @return array<string, string> 500 GitLab jobs that each refer to the script of one */
    private static function referenceMarkers(): array
    {
        return ['.gitlab-ci.yml' => ".base:\n  script:\n    - echo base\n" . SizedCi::each("j%d:\n  script:\n    - !reference [.base, script]\n", 0, 499)];
    }

    /** @return array<string, string> a Travis build that runs the check */
    private static function travis(): array
    {
        return ['.travis.yml' => "language: php\nphp: ['8.3']\nscript: " . Steps::CHECK . "\n"];
    }

    /** @return array<string, string> one step of 3,000 commands */
    private static function shellAnalyses(): array
    {
        return ['.github/workflows/a.yml' => self::workflow("      - run: |\n" . SizedCi::echoLines('s', 3000))];
    }

    /** @return array<string, string> a workflow of one echo line and the check */
    private static function checkWorkflow(): array
    {
        return ['.github/workflows/b.yml' => SizedCi::laterWorkflow(0, 0)];
    }

    /** @return array<string, string> a GitLab file that includes 32 of 300 files of a directory */
    private static function listings(): array
    {
        $files = ['.gitlab-ci.yml' => "include:\n" . SizedCi::each("  - local: ci/f%d.yml\n", 0, 31) . "x:\n  script:\n    - echo x\n"];
        foreach (range(0, 299) as $i) {
            $files["ci/f{$i}.yml"] = "j{$i}:\n  script:\n    - echo {$i}\n";
        }

        return $files;
    }
}
