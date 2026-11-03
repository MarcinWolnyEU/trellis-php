<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;

/**
 * GitHub Actions workflow walker (no upstream file). Reads
 * `jobs.*.steps[].run`, `jobs.*.steps[].uses` and the job-level
 * `jobs.*.uses` (a reusable workflow) of the parsed YAML, and tolerates a
 * root-level `steps:` list (the shape of the ported upstream tests).
 *
 * Non-gating (collected with a reason, see {@see CiCollector}): a workflow whose
 * `on` is only `workflow_dispatch` (a string, a list or a map; a manual run), a
 * step or job with a literal `continue-on-error: true` or a literal `if: false`
 * (also `${{ false }}`). A `run` whose `shell` — the step's, else the job's `defaults.run.shell`,
 * else the workflow's — decides how a `run` is read: no shell (`bash -e {0}`), `sh` and `dash` have no `pipefail` (`shell: bash` is `-eo pipefail`), and `pwsh`, `powershell` and `cmd`
 * (also the default on a `runs-on: windows-*` job) exit with the status of the last command only, so the commands before it
 * cannot fail the step ({@see CiCommands::NO_PIPEFAIL}, {@see CiCommands::LAST_ONLY}). A custom template (`bash {0}`, `bash -e {0}`,
 * `sh -eo pipefail {0}`) is read for its flags: without `-e` the shell goes on after a failed command ({@see CiCommands::NO_ERREXIT}),
 * without `-o pipefail` a pipeline exits with its last command, and a `pwsh`/`powershell` template runs the last command only.
 * Any other interpreter (`python`, `node`, `ruby`, `perl`, …: that `run` is source, not commands) is not read at all: no command, no
 * non-gating command, an external that says so, which `ci-pipeline` lists. A `shell: ${{ matrix.<key> }}` takes the most permissive shell leg
 * of the literal values the matrix lists (the values that are not shells do not count); any other expression is {@see ShellModes::UNRESOLVED}.
 *
 * A `run` (or `uses`) that is exactly one `${{ matrix.<path> }}` expression
 * is looked up, not evaluated: its literal values are read from that job's
 * `strategy.matrix` (and its `include` entries) and located at the step. A
 * report-only action (the ZAP actions) without a literal `with.fail_action:
 * true` is a non-gating use: it runs but does not gate. Reusable
 * workflows and local composite actions (`uses: ./…`) are recorded as
 * externals and not followed. Other expressions (`${{ }}`) are not evaluated.
 *
 * @phpstan-import-type Walked from CiCollector
 */
final class GithubWalker
{
    private const NEEDS_NEVER = 'the job needs a job that never runs (if: false), so it is skipped too';
    private const MATRIX_RE = '~^\s*\$\{\{\s*matrix\.([\w.-]+)\s*\}\}\s*$~';
    /** ZAP actions that report and do not fail the build unless asked (`with.fail_action: true`; `action-af` has no such input and fails itself). */
    private const ZAP_REPORT_ONLY_RE = '~^zaproxy/action-(?:baseline|full-scan|api-scan)@~';
    /** The Symfony security checker action fails the build unless `with.disable-exit-code` is a literal true. */
    private const SECURITY_CHECKER_RE = '~^symfonycorp/security-checker-action@~';

    /** @var array<string, array{0: int, 1: string|null}> the modes of each shell of the job being read */
    private array $modesOfJob = [];
    /** @var list<string>|null the variables the `env:` of the job being read and of the workflow set */
    private ?array $namesOfJob = null;
    /** No script of the workflow writes to `$GITHUB_ENV`. */
    private bool $envClosed = false;
    /** @var list<array<array-key, mixed>>|null the cells of the matrix of the job being read ({@see GithubWorlds::cells()}) */
    private ?array $cellsOfJob = null;
    private bool $cellsRead = false;

    /** @var array<array-key, mixed> the `env:` of the workflow, which `${{ env.X }}` in a script may read */
    private array $workflowEnv = [];
    /** The {@see CiEnvironment::modes()} of the `env:` of the workflow, and of the job being read with it (round 28: once, not for each step). */
    private int $workflowModes = 0;
    private ?int $envModes = null;
    /** The `defaults.run.working-directory` of the workflow. */
    private mixed $workflowDirectory = null;
    /** @var array<array-key, bool> whether each `working-directory` is a directory of the checkout ({@see self::directoryModes()}) */
    private array $directories = [];
    /**
     * @var list<string|null> the events a run of the workflow can have: its triggers (`on:`), and `null` (not known) when it has none that is read or is called by
     *      another workflow (`workflow_call`: the event is the caller's)
     */
    private array $events = [null];
    /** The most variables of `env:` that are given to the grammar by name; with more, every variable counts as set by the file. */
    private const MAX_NAMES = 64;

    private function __construct(private readonly CiCollector $out, private readonly mixed $workflowShell) {}

    /**
     * @param array<array-key, mixed> $data
     * @return Walked
     */
    public static function walk(array $data, CiBudget $budget): array
    {
        $out = new CiCollector($budget);
        $run = CiWalk::map(CiWalk::map($data['defaults'] ?? null)['run'] ?? null);
        $walker = new self($out, $run['shell'] ?? null);
        $walker->context($data, $run);
        $why = GithubWorlds::triggerReason($data);
        if (GithubWorlds::runsOnlyWhenCalled($data)) {
            $out->external(ReusableWorkflows::MARK);
        }
        $walker->steps($data['steps'] ?? null, [], null, $why);
        $jobs = CiWalk::map($data['jobs'] ?? null);
        $blocked = self::blockedJobs($jobs, $budget, static fn(): iterable => GithubWorlds::each(null, [], $walker->events, null));
        foreach ($jobs as $id => $job) {
            $budget->node();
            if (is_array($job)) {
                $walker->job($job, $why, isset($blocked[(string) $id]));
            }
        }

        return $out->result();
    }

    /**
     * What the workflow says for every step: its `env:`, the `working-directory` of its `defaults.run`, and the events that start it.
     *
     * @param array<array-key, mixed> $data
     * @param array<array-key, mixed> $run the `defaults.run` of the workflow
     */
    private function context(array $data, array $run): void
    {
        $this->workflowDirectory = $run['working-directory'] ?? null;
        $this->workflowEnv = CiWalk::map($data['env'] ?? null);
        $this->workflowModes = CiEnvironment::modes($this->workflowEnv);
        $this->events = GithubWorlds::events($data['on'] ?? $data[1] ?? null);
        // (an `env.X` that no `env:` sets is empty in every run unless a script writes the variable for the steps after it)
        // (round 29: the strings of the encoding, each once, not the encoding: CiWalk::texts())
        $this->envClosed = !CiWalk::mentions(CiWalk::texts($data['jobs'] ?? null, $this->out->budget, true), 'GITHUB_ENV');
    }

    /**
     * The jobs that are not shown to run: the ones with a literal `if: false`, the ones whose `if:` the allow-list does not credit in any run the workflow
     * can have (round 23: `github.event_name == 'pull_request'` in a workflow that runs on `push`, `contains('abc', 'zz')`; {@see GreenCondition::gates()}),
     * and, transitively, the ones that `needs:` such a job (GitHub skips a job whose needed job was skipped, unless its own `if:` uses a status function; a
     * job with one is kept in the set all the same, so that nothing is claimed that cannot be shown). A `continue-on-error` job does not block its dependents. Every
     * job and every `needs` entry is charged to the budget, and the walk is breadth-first with a seen set, so a cycle ends it.
     *
     * @param array<array-key, mixed> $jobs
     * @param Closure(): iterable<array{event?: string|null, job?: bool}> $worlds the runs the workflow can have, for the `if:` of a job (each world charged to the work meter as it is read: round 28)
     * @return array<string, true> job id => true
     */
    private static function blockedJobs(array $jobs, CiBudget $budget, Closure $worlds): array
    {
        $seeds = [];
        $dependents = [];
        foreach ($jobs as $id => $job) {
            $id = (string) $id;
            $budget->node();
            if (!is_array($job)) {
                continue;
            }
            if (CiWalk::isFalse($job['if'] ?? null) || CiWalk::runsOnFailure($job['if'] ?? null) || !GreenCondition::gates($job['if'] ?? null, $worlds())) {
                $seeds[] = $id;
            }
            foreach (self::needs($job) as $need) {
                $budget->node();
                $dependents[$need][] = $id;
            }
        }

        return CiWalk::reach($seeds, $dependents, $budget);
    }

    /**
     * The job ids a job `needs:` (a string or a list).
     *
     * @param array<array-key, mixed> $job
     * @return list<string>
     */
    private static function needs(array $job): array
    {
        $needs = $job['needs'] ?? null;

        return array_values(array_filter(is_string($needs) ? [$needs] : CiWalk::list($needs), is_string(...)));
    }
    /**
     * Why a job is not read as one that gates: a key that is not on the list of its position, or (round 24) a matrix that has no combination left once
     * `exclude:` is applied, so that the job does not run.
     *
     * @param array<array-key, mixed> $job
     */
    private static function emptyMatrix(array $job, CiBudget $budget): ?string
    {
        return self::keyReason('github.job', $job, 'job') ?? (GithubWorlds::cells($job, $budget) === [] ? 'strategy: matrix: excludes every combination, so the job does not run' : null);
    }

    /** Why what stands at a position is not credited (round 24): it has a key that is not on the list of the position ({@see CiKeys}); `null` when it has none. */
    private static function keyReason(string $position, mixed $map, string $what): ?string
    {
        // (a job is read with its `strategy:`)
        $key = CiKeys::unknown($position, $map) ?? ($what === 'job' ? CiKeys::unknown('github.strategy', CiWalk::map($map)['strategy'] ?? null) : null);

        return $key === null ? null : "the key {$key}: of the {$what} is not one that is read";
    }

    /** @param array<array-key, mixed> $job */
    private function job(array $job, ?string $why, bool $blocked): void
    {
        $this->modesOfJob = [];
        [$this->namesOfJob, $this->envModes, $this->cellsRead] = [null, null, false];
        $why ??= $this->nonGatingReason($job, null) ?? ($blocked ? self::NEEDS_NEVER : self::emptyMatrix($job, $this->out->budget));
        if (is_string($job['uses'] ?? null)) {
            $this->addUses($job['uses'], $job, $why, []);
        }
        $this->steps($job['steps'] ?? null, $job, CiWalk::map(CiWalk::map($job['defaults'] ?? null)['run'] ?? null)['shell'] ?? null, $why);
    }

    /** @param array<array-key, mixed> $job */
    private function steps(mixed $steps, array $job, mixed $jobShell, ?string $why): void
    {
        foreach (CiWalk::list($steps) as $step) {
            $this->out->budget->node();
            if (is_array($step)) {
                $this->step($step, $job, $step['shell'] ?? $jobShell ?? $this->workflowShell, $why ?? $this->nonGatingReason($step, $job) ?? self::keyReason('github.step', $step, 'step'));
            }
        }
    }

    /**
     * @param array<array-key, mixed> $step
     * @param array<array-key, mixed> $job
     */
    private function step(array $step, array $job, mixed $shell, ?string $why): void
    {
        if (is_string($step['run'] ?? null)) {
            [$modes, $notShell] = $this->modes($shell, $job);
            if ($notShell === null) {
                $env = CiWalk::map($step['env'] ?? null);
                // (round 23: an `env:` that sets `SHELLOPTS`, `BASH_ENV`, `PATH`, … starts the shell in a way the reading does not follow)
                // (round 28: the modes of the variables are the modes of each level's, and the job's and the workflow's are read once)
                $levels = CiEnvironment::modes($env) | ($this->envModes ??= CiEnvironment::modes(CiWalk::map($job['env'] ?? null)) | $this->workflowModes);
                $this->addCommands($step['run'], $job, $why, $modes | $this->directoryModes($step, $job) | $levels, $env);
            } else {
                $this->out->external(CiCollector::NOT_READ . $notShell);
            }
        }
        if (is_string($step['uses'] ?? null)) {
            $this->addUses($step['uses'], $job, $why, CiWalk::map($step['with'] ?? null));
        }
    }

    /**
     * @param array<array-key, mixed> $job
     * @param array<array-key, mixed> $stepEnv
     */
    private function addCommands(string $run, array $job, ?string $why, int $modes, array $stepEnv): void
    {
        $values = $this->matrixValues($run, $job);
        // an expression of a script is replaced by its value before the shell reads it: one that may hold shell syntax is marked, and the grammar credits nothing
        $known = fn(string $expression): ?array => $this->expressionValues($expression, $job, $stepEnv);
        $names = $this->envNames($job, $stepEnv);
        // (round 28: the variables in force are copied for each step and read for each command: charged to the work meter)
        CiRegex::copies(count($stepEnv) + count(CiWalk::map($job['env'] ?? null)) + count($this->workflowEnv));
        $env = $stepEnv + CiWalk::map($job['env'] ?? null) + $this->workflowEnv;
        foreach ($values as $command) {
            // (round 23: the values the workflow is known to give a variable or an expression among the arguments of a check)
            CiRegex::copies(count($env));
            $given = $this->out->arguments($command, $env, $known);
            $this->out->command($command, $why, $values === [$run] ? null : $run, false, $modes | (ExpressionWords::unsafe($command, $known) ? CiCommands::EXPRESSION : 0), [...$names, ...$given]);
        }
    }

    /**
     * The mode of a `working-directory` (round 22): none, a literal directory of the checkout ({@see GrammarTests::cdTarget()}: the script starts after a `cd` into
     * it, and a test of a path is then no guard), or anything else (`/tmp`, `..`, an expression: no guard of any kind is credited). The directory is the step's,
     * else the one of the `defaults.run` of the job, else of the workflow.
     *
     * @param array<array-key, mixed> $step
     * @param array<array-key, mixed> $job
     */
    private function directoryModes(array $step, array $job): int
    {
        $directory = $step['working-directory'] ?? CiWalk::map(CiWalk::map($job['defaults'] ?? null)['run'] ?? null)['working-directory'] ?? $this->workflowDirectory;
        if ($directory === null) {
            return 0;
        }

        // (round 29: each directory once: the one of the job or of the workflow was read again for every step)
        return is_string($directory) && ($this->directories[$directory] ??= GrammarTests::cdTarget('cd ' . $directory) !== null) ? CiCommands::CWD_INSIDE : CiCommands::CWD_OUTSIDE;
    }

    /**
     * The variables the workflow sets for a step with `env:` (the step, the job, the workflow): a test of one of them in the script tests what the file says, not
     * the environment, and is no guard (`env: SKIP: '1'` makes `[ -z "$SKIP" ] && check` skip the check on every run). `*` stands for every variable.
     *
     * @param array<array-key, mixed> $job
     * @param array<array-key, mixed> $stepEnv
     * @return list<string>
     */
    private function envNames(array $job, array $stepEnv): array
    {
        $names = $this->namesOfJob ??= self::names(CiWalk::map($job['env'] ?? null) + $this->workflowEnv);

        return $stepEnv === [] ? $names : self::names($stepEnv + array_fill_keys($names, true));
    }

    /**
     * @param array<array-key, mixed> $env
     * @return list<string>
     */
    private static function names(array $env): array
    {
        CiRegex::copies(count($env));
        return count($env) > self::MAX_NAMES || isset($env['*']) ? ['*'] : array_map(strval(...), array_keys($env));
    }

    /**
     * The runs the workflow can have for a step of the job, for its `if:` ({@see GithubWorlds}); the cells of the matrix are read once for a job. A job (`$job` is
     * `null`) has the events only.
     *
     * @param array<array-key, mixed>|null $job
     * @param array<array-key, mixed> $stepEnv
     * @param array<array-key, mixed>|null $matrixOf the job whose `continue-on-error` is read (round 23): it may read the matrix, where the `if:` of a job may not
     * @return Closure(): iterable<array{event?: string|null, os?: string|null, late?: string|null, matrix?: array<array-key, mixed>|null, env?: array<string, string>, exprs?: array<string, string>, job?: bool, open?: list<string>|null}>
     */
    private function worlds(?array $job, array $stepEnv, ?array $matrixOf = null): Closure
    {
        if (!$this->cellsRead && ($job ?? $matrixOf) !== null) {
            [$this->cellsOfJob, $this->cellsRead] = [GithubWorlds::cells($job ?? $matrixOf, $this->out->budget), true];
        }
        $cells = ($job ?? $matrixOf) === null ? null : $this->cellsOfJob;
        // (round 27 counted the runs before they are built, at most 524,288 for a file; round 28 charges them to the work meter, one unit each)
        CiRegex::work(count($cells ?? [null]) * count($this->events));
        // (round 29: the levels of `env:` are joined when a world is read, F6)
        $levels = $job === null ? [] : [$stepEnv, CiWalk::map($job['env'] ?? null), $this->workflowEnv];

        return fn(): iterable => GithubWorlds::each($job, $levels, $this->events, $cells, $job !== null && $this->envClosed);
    }

    /**
     * The literal values a `matrix.x` or `env.X` expression can have in a step, or `null` when it is not a list of scalars (`env` is read at the step, the job and the workflow).
     *
     * @param array<array-key, mixed> $job
     * @param array<array-key, mixed> $stepEnv
     * @return list<string>|null
     */
    private function expressionValues(string $expression, array $job, array $stepEnv): ?array
    {
        [$context, $path] = explode('.', $expression, 2);
        if ($context === 'matrix') {
            $matrix = CiWalk::map(CiWalk::map($job['strategy'] ?? null)['matrix'] ?? null);
            $found = $this->lookup($matrix, explode('.', $path), true);
            foreach (CiWalk::list($matrix['include'] ?? null) as $entry) {
                array_push($found, ...$this->lookup($entry, explode('.', $path), true));
            }

            return $found;
        }
        $found = [];
        foreach ([$stepEnv, CiWalk::map($job['env'] ?? null), $this->workflowEnv] as $env) {
            if (isset($env[$path])) {
                if (!is_scalar($env[$path])) {
                    return null;
                }
                $found[] = (string) $env[$path];
            }
        }

        return $found;
    }

    /**
     * @param array<array-key, mixed> $job
     * @param array<array-key, mixed> $with
     */
    private function addUses(string $uses, array $job, ?string $why, array $with): void
    {
        foreach ($this->matrixValues($uses, $job) as $value) {
            $this->out->uses($value, $why ?? self::reportOnlyReason($value, $with));
            if (self::isExternal($value)) {
                $this->out->external('uses: ' . $value);
            }
        }
    }

    /**
     * The value itself, or — when it is exactly one `${{ matrix.<path> }}` — the literal values the job's matrix lists.
     *
     * @param array<array-key, mixed> $job
     * @return list<string>
     */
    private function matrixValues(string $value, array $job): array
    {
        if (preg_match(self::MATRIX_RE, $value, $match) !== 1) {
            return [$value];
        }
        $matrix = CiWalk::map(CiWalk::map($job['strategy'] ?? null)['matrix'] ?? null);
        $path = explode('.', $match[1]);
        $values = $this->lookup($matrix, $path);
        foreach (CiWalk::list($matrix['include'] ?? null) as $entry) {
            array_push($values, ...$this->lookup($entry, $path));
        }

        return $values;
    }

    /**
     * The strings at `$path` below `$node` (lists are walked element by element).
     *
     * @param list<string> $path
     * @param bool $scalars the numbers and booleans too (an expression in a script is their text), a map being no scalar
     * @return list<string>
     */
    private function lookup(mixed $node, array $path, bool $scalars = false): array
    {
        $this->out->budget->node();
        if ($path === []) {
            return $scalars ? CiWalk::scalars($node, $this->out->budget) : CiWalk::strings($node, $this->out->budget);
        }
        if (is_array($node) && array_is_list($node)) {
            $found = [];
            foreach ($node as $item) {
                array_push($found, ...$this->lookup($item, $path, $scalars));
            }

            return $found;
        }
        $key = array_shift($path);

        return is_array($node) && isset($node[$key]) ? $this->lookup($node[$key], $path, $scalars) : [];
    }

    /**
     * The {@see CiCommands} modes of a `run` in `$shell`, and why its commands do not gate when the shell is not one: a POSIX shell
     * is read for its flags (`bash` is `-eo pipefail`, `sh` is `-e`, a template says its own); PowerShell and `cmd`, written or the
     * default of a Windows runner, exit with the last command's status; no shell is `bash -e {0}`.
     *
     * @param array<array-key, mixed> $job
     * @return array{0: int, 1: string|null}
     */
    private function modes(mixed $shell, array $job): array
    {
        // the same shell is asked for by every step of a job: a matrix is resolved once per job and shell
        CiRegex::bytesOf($shell);
        $key = is_string($shell) ? trim($shell) : '';

        return $this->modesOfJob[$key] ??= $this->readModes($key, $job);
    }

    /**
     * @param array<array-key, mixed> $job
     * @return array{0: int, 1: string|null}
     */
    private function readModes(string $name, array $job): array
    {
        if (preg_match(self::MATRIX_RE, $name) === 1) {
            return $this->matrixModes($name, $job);
        }
        if ($name === '') {
            // no shell: `bash -e {0}` (no pipefail) on Linux and macOS, `pwsh` on Windows
            $modes = $this->defaultModes($job['runs-on'] ?? null, $job);
            // a job in a container runs `bash` when the image has it and `sh` when it does not
            $container = $job['container'] ?? null;

            return [isset($job['container']) && ($modes & CiCommands::LAST_ONLY) === 0 ? $modes | ShellImages::modes(is_array($container) ? ($container['image'] ?? null) : $container) : $modes, null];
        }

        return ShellModes::of($name, true);
    }

    /**
     * The modes of a `shell: ${{ matrix.<key> }}`: the most permissive shell among the literal values the matrix lists (a check gates if it
     * gates on one leg), the values that are not shells not counting; no values, or a value that is an expression, is a shell nothing is known
     * about. Every leg a non-shell: the step is not read.
     *
     * @param array<array-key, mixed> $job
     * @return array{0: int, 1: string|null}
     */
    private function matrixModes(string $expression, array $job): array
    {
        $legs = $this->matrixValues($expression, $job);
        $best = null;
        $notShell = null;
        foreach ($legs as $leg) {
            [$modes, $why] = ShellModes::of(trim($leg), true);
            $notShell ??= $why;
            if ($why === null && ($best === null || self::restriction($modes) < self::restriction($best))) {
                $best = $modes;
            }
        }

        return [$best ?? ($legs === [] ? ShellModes::UNRESOLVED : 0), $best === null ? $notShell : null];
    }

    /** How much of a script a shell loses: only the last command counts (3), no `-e` (2), no `pipefail` (1). */
    private static function restriction(int $modes): int
    {
        return (($modes & CiCommands::LAST_ONLY) !== 0 ? 3 : 0) + (($modes & CiCommands::NO_ERREXIT) !== 0 ? 2 : 0) + (($modes & CiCommands::NO_PIPEFAIL) !== 0 ? 1 : 0);
    }

    /**
     * The modes of a `run` with no shell, from the runner: `pwsh` on Windows (the last command only), `bash -e {0}` elsewhere. A `runs-on`
     * that is exactly one `${{ matrix.<key> }}` takes the most permissive of its literal legs (a check gates if it gates on one); one with
     * an expression whose runner is not known (it does not start with `ubuntu`, `macos`, `linux` or `windows`) is {@see ShellModes::UNRESOLVED}.
     *
     * @param array<array-key, mixed> $job
     */
    private function defaultModes(mixed $runsOn, array $job): int
    {
        $labels = array_values(array_filter(is_string($runsOn) ? [$runsOn] : CiWalk::list($runsOn), is_string(...)));
        if (count($labels) === 1 && preg_match(self::MATRIX_RE, $labels[0]) === 1) {
            $legs = $this->matrixValues($labels[0], $job);

            return $legs === [] ? ShellModes::UNRESOLVED : min(array_map(self::runnerModes(...), $legs));
        }

        // (round 29: the labels are charged before they are joined: a list of aliases of a long label was joined first, a fatal at 128M)
        $this->out->budget->bytes(array_sum(array_map(strlen(...), $labels)) + count($labels));

        return self::runnerModes(implode(' ', $labels));
    }

    /** The modes of a run with no shell on the runner `$label` (several labels: one string); the least restrictive of a list that has a Windows one. */
    private static function runnerModes(string $label): int
    {
        $label = strtolower(trim($label));
        $windows = $label !== '' && preg_match('~(?:^|\s)windows~', $label) === 1;
        if (str_contains($label, '${{') && !$windows && preg_match('~^(?:ubuntu|macos|linux)~', $label) !== 1) {
            return ShellModes::UNRESOLVED;
        }

        return $windows ? CiCommands::LAST_ONLY | CiCommands::POWERSHELL : CiCommands::NO_PIPEFAIL;
    }

    /**
     * A reusable workflow of another repository, or a local composite action: recorded, not followed. A local
     * reusable workflow (`./.github/workflows/x.yml`) is not external — that directory is read as a workflow itself.
     */
    private static function isExternal(string $uses): bool
    {
        if (str_starts_with($uses, './.github/workflows/')) {
            return false;
        }

        return preg_match('~^\./|\.github/workflows/[^@]+\.ya?ml(?:@|$)~', $uses) === 1;
    }

    /**
     * Why an action reports without failing the build, given the step's literal `with:` values; `null` when it gates.
     *
     * @param array<array-key, mixed> $with
     */
    private static function reportOnlyReason(string $uses, array $with): ?string
    {
        if (preg_match(self::ZAP_REPORT_ONLY_RE, $uses) === 1 && !CiWalk::isTrue($with['fail_action'] ?? null)) {
            return 'it reports and does not fail the build unless with.fail_action is true';
        }

        return preg_match(self::SECURITY_CHECKER_RE, $uses) === 1 && (CiWalk::isTrue($with['disable-exit-code'] ?? null) || in_array($with['disable-exit-code'] ?? null, [1, '1'], true))
            ? 'with.disable-exit-code is a literal 1 or true'
            : null;
    }

    /**
     * Why a step or job does not gate: a literal `continue-on-error: true` or `if: false`, or an `if:` that the allow-list of {@see GreenCondition::gates()} does
     * not credit, or (round 23) a `continue-on-error` that is not shown to be false in a run the `if:` lets through; `null` when it does.
     *
     * @param array<array-key, mixed> $node
     * @param array<array-key, mixed>|null $job the job of a step; `null` for a job
     */
    private function nonGatingReason(array $node, ?array $job): ?string
    {
        $unless = $node['continue-on-error'] ?? null;
        $if = $node['if'] ?? null;
        $literal = CiWalk::isTrue($unless) ? 'continue-on-error: true' : self::literalReason($if);
        $bare = $unless === null || $unless === false;
        if ($literal !== null || ($if === null && $bare)) {
            return $literal;
        }

        return $this->worldReason($node, $job, $bare ? null : $unless);
    }

    /**
     * Why the `if:` of a step or a job and its `continue-on-error` (`null` for none) do not gate in the runs the workflow can have, or `null` when they do.
     *
     * @param array<array-key, mixed> $node
     * @param array<array-key, mixed>|null $job the job of a step; `null` for a job
     */
    private function worldReason(array $node, ?array $job, mixed $unless): ?string
    {
        $if = $node['if'] ?? null;
        $worlds = $this->worlds($job, CiWalk::map($node['env'] ?? null), $job === null && $unless !== null ? $node : null);
        if ($if !== null && !GreenCondition::gates($if, $worlds())) {
            return 'if: is not one that the policy of the repository decides (success(), always(), a test of github, matrix, env, inputs or vars), or is false';
        }

        return $unless === null || GreenCondition::gates($if, $worlds(), $unless) ? null : 'continue-on-error: is not shown to be false in a run that the if: lets through';
    }

    /** Why an `if:` does not gate whatever the run is: it runs after a failure only, or is a literal `false`; `null` for any other. */
    private static function literalReason(mixed $if): ?string
    {
        if (CiWalk::runsOnFailure($if)) {
            return 'if: failure() or cancelled()';
        }
        if (GreenCondition::isFalse($if)) {
            return 'if: is false on a green run (failure(), cancelled(), !success())';
        }

        return CiWalk::isFalse($if) ? 'if: false' : null;
    }
}
