<?php

declare(strict_types=1);

namespace Trellis\Tests\Safeguards\Support;

/**
 * Pieces of CI files whose size is a parameter (so many commands, steps, jobs, events, bytes): what the repositories of
 * {@see LimitRepositories}, {@see CacheRepositories} and {@see Ladders} are made of, and what a test of a bound writes around its own
 * text. The check they run is {@see Steps::CHECK}. No upstream peer.
 */
final class SizedCi
{
    /** 29 events GitHub has, as the items of a flow sequence. */
    public const EVENTS = 'branch_protection_rule, check_run, check_suite, create, delete, deployment, deployment_status, discussion, discussion_comment, fork, '
        . 'gollum, issue_comment, issues, label, merge_group, milestone, page_build, public, pull_request, pull_request_review, pull_request_review_comment, '
        . 'pull_request_target, push, registry_package, release, repository_dispatch, status, watch, workflow_run';

    /** The text of `$format` (a `sprintf()` format of one number) for each number from `$from` to `$to`. */
    public static function each(string $format, int $from, int $to): string
    {
        return implode('', array_map(static fn(int $i): string => sprintf($format, $i), range($from, $to)));
    }

    /** `$n` lines `echo <prefix><i>` of a block scalar under a step's `run: |` (one line when `$n` is 0). */
    public static function echoLines(string $prefix, int $n): string
    {
        return self::block(self::echoes($prefix, max(1, $n)));
    }

    /** A double-quoted YAML scalar of `$lines` commands `echo <prefix><n>`, each with `$width` more bytes, joined by `\n` escapes. */
    public static function quotedEchoes(string $prefix, int $lines, int $width): string
    {
        return '"' . implode('\n', self::echoes($prefix, $lines, self::padding('x', $width))) . '"';
    }

    /** A job whose first step anchors `$scalar` (a double-quoted YAML scalar) as `&$job` and whose next `$aliases` steps run `*$job`. */
    public static function aliasJob(string $job, string $scalar, int $aliases): string
    {
        return "  {$job}:\n    runs-on: ubuntu-latest\n    steps:\n      - run: &{$job} {$scalar}\n" . str_repeat("      - run: *{$job}\n", $aliases);
    }

    /** A GitHub workflow (job `b`) of `$echoes` echo lines of `$width` more bytes, then the check; `$uses` puts a checkout step first. */
    public static function laterWorkflow(int $echoes, int $width, bool $uses = false): string
    {
        return "on: push\njobs:\n  b:\n    runs-on: ubuntu-latest\n    steps:\n" . ($uses ? "      - uses: actions/checkout@v4\n" : '') . "      - run: |\n"
            . self::block([...self::echoes('b', max(1, $echoes), self::padding('y', $width)), Steps::CHECK]);
    }

    /**
     * The workflow a repository ends with: `b.yml`, 249 echo lines and the check.
     *
     * @return array<string, string>
     */
    public static function laterFile(): array
    {
        return ['.github/workflows/b.yml' => self::laterWorkflow(249, 0)];
    }

    /** A Jenkinsfile of `$echoes` steps `echo`, then the check. */
    public static function jenkins(int $echoes): string
    {
        return ChildInspect::file('jenkins', [...array_fill(0, $echoes, 'echo j'), Steps::CHECK])[1];
    }

    /** The first lines of a Semaphore pipeline named `$name`: the version and an agent. */
    public static function semaphoreHead(string $name): string
    {
        return "version: v1.0\nname: {$name}\nagent:\n  machine:\n    type: e1-standard-2\n    os_image: ubuntu2004\n";
    }

    /** `on:` with `push` and `$n` events GitHub does not have. */
    public static function onWithEvents(int $n): string
    {
        return '[push, ' . implode(', ', array_map(static fn(int $i): string => "e{$i}", range(1, $n))) . ']';
    }

    /** An `if:` of about 1,960 bytes that never holds. */
    public static function neverIf(): string
    {
        $if = "github.event_name == 'zz-never'";
        while (strlen($if) < 1960) {
            $if .= " && contains(github.ref, 'x')";
        }

        return $if;
    }

    /** `$n` steps whose `if:` never holds and has about 2,000 tokens. */
    public static function neverSteps(int $n): string
    {
        return str_repeat("      - if: \"github.event_name == 'zz-never' && " . str_repeat('!', 1990) . "success()\"\n        run: echo never\n", $n);
    }

    /** A GitHub job of 64 cells (a matrix of one key) whose steps are `$steps`. */
    public static function cellsJob(string $name, string $steps): string
    {
        return "  {$name}:\n    runs-on: ubuntu-latest\n    strategy:\n      matrix:\n        a: [" . implode(', ', range(1, 64)) . "]\n    steps:\n{$steps}";
    }

    /**
     * A workflow of one job of 64 cells whose steps are `$steps`, under `on: $on`.
     *
     * @return array<string, string>
     */
    public static function matrixWorkflow(string $on, string $steps): array
    {
        return ['.github/workflows/ci.yml' => "on: {$on}\njobs:\n" . self::cellsJob('t', $steps)];
    }

    /** A GitHub job that spends the work meter: 64 cells and 5 steps whose `if:` never holds and has about 2,000 tokens, read in every cell. */
    public static function meterSpendingJob(): string
    {
        return self::cellsJob('a', self::neverSteps(5));
    }

    /**
     * A Semaphore pipeline that spends the work meter (1,000 `env_vars` read again for each block and each job, 6 blocks of one aliased
     * list of 100 jobs: 606,000 units) and promotes `$promoted` files (a file the meter stops promotes nothing).
     *
     * @param list<string> $promoted
     */
    public static function meterSpendingSemaphore(array $promoted): string
    {
        return self::semaphoreHead('a') . "global_job_config:\n  env_vars:\n" . self::each("    - name: V%04d\n      value: \"1\"\n", 0, 999)
            . "blocks:\n  - name: b0\n    task:\n      jobs: &j\n" . self::each("        - name: j%1\$d\n          commands:\n            - echo j%1\$d\n", 0, 99)
            . self::each("  - name: b%d\n    task:\n      jobs: *j\n", 1, 5)
            . "promotions:\n" . implode('', array_map(static fn(int $i, string $file): string => "  - name: p{$i}\n    pipeline_file: {$file}\n", array_keys($promoted), $promoted));
    }

    /**
     * A `.travis.yml` of `$n` included jobs and `$n` `allow_failures` entries that match none of them.
     *
     * @return array<string, string>
     */
    public static function travisAllowFailures(int $n): array
    {
        return ['.travis.yml' => "language: php\nphp: ['8.3']\nscript: vendor/bin/phpunit\njobs:\n  include:\n"
            . self::each('    - {env: A=%d, script: ' . Steps::CHECK . "}\n", 0, $n - 1) . "  allow_failures:\n" . self::each("    - {env: B=%d}\n", 0, $n - 1)];
    }

    /** A pattern nested `$depth` levels deep: `$open` before the core `a` and `$close` after it at each level. */
    public static function nestedPattern(string $open, string $close, int $depth): string
    {
        return '^' . str_repeat($open, $depth) . 'a' . str_repeat($close, $depth) . '$';
    }

    /** `$n` YAML flow items `<prefix>1`, `<prefix>2`, … */
    public static function flowItems(string $prefix, int $n): string
    {
        return '[' . implode(', ', array_map(static fn(int $i): string => $prefix . $i, range(1, $n))) . ']';
    }

    /**
     * `$n` commands `echo <prefix><i>`, each followed by `$tail`.
     *
     * @return list<string>
     */
    private static function echoes(string $prefix, int $n, string $tail = ''): array
    {
        return array_map(static fn(int $i): string => "echo {$prefix}{$i}{$tail}", range(0, $n - 1));
    }

    /** A blank and `$width` bytes of `$fill`, or nothing. */
    private static function padding(string $fill, int $width): string
    {
        return $width > 0 ? ' ' . str_repeat($fill, $width) : '';
    }

    /**
     * The commands as the lines of a block scalar under a step's `run: |`.
     *
     * @param list<string> $commands
     */
    private static function block(array $commands): string
    {
        return implode('', array_map(static fn(string $command): string => "          {$command}\n", $commands));
    }
}
