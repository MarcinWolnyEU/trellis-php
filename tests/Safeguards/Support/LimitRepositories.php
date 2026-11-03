<?php

declare(strict_types=1);

namespace Trellis\Tests\Safeguards\Support;

use InvalidArgumentException;

/**
 * Repositories in which one CI file is a limit (it spends the work meter, or it is over a bound of a file or of the inspection) and a
 * later file runs the check: the later file must not be read and credited as if the first had cost nothing. Each repository is a map
 * of path and text, made of the pieces of {@see SizedCi}. No upstream peer.
 */
final class LimitRepositories
{
    /** The budgets of {@see self::afterMeter()}, each with the method that builds its files. */
    private const BUDGETS = [
        'commands' => 'commandBudget',
        'command bytes' => 'commandBytes',
        'uses' => 'usesBudget',
        'visited bytes' => 'visitedBytes',
        'total bytes' => 'totalBytes',
        'yaml' => 'yamlBudget',
        'regex' => 'regexLedger',
    ];

    /** The limits of {@see self::afterLimit()}, each with the method that builds its files. */
    private const LIMITS = [
        'aliased matrix keys' => 'matrixAlias',
        'aliased runs-on bytes' => 'runsOnAlias',
        'travis if bytes' => 'travisConditions',
        'file commands' => 'fileCommands',
        'file uses' => 'fileUses',
        'inspection uses' => 'inspectionUses',
        'inspection bytes' => 'inspectionBytes',
        'matrix keys' => 'matrixKeys',
        'statements' => 'statements',
        'nesting' => 'nesting',
        'semaphore' => 'semaphoreCommands',
    ];

    /**
     * `a.yml` is a job of 64 cells whose first step runs `$lines` echo lines and whose `$ifs` steps have an `if:` of about 2,000 tokens
     * that never holds (five of them spend the work meter, three stay under it); `b.yml` runs 249 echo lines and the check.
     *
     * @return array<string, string>
     */
    public static function meterThenWorkflow(int $lines, int $ifs): array
    {
        return self::thenLater(SizedCi::cellsJob('a', "      - run: |\n" . SizedCi::echoLines('a', $lines) . SizedCi::neverSteps($ifs)));
    }

    /**
     * For a budget of the inspection, a file A that the work meter makes a limit before it spends most of that budget in its own walk,
     * and a later file B (the result `id`) that is over the budget once A is counted in full: B must not be credited.
     *
     * @return array{files: array<string, string>, id: string}
     */
    public static function afterMeter(string $budget): array
    {
        $method = self::BUDGETS[$budget] ?? throw new InvalidArgumentException($budget);

        return ['files' => self::{$method}() + ['composer.json' => ChildRuns::COMPOSER], 'id' => $budget === 'yaml' ? 'pre-commit-hook' : 'typecheck-script'];
    }

    /**
     * File A is a CI file that one kind of limit stops, and a later file runs the check. `aliased matrix keys` (a matrix of one aliased
     * map of 1,000 keys in 100 jobs), `aliased runs-on bytes` (a `runs-on` of one text of 100,000 bytes aliased 30 times) and
     * `travis if bytes` (the same bytes through 30 Travis `if:`s) come after 7,800 commands or more, which leave no room for the later
     * file in the command budget; the other kinds are bounds of a file or of the inspection.
     *
     * @return array<string, string>
     */
    public static function afterLimit(string $kind): array
    {
        $method = self::LIMITS[$kind] ?? throw new InvalidArgumentException($kind);

        return self::{$method}() + ['composer.json' => ChildRuns::COMPOSER];
    }

    /**
     * The regex ledger: about 20,100 distinct runs in job `rx` of a GitLab file, after job `bust` spends the work meter; the later file
     * is CircleCI, whose branch filter needs runs.
     *
     * @return array<string, string>
     */
    public static function regexLedger(): array
    {
        $bust = implode(' && ', array_map(static fn(int $i): string => '$B' . (1 + $i % 6) . ' == "x"', range(0, 143)));
        $a = "bust:\n  rules:\n" . str_repeat("    - if: '{$bust}'\n      when: never\n", 2) . "  script:\n    - echo bust\nrx:\n  rules:\n";
        for ($r = 0; $r < 2; $r++) {
            $a .= "    - if: '" . implode(' || ', array_map(static fn(int $p): string => '$X =~ /^z' . $p . '$/', range(1 + 100 * $r, 100 * ($r + 1)))) . "'\n      when: never\n";
        }

        return ['.gitlab-ci.yml' => $a . "  script:\n    - echo rx\n", '.circleci/config.yml' => "version: 2.1\njobs:\n  b:\n    docker:\n      - image: cimg/php:8.3\n    steps:\n      - checkout\n      - run: "
            . Steps::CHECK . "\nworkflows:\n  main:\n    jobs:\n      - b:\n          filters:\n            branches:\n              only: /^ma/\n"];
    }

    /**
     * 8 MiB of CI files: a Semaphore file that spends the work meter, the eight pipelines it promotes, then a Jenkinsfile that runs the check.
     *
     * @return array<string, string>
     */
    public static function totalBytes(): array
    {
        $promoted = array_map(static fn(int $i): string => "p{$i}.yml", range(0, 7));
        $a = SizedCi::meterSpendingSemaphore($promoted);
        $room = 8_388_608 - 1_000 - strlen($a);
        $files = ['.semaphore/semaphore.yml' => $a];
        foreach ($promoted as $i => $file) {
            $bytes = intdiv($room, 8) + ($i === 0 ? $room % 8 : 0) - 14;
            $left = $bytes % 100;
            $files[".semaphore/{$file}"] = "version: v1.0\n" . str_repeat('#' . str_repeat('-', 98) . "\n", intdiv($bytes, 100))
                . ($left === 0 ? '' : ($left === 1 ? "\n" : '#' . str_repeat('-', $left - 2) . "\n"));
        }
        $jenkins = "pipeline {\n    agent any\n    stages {\n        stage('check') {\n            steps {\n                sh '" . Steps::CHECK . "'\n            }\n        }\n    }\n}\n";

        return $files + ['Jenkinsfile' => $jenkins . str_repeat("// padding\n", intdiv(2_000 - strlen($jenkins), 11))];
    }

    /** @return array<string, string> 7,800 commands in A (10 steps of one aliased value of 780 echo lines): 8,000 with B's 250 */
    private static function commandBudget(): array
    {
        return self::meterThenLater(SizedCi::aliasJob('c', SizedCi::quotedEchoes('c', 780, 0), 9), SizedCi::laterWorkflow(249, 0));
    }

    /** @return array<string, string> 1,036,000 command bytes in A (74 steps of one aliased line of 14,000 bytes): 1 MiB with B's 20 KB */
    private static function commandBytes(): array
    {
        return self::meterThenLater(SizedCi::aliasJob('c', SizedCi::quotedEchoes('c', 1, 13_992), 73), SizedCi::laterWorkflow(2, 10_000));
    }

    /** @return array<string, string> 10,000 uses in A (10 jobs of one aliased list of 1,000 checkouts): B's first use is one more */
    private static function usesBudget(): array
    {
        return self::meterThenLater(self::checkouts(9), SizedCi::laterWorkflow(0, 0, true));
    }

    /** @return array<string, string> 8 MiB of visited command text: `a0.yml` and A each visit about 4 MiB (2 MiB in the walk, 2 MiB in the logical pass) */
    private static function visitedBytes(): array
    {
        $visited = SizedCi::quotedEchoes('v', 1, 14_790);

        return ['.github/workflows/a0.yml' => self::workflow(SizedCi::aliasJob('f', $visited, 140)),
            '.github/workflows/a1.yml' => self::workflow(SizedCi::meterSpendingJob() . SizedCi::aliasJob('c', $visited, 140)), '.github/workflows/b.yml' => SizedCi::laterWorkflow(6, 9_000)];
    }

    /** @return array<string, string> the YAML budget: six pipelines the Semaphore file promotes spend it, then the pre-commit configuration (wired from a workflow read before A) is parsed */
    private static function yamlBudget(): array
    {
        $files = ['.github/workflows/ci.yml' => "on: push\njobs:\n  hooks:\n    runs-on: ubuntu-latest\n    steps:\n      - run: pre-commit run --all-files\n",
            '.semaphore/semaphore.yml' => SizedCi::meterSpendingSemaphore(array_map(static fn(int $i): string => "p{$i}.yml", range(0, 5)))];
        foreach (range(0, 5) as $i) {
            $files[".semaphore/p{$i}.yml"] = "version: v1.0\n" . str_repeat("#\n", $i < 5 ? 121_000 : 84_000);
        }

        return $files + ['.pre-commit-config.yaml' => "repos: []\n" . str_repeat("#\n", 22_700)];
    }

    /** @return array<string, string> 7,800 commands, then 100 jobs whose matrix is one aliased map of 1,000 keys */
    private static function matrixAlias(): array
    {
        $anchored = self::job('m0', "      - run: echo m0\n", "    strategy:\n      matrix:\n        x:\n          - &m\n" . SizedCi::each("            k%d: v\n", 0, 999));
        $aliases = implode('', array_map(static fn(int $i): string => self::job("m{$i}", "      - run: echo m{$i}\n", "    strategy: {matrix: {x: [*m]}}\n"), range(1, 99)));

        return self::thenLater(self::longJob() . $anchored . $aliases);
    }

    /** @return array<string, string> 7,800 commands, then a job whose `runs-on` is one text of 100,000 bytes and 29 aliases of it */
    private static function runsOnAlias(): array
    {
        return self::thenLater(self::longJob() . "  r:\n    runs-on: [&l " . str_repeat('x', 100_000) . str_repeat(', *l', 29) . "]\n    steps:\n      - run: echo r\n");
    }

    /** @return array<string, string> 7,990 commands in a Travis file whose 30 stages have one aliased `if:` of 100,000 bytes, then a Jenkinsfile */
    private static function travisConditions(): array
    {
        return ['.travis.yml' => "language: php\nphp: ['8.3']\nanchors:\n  c: &c \"branch = " . str_repeat('x', 100_000) . "\"\nscript: |\n" . substr(SizedCi::echoLines('t', 7990), 0, -1)
            . "\nstages:\n" . SizedCi::each("  - {name: s%d, if: *c}\n", 0, 29), 'Jenkinsfile' => SizedCi::jenkins(19)];
    }

    /** @return array<string, string> a file of 20,001 commands */
    private static function fileCommands(): array
    {
        return self::thenLater(self::job('a', "      - run: |\n" . SizedCi::echoLines('a', 20_001)));
    }

    /** @return array<string, string> a file of 11,000 uses */
    private static function fileUses(): array
    {
        return self::thenLater(self::checkouts(10));
    }

    /** @return array<string, string> two files of 6,000 uses each */
    private static function inspectionUses(): array
    {
        $six = self::workflow(self::checkouts(5));

        return ['.github/workflows/a0.yml' => $six, '.github/workflows/a1.yml' => $six] + SizedCi::laterFile();
    }

    /** @return array<string, string> three files that each make the walk and the logical pass look at about 4 MiB of command text (the first two are then refused for the command budget) */
    private static function inspectionBytes(): array
    {
        $files = [];
        foreach (range(0, 2) as $i) {
            $files[".github/workflows/a{$i}.yml"] = self::workflow(SizedCi::aliasJob('f', SizedCi::quotedEchoes("v{$i}_", 1, 14_790), 140));
        }

        return $files + SizedCi::laterFile();
    }

    /** @return array<string, string> a matrix of 65 keys */
    private static function matrixKeys(): array
    {
        return self::thenLater(self::job('a', "      - run: echo a\n", "    strategy:\n      matrix:\n" . SizedCi::each("        k%d: [1]\n", 0, 64)));
    }

    /** @return array<string, string> a script of 20,500 statements after an `if` */
    private static function statements(): array
    {
        return self::thenLater(self::job('a', "      - run: |\n          if a; then b; fi\n" . str_repeat("          a; b; c; d; e; f; g; h; i; j\n", 2_050)));
    }

    /** @return array<string, string> a script nested 257 subshells deep */
    private static function nesting(): array
    {
        return self::thenLater(self::job('a', "      - run: |\n          if a; then " . str_repeat('( ', 257) . 'true' . str_repeat(' )', 257) . "; fi\n"));
    }

    /** @return array<string, string> a Semaphore file of 20,001 commands: it promotes nothing, and the Jenkinsfile after it is not read */
    private static function semaphoreCommands(): array
    {
        $jobs = "blocks:\n  - name: b\n    task:\n      jobs:\n        - name: j\n          commands:\n";

        return ['.semaphore/semaphore.yml' => SizedCi::semaphoreHead('a') . $jobs . str_repeat("            - echo s\n", 20_001)
            . "promotions:\n  - name: p\n    pipeline_file: p.yml\n    auto_promote_on:\n      - result: passed\n",
            '.semaphore/p.yml' => SizedCi::semaphoreHead('p') . $jobs . '            - ' . Steps::CHECK . "\n", 'Jenkinsfile' => SizedCi::jenkins(0)];
    }

    /** A GitHub workflow of the jobs. */
    private static function workflow(string $jobs): string
    {
        return "on: push\njobs:\n{$jobs}";
    }

    /** A GitHub job; `$extra` are further keys of the job. */
    private static function job(string $name, string $steps, string $extra = ''): string
    {
        return "  {$name}:\n    runs-on: ubuntu-latest\n{$extra}    steps:\n{$steps}";
    }

    /** A job of one step of 7,800 commands. */
    private static function longJob(): string
    {
        return self::job('a', "      - run: |\n" . SizedCi::echoLines('a', 7800));
    }

    /** `$aliases` + 1 jobs of one aliased list of 1,000 checkouts. */
    private static function checkouts(int $aliases): string
    {
        return "  c0:\n    runs-on: ubuntu-latest\n    steps: &s\n" . str_repeat("      - uses: actions/checkout@v4\n", 1000)
            . SizedCi::each("  c%d:\n    runs-on: ubuntu-latest\n    steps: *s\n", 1, $aliases);
    }

    /** @return array<string, string> `a.yml` of the jobs, then the later workflow */
    private static function thenLater(string $jobs): array
    {
        return ['.github/workflows/a.yml' => self::workflow($jobs)] + SizedCi::laterFile();
    }

    /** @return array<string, string> `a.yml` of the job that spends the meter and of `$jobs`, then `b.yml` */
    private static function meterThenLater(string $jobs, string $later): array
    {
        return ['.github/workflows/a.yml' => self::workflow(SizedCi::meterSpendingJob() . $jobs), '.github/workflows/b.yml' => $later];
    }
}
