<?php

declare(strict_types=1);

namespace Trellis\Tests\Safeguards\Support;

use Closure;
use InvalidArgumentException;

/**
 * Ladders of repositories that grow by a size: each rung is inspected in a child PHP at 128M ({@see ChildRuns}) and must end without a
 * fatal, print its report only, take under 2 s or the bound its test gives (the least of three runs when the first is not) and at most
 * 2.3 times its rung before plus 0.5 s of scheduler noise (the least of three runs of both rungs when one doubling is over; a time
 * under 0.2 s counts as 0.2 s, the start of the child and the timer's step). The families of {@see self::files()} are the repositories
 * whose cost grew faster than their size. No upstream peer.
 */
final class Ladders
{
    /** The families of {@see self::files()}, each with the method that builds a rung. */
    private const FAMILIES = [
        'gitlab variables' => 'gitlabVariables',
        'github env values' => 'githubEnvValues',
        'travis aliased env' => 'travisAliasedEnv',
        'unparsed ifs' => 'unparsedIfs',
        'distinct ifs' => 'distinctIfs',
        'travis texts' => 'travisTexts',
        'gitlab includes' => 'gitlabIncludes',
    ];

    /**
     * Climb the repositories `$files` builds, as they are; every rung must also have a reading of `typecheck-script`.
     *
     * @param Closure(int): array<string, string> $files
     * @param list<int> $rungs
     */
    public static function climb(Closure $files, array $rungs): void
    {
        self::rungs(static fn(int $n): array => ChildRuns::typecheck($files($n)), $rungs, true, null);
    }

    /**
     * {@see self::climb()}, each repository with {@see ChildRuns::COMPOSER}.
     *
     * @param Closure(int): array<string, string> $files
     * @param list<int> $rungs
     */
    public static function climbWithComposer(Closure $files, array $rungs): void
    {
        self::rungs(static fn(int $n): array => ChildRuns::typecheckWithComposer($files($n)), $rungs, true, null);
    }

    /**
     * Climb a family of {@see self::files()}; every rung must stay under `$peak` bytes when given, and under `$seconds` (2 s unless the
     * test gives a bound with headroom for a time it does not bound).
     *
     * @param list<int> $rungs
     * @return array<int, string> the letters of each rung ({@see ChildRuns::letters()})
     */
    public static function climbFamily(string $family, array $rungs, ?int $peak = null, float $seconds = 2.0): array
    {
        return array_column(self::rungs(static fn(int $n): array => ChildRuns::readings(self::files($family, $n)), $rungs, false, $peak, $seconds), 'letters', 'n');
    }

    /**
     * The repository of size `$n` of a family: `gitlab variables` 64 GitLab file variables of 4,000 bytes and `$n` jobs; `github env values`
     * 40 GitHub `env` values of 8,000 bytes that `$n` steps mention; `travis aliased env` one scalar alias of 100,000 bytes in `$n` included
     * Travis jobs and `$n` `allow_failures` entries; `unparsed ifs` `3n` workflow `env` entries and `$n` steps whose `if:` does not parse;
     * `distinct ifs` `$n` workflows of 45 steps, each with a distinct `if:` of 1,999 `!` that never holds, and one that runs the check;
     * `travis texts` `$n` included Travis jobs and `$n` `allow_failures` entries whose `env` are two texts of 120,002 bytes that differ only
     * at the end; `gitlab includes` `$n` local GitLab includes of 262 jobs, each with its own `rules: if:` of 120 atoms.
     *
     * @return array<string, string>
     */
    public static function files(string $family, int $n): array
    {
        $method = self::FAMILIES[$family] ?? throw new InvalidArgumentException($family);

        return self::{$method}($n);
    }

    /**
     * The CI positions that reach CiPatterns::samples() (directly, or through a filter of names), each as the files of a repository whose
     * check depends on the pattern.
     *
     * @return array<string, Closure(string): array<string, string>>
     */
    public static function patternPositions(): array
    {
        $sq = static fn(string $s): string => "'" . str_replace("'", "''", $s) . "'";
        $circle = static fn(string $workflow): string => "version: 2.1\njobs:\n  lint:\n    docker: [{image: php}]\n    steps: [checkout, {run: vendor/bin/phpstan analyse}]\n"
            . "workflows:\n  w:\n{$workflow}";

        return [
            'GitLab rules: if:' => static fn(string $p): array => ['.gitlab-ci.yml' => "phpstan:\n  rules:\n    - if: " . $sq('$CI_COMMIT_BRANCH =~ /' . $p . '/')
                . "\n  script:\n    - vendor/bin/phpstan analyse\n"],
            'Travis if:' => static fn(string $p): array => ['.travis.yml' => "language: php\njobs:\n  include:\n    - if: " . $sq('branch =~ /' . $p . '/')
                . "\n      script: vendor/bin/phpstan analyse\n"],
            'Travis branches:' => static fn(string $p): array => ['.travis.yml' => "language: php\nbranches:\n  only:\n    - " . $sq('/' . $p . '/')
                . "\nscript: vendor/bin/phpstan analyse\n"],
            'CircleCI filters:' => static fn(string $p): array => ['.circleci/config.yml' => $circle("    jobs:\n      - lint:\n          filters: {branches: {only: "
                . $sq('/' . $p . '/') . "}}\n")],
            'CircleCI matches:' => static fn(string $p): array => ['.circleci/config.yml' => $circle("    when:\n      matches: {pattern: " . $sq($p)
                . ", value: << pipeline.git.branch >>}\n    jobs: [lint]\n")],
            'Semaphore when:' => static fn(string $p): array => ['.semaphore/semaphore.yml' => "version: v1.0\nname: ci\nagent:\n  machine:\n    type: e1-standard-2\n"
                . "blocks:\n  - name: check\n    run:\n      when: " . $sq("branch =~ '{$p}'") . "\n    task:\n      jobs:\n        - name: phpstan\n"
                . "          commands:\n            - vendor/bin/phpstan analyse\n"],
        ];
    }

    /**
     * Run each rung and hold it to the bounds of a ladder. A rung at or over `$bound` seconds is decided by the least of three runs of it,
     * and a doubling over x2.3 by the least of three runs of both rungs: the processor time of a child rises with the load of the machine
     * (LOOSE_ENDS.md, "What the limit tests bound"), and the least of three is the nearest to the time of the work. The ratio also allows
     * 0.5 s of absolute noise, which only binds at the smallest rungs, where the 0.2 s floor of the child's start dominates and a loaded
     * runner moves the least of three by more than the ratio; a cost that really grows faster than the size shows at the larger rungs,
     * where 2.3 times still binds. Each rung is run three more times at most.
     *
     * @param Closure(int): array<string, mixed> $run the run of the rung of a size ({@see ChildRuns})
     * @param list<int> $rungs
     * @return list<array<string, mixed>> the first run of each rung, with its size as `n`
     */
    private static function rungs(Closure $run, array $rungs, bool $level, ?int $peak, float $bound = 2.0): array
    {
        /** @var array<int, float> $leasts */
        $leasts = [];
        $least = static function (int $n) use ($run, &$leasts): float {
            if (!isset($leasts[$n])) {
                $seconds = INF;
                for ($k = 0; $k < 3; $k++) {
                    $seconds = min($seconds, $run($n)['seconds']);
                }
                $leasts[$n] = max(0.2, $seconds);
            }

            return $leasts[$n];
        };
        [$last, $runs] = [null, []];
        foreach ($rungs as $i => $n) {
            $runs[] = $rung = ['n' => $n] + $run($n);
            self::bound($rung, $level, $peak);
            $seconds = max(0.2, $rung['seconds']);
            if ($seconds >= $bound) {
                $seconds = $least($n);
            }
            expect($seconds)->toBeLessThan($bound, "{$n}: {$seconds} s, the least of three runs");
            if ($last !== null && $seconds > 2.3 * $last + 0.5) {
                [$last, $seconds] = [$least($rungs[$i - 1]), $least($n)];
            }
            expect($last === null || $seconds <= 2.3 * $last + 0.5)->toBeTrue("{$n}: {$seconds} s after {$last} s");
            $last = $seconds;
        }

        return $runs;
    }

    /**
     * What the first run of a rung must hold by itself: no fatal, its report only, a reading when asked, under the peak when given (its
     * time is held in {@see self::rungs()}).
     *
     * @param array<string, mixed> $rung
     */
    private static function bound(array $rung, bool $level, ?int $peak): void
    {
        $n = $rung['n'];
        expect($rung['exit'])->toBe(0, "{$n}: {$rung['raw']}")
            ->and($rung['clean'])->toBeTrue("{$n}: {$rung['raw']}");
        if ($level) {
            expect($rung['level'])->not->toBe('none');
        }
        if ($peak !== null) {
            expect($rung['peak'])->toBeLessThan($peak, (string) $n);
        }
    }

    /** @return array<string, string> the rung of `gitlab variables` */
    private static function gitlabVariables(int $n): array
    {
        return ['.gitlab-ci.yml' => "variables:\n" . implode('', array_map(static fn(int $i): string => "  V{$i}: \"" . str_repeat(chr(97 + $i % 26), 4000) . "\"\n", range(0, 63)))
            . SizedCi::each('j%d:' . "\n  script: [" . Steps::CHECK . "]\n", 0, $n - 1)];
    }

    /** @return array<string, string> the rung of `github env values` */
    private static function githubEnvValues(int $n): array
    {
        return ['.github/workflows/ci.yml' => "on: push\nenv:\n" . implode('', array_map(static fn(int $i): string => "  A{$i}: \"" . str_repeat(chr(97 + $i % 26), 8000) . "\"\n", range(0, 39)))
            . "jobs:\n  a:\n    runs-on: ubuntu-latest\n    steps:\n" . str_repeat('      - run: echo' . SizedCi::each(' $A%d', 0, 39) . "\n", $n)
            . '      - run: ' . Steps::CHECK . "\n"];
    }

    /** @return array<string, string> the rung of `travis aliased env` */
    private static function travisAliasedEnv(int $n): array
    {
        return ['.travis.yml' => "language: php\nphp: ['8.3']\nscript: vendor/bin/phpunit\nanchors:\n  s: &s \"A=" . str_repeat('x', 100000) . "\"\njobs:\n  include:\n"
            . str_repeat('    - {env: *s, script: ' . Steps::CHECK . "}\n", $n) . "  allow_failures:\n" . SizedCi::each("    - {env: *s, name: zz%d}\n", 0, $n - 1)];
    }

    /** @return array<string, string> the rung of `unparsed ifs` */
    private static function unparsedIfs(int $n): array
    {
        return ['.github/workflows/ci.yml' => "on: push\nenv:\n" . SizedCi::each("  E%d: v\n", 0, 3 * $n - 1)
            . "jobs:\n  a:\n    runs-on: ubuntu-latest\n    steps:\n" . str_repeat("      - if: \"(\"\n        uses: a/b@v1\n", $n) . '      - run: ' . Steps::CHECK . "\n"];
    }

    /** @return array<string, string> the rung of `distinct ifs` */
    private static function distinctIfs(int $n): array
    {
        $files = [];
        for ($f = 0; $f < $n; $f++) {
            $files[sprintf('.github/workflows/w%03d.yml', $f)] = "on: push\njobs:\n  a:\n    runs-on: ubuntu-latest\n    steps:\n" . implode('', array_map(
                static fn(int $i): string => '      - if: "' . str_repeat('!', 1999) . "success() && github.ref == 'refs/heads/b{$f}x{$i}'\"\n        run: echo s{$i}\n",
                range(0, 44),
            ));
        }

        return $files + ['.github/workflows/zz.yml' => "on: push\njobs:\n  z:\n    runs-on: ubuntu-latest\n    steps:\n      - run: " . Steps::CHECK . "\n"];
    }

    /** @return array<string, string> the rung of `travis texts` */
    private static function travisTexts(int $n): array
    {
        [$s, $t] = [str_repeat('y', 120_000) . '1', str_repeat('y', 120_000) . '2'];

        return ['.travis.yml' => "language: php\nphp: ['8.3']\nscript: vendor/bin/phpunit\nanchors:\n  s: &s A={$s}\n  t: &t A={$t}\njobs:\n  include:\n"
            . str_repeat('    - {env: *s, script: ' . Steps::CHECK . "}\n", $n) . "  allow_failures:\n" . str_repeat("    - {env: *t}\n", $n)];
    }

    /** @return array<string, string> the rung of `gitlab includes` */
    private static function gitlabIncludes(int $n): array
    {
        $files = ['.gitlab-ci.yml' => "include:\n" . SizedCi::each("  - local: ci/i%d.yml\n", 0, $n - 1) . "check:\n  script:\n    - " . Steps::CHECK . "\n"];
        for ($f = 0; $f < $n; $f++) {
            $files["ci/i{$f}.yml"] = implode('', array_map(static fn(int $i): string => "j{$f}x{$i}:\n  script: [echo {$i}]\n  rules:\n    - if: '\$CI_COMMIT_BRANCH == \"f{$f}x{$i}\""
                . str_repeat(' || ($A == "1")', 120) . "'\n", range(0, 261)));
        }

        return $files;
    }
}
