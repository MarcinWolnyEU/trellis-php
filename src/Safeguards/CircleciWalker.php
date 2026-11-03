<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * CircleCI walker (no upstream file). Reads `jobs.<id>.steps[]` and the
 * `commands.<id>.steps[]` a step reaches. A step is a string (a built-in or a
 * reusable command name) or a one-key map: `run` as a string, or as a map
 * with a `command` (a `background: true` run or a `when: on_fail` run does
 * not gate and is collected as non-gating); `when` / `unless` hold nested
 * `steps`, which are read too (non-gating when the condition never lets them run, or is not read: {@see CircleciLogic}); any other key may name a
 * reusable command.
 *
 * Without a `workflows` map CircleCI runs the job named `build` and no other (its implicit workflow, round 19: every job of the file
 * was read before). When a `workflows` map exists only the jobs it names count (a `jobs` entry
 * is a string or a single-key map); a job named only by a workflow whose `when:` or `unless:` never lets it run is non-gating, a job no workflow
 * names is not run and not read. A reusable command counts only when a step
 * reaches it, transitively and cycle-safe. A workflow job that `requires:` an `approval` job (`type: approval`, a hold that waits for a
 * person), directly or through the jobs it requires, does not run by itself and is non-gating. Round 24: `<< parameters.x >>` is the value the
 * workflow entry passes, else the default of the job; `<< pipeline.parameters.x >>` the default of the file; the `shell:` of an executor is the
 * shell of the jobs that name it. `orbs:` and `setup: true` are recorded as externals and never
 * followed. Round 23: the `environment:` of a job, of its executor, of its first container and of a `run` are the variables the file sets for the commands
 * ({@see CiEnvironment}): a test of one in a script is no guard on the environment.
 *
 * @phpstan-import-type Walked from CiCollector
 */
final class CircleciWalker
{
    /** @var list<array{name: string, why: ?string, shell: ?string}> */
    private array $reached = [];
    /** @var array<string, list<string>|null> the variables the job being read sets for its commands */
    private array $env = [];
    /** @var array<string, list<string>|null> the variables of every job that is read: a variable that two jobs set is one whose value is not written out */
    private array $every = [];
    /** @var list<array<string, mixed>>|null the parameters of the job being read, once for each workflow entry that runs it; `null` in a reusable command, whose parameters are not followed */
    private ?array $instances = null;
    /** The words of a workflow job that are no parameter of the job (docs, "Reserved parameter names", and the keys of a workflow job). */
    private const RESERVED = ['requires' => 1, 'name' => 1, 'context' => 1, 'type' => 1, 'filters' => 1, 'matrix' => 1, 'pre-steps' => 1, 'post-steps' => 1, 'serial-group' => 1, 'override-with' => 1];

    /** @param array<string, mixed> $reusable */
    private function __construct(private readonly array $reusable, private readonly CiCollector $out) {}

    /**
     * @param array<array-key, mixed> $data
     * @return Walked
     */
    public static function walk(array $data, CiBudget $budget): array
    {
        $out = new CiCollector($budget);
        $walker = new self(CiWalk::map($data['commands'] ?? null), $out);
        $pipeline = self::defaults($data['parameters'] ?? null, 'pipeline.parameters.');
        $selected = self::workflowJobs($data['workflows'] ?? null, $pipeline, $budget);
        foreach (CiWalk::map($data['jobs'] ?? null) as $id => $job) {
            $job = CiWalk::map($job);
            $why = self::reasonFor((string) $id, $selected);
            if ($why !== false) {
                // the variables of the job and of its first container over those of its executor; round 24: the `shell:` of the executor is the one of
                // the job's steps unless the job sets its own
                $executor = self::executorOf($job, CiWalk::map($data['executors'] ?? null));
                $walker->env = self::ownVariables($job) + self::ownVariables($executor);
                $walker->readJob($job + array_intersect_key($executor, ['shell' => true]), $why, $selected[(string) $id]["passed"] ?? [[]], $pipeline);
            }
        }
        $walker->instances = null;
        $walker->readReusable();
        foreach (self::externals($data) as $label) {
            $out->external($label);
        }

        return $out->result();
    }

    /**
     * Read the steps of a job, with the parameters each workflow entry that runs it passes over the defaults of the job and of the pipeline.
     *
     * @param array<array-key, mixed> $job
     * @param list<array<string, mixed>> $passed
     * @param array<string, mixed> $pipeline
     */
    private function readJob(array $job, ?string $why, array $passed, array $pipeline): void
    {
        $unread = CiKeys::unknown('circleci.job', $job);
        $defaults = self::defaults($job['parameters'] ?? null, 'parameters.') + $pipeline;
        // (round 28: the variables of every job so far, and the parameters for each workflow entry, are copied for each job: charged to the work meter)
        CiRegex::copies(2 * count($this->every) + count($this->env) + count($passed) * count($defaults));
        $this->every = array_fill_keys(array_keys(array_intersect_key($this->every, $this->env)), null) + $this->every + $this->env;
        $this->instances = array_map(static fn(array $given): array => $given + $defaults, $passed);
        $why ??= $unread === null ? self::missing($job, $this->instances) : "the key {$unread}: of the job is not one that is read";
        $this->steps($job['steps'] ?? null, $why, self::shellOf($job));
    }

    /**
     * Why a workflow entry of the job does not compile (round 24): a parameter without a default is required, and an entry does not pass it.
     *
     * @param array<array-key, mixed> $job
     * @param list<array<string, mixed>> $instances
     */
    private static function missing(array $job, array $instances): ?string
    {
        $declared = array_map(static fn(int|string $name): string => 'parameters.' . $name, array_keys(CiWalk::map($job['parameters'] ?? null)));
        foreach ($instances as $instance) {
            if (array_diff($declared, array_keys($instance)) !== []) {
                return 'a parameter of the job has no default, and a workflow entry does not pass it';
            }
        }

        return null;
    }

    /**
     * Whether a job is read and why it does not gate: `false` when it is not read. Without `workflows` CircleCI runs the job named `build`
     * (its implicit workflow) and no other job of the file.
     *
     * @param array<string, array{why: string|null, passed: list<array<string, mixed>>}>|null $selected
     */
    private static function reasonFor(string $id, ?array $selected): string|false|null
    {
        if ($selected === null) {
            return $id === 'build' ? null : false;
        }

        return isset($selected[$id]) ? $selected[$id]['why'] : false;
    }

    /**
     * The value of each parameter of a `parameters:` map that has a default, by its reference (`parameters.x`, `pipeline.parameters.x`): a parameter
     * without one is required, and has no value here.
     *
     * @return array<string, mixed>
     */
    private static function defaults(mixed $parameters, string $prefix): array
    {
        $values = [];
        foreach (CiWalk::map($parameters) as $name => $parameter) {
            if (array_key_exists('default', CiWalk::map($parameter))) {
                $values[$prefix . $name] = $parameter['default'];
            }
        }

        return $values;
    }

    /**
     * The executor a job names in `executor:`, as the file defines it (`[]` when it names none, or one the file does not define).
     *
     * @param array<array-key, mixed> $job
     * @param array<array-key, mixed> $executors
     * @return array<array-key, mixed>
     */
    private static function executorOf(array $job, array $executors): array
    {
        $executor = $job['executor'] ?? null;
        $name = is_string($executor) ? $executor : (CiWalk::map($executor)['name'] ?? null);

        return is_string($name) ? CiWalk::map($executors[$name] ?? null) : [];
    }

    /**
     * The variables of the `environment:` of a job or an executor, and of its first container.
     *
     * @param array<array-key, mixed> $node
     * @return array<string, list<string>|null>
     */
    private static function ownVariables(array $node): array
    {
        $container = CiWalk::map(CiWalk::list($node['docker'] ?? null)[0] ?? null);

        return CiEnvironment::ofMap($node['environment'] ?? null, false) + CiEnvironment::ofMap($container['environment'] ?? null, false);
    }

    /**
     * Read each reusable command a step reached, once per gating and non-gating reach, following the commands those reach. A command may be reached from
     * several jobs and is read once: its commands are given the variables of every job of the file.
     */
    private function readReusable(): void
    {
        $seen = [];
        for ($i = 0; $i < count($this->reached); $i++) {
            $reach = $this->reached[$i];
            $key = $reach['name'] . ($reach['why'] === null ? "\0g" : "\0n");
            if (!isset($seen[$key]) && isset($this->reusable[$reach['name']])) {
                $seen[$key] = true;
                $this->env = $this->every;
                $command = CiWalk::map($this->reusable[$reach['name']]);
                // (round 24: a reusable command with a key that is not on its list is not read as one that gates)
                $unread = CiKeys::unknown('circleci.command', $command);
                $this->steps($command['steps'] ?? null, $reach['why'] ?? ($unread === null ? null : "the key {$unread}: of the command is not one that is read"), $reach['shell']);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $data
     * @return list<string>
     */
    private static function externals(array $data): array
    {
        return [
            ...(isset($data['orbs']) ? ['orbs:'] : []),
            ...(CiWalk::isTrue($data['setup'] ?? null) ? ['setup: true'] : []),
        ];
    }

    /**
     * The jobs the `workflows` map selects, each with the reason it does not gate (`null` when some enabled workflow
     * names it) and the parameters each entry that runs it passes (those of the entries that gate, when one does), or `null` when there is no such map.
     *
     * @param array<string, mixed> $pipeline the defaults of the pipeline parameters
     * @return array<string, array{why: string|null, passed: list<array<string, mixed>>}>|null
     */
    private static function workflowJobs(mixed $workflows, array $pipeline, CiBudget $budget): ?array
    {
        if (CiWalk::map($workflows) === []) {
            return null;
        }
        $names = [];
        foreach (array_diff_key(CiWalk::map($workflows), ['version' => 1]) as $workflow) {
            $workflow = CiWalk::map($workflow);
            foreach (self::jobNames($workflow, $budget) as $name => [$held, $passed]) {
                // (round 24: the workflow's when: and unless: are read with what the entry knows of its pipeline, and joined to the conditions of its
                // steps)
                $why = self::offReason($workflow, $pipeline + array_intersect_key($passed, ['pipeline.git.tag' => 1, 'pipeline.git.branch' => 1])) ?? $held;
                $passed['@workflow'] = array_intersect_key($workflow, ['when' => 1, 'unless' => 1]);
                $known = $names[$name] ?? ['why' => $why, 'passed' => []];
                // (the parameters of the entries that gate; of every entry, as long as none does)
                $names[$name] = $why === null && $known['why'] !== null ? ['why' => null, 'passed' => [$passed]] : ['why' => $known['why'], 'passed' => $why === $known['why'] || $why === null ? [...$known['passed'], $passed] : $known['passed']];
            }
        }

        return $names;
    }

    /**
     * The job names a workflow lists (a `jobs` entry is a string or a single-key map), each with the reason the job does
     * not run by itself, or `null`: an approval job (`type: approval`) is waited for by a person, and a job that `requires:`
     * one, directly or through other required jobs, waits too. `requires:` names the `name:` of a job when it has one.
     *
     * Round 24: a job whose `filters:` let no branch and no tag through, or are not read, and a job with a `type:` or a `matrix:` (its parameters come
     * from the matrix, and are not followed), does not run by itself either, nor does a job that requires one. The pipelines for a branch and for a tag
     * are read apart: a job that runs for tags only and requires a job without tag filters waits in every pipeline (docs: a job "requires" a job "must
     * also have tag filters" to run for tags).
     *
     * @param array<array-key, mixed> $workflow
     * @return array<string, array{0: string|null, 1: array<string, mixed>}> job key => why it waits, and the parameters the entry passes
     */
    private static function jobNames(array $workflow, CiBudget $budget): array
    {
        $keys = [];
        $idle = [CircleciLogic::BRANCHES => [], CircleciLogic::TAGS => []];
        $dependents = [];
        $requires = [];
        $passed = [];
        foreach (CiWalk::list($workflow['jobs'] ?? null) as $entry) {
            $budget->node();
            $job = self::job($entry);
            if ($job === null) {
                continue;
            }
            [$key, $name, $config] = $job;
            $keys[$key] = $name;
            $passed[$key] = self::passed($config);
            foreach ($idle as $kind => $names) {
                (self::kinds($config) & $kind) !== 0 || $idle[$kind][] = $name;
            }
            foreach (self::required($config['requires'] ?? null) as $required) {
                $budget->node();
                $dependents[$required][] = $name;
                $requires[$name][] = $required;
            }
        }
        [$passed, $never] = self::withRequired($keys, $passed, $requires, $budget);
        $waiting = $never + array_intersect_key(CiWalk::reach($idle[CircleciLogic::BRANCHES], $dependents, $budget), CiWalk::reach($idle[CircleciLogic::TAGS], $dependents, $budget));
        $names = [];
        foreach ($keys as $key => $name) {
            $names[$key] = [isset($waiting[$name]) ? 'the job is an approval (type:), has a matrix:, has filters: that let no branch or tag through or are not read, or requires such a job' : null, $passed[$key]];
        }

        return $names;
    }

    /**
     * The facts of the pipeline each entry runs in, with those of the jobs it requires (round 24: a job runs where every job it requires runs; `prep`
     * filtered to the branch `nope` makes the job that requires it run on `nope` only), and the entries whose facts contradict each other, which never run.
     *
     * @param array<string, string> $keys job key => entry name
     * @param array<string, array<string, mixed>> $passed job key => what the entry passes, with its own facts
     * @param array<string, list<string>> $requires entry name => the names it requires
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, true>}
     */
    private static function withRequired(array $keys, array $passed, array $requires, CiBudget $budget): array
    {
        $own = [];
        foreach ($keys as $key => $name) {
            $own[$name] = array_intersect_key($passed[$key], ['pipeline.git.tag' => 1, 'pipeline.git.branch' => 1]);
        }
        $memo = [];
        $never = [];
        foreach ($keys as $key => $name) {
            $facts = self::factsOf($name, $requires, $own, $memo, $budget);
            $facts === null ? $never[$name] = true : $passed[$key] = $facts + $passed[$key];
        }

        return [$passed, $never];
    }

    /**
     * The facts of an entry with those of the entries it requires, read once each; `null` when two of them name different values.
     *
     * @param array<string, list<string>> $requires
     * @param array<string, array<string, mixed>> $own
     * @param array<string, array<string, mixed>|false|null> $memo (`false`: being read, a cycle adds nothing)
     * @return array<string, mixed>|null
     */
    private static function factsOf(string $name, array $requires, array $own, array &$memo, CiBudget $budget): ?array
    {
        if (array_key_exists($name, $memo)) {
            return $memo[$name] === false ? [] : $memo[$name];
        }
        $memo[$name] = false;
        $facts = $own[$name] ?? [];
        foreach ($requires[$name] ?? [] as $required) {
            $budget->node();
            $facts = self::merged($facts, self::factsOf($required, $requires, $own, $memo, $budget));
            if ($facts === null) {
                return $memo[$name] = null;
            }
        }

        return $memo[$name] = $facts;
    }

    /**
     * Two sets of facts as one, or `null` when one is `null` or they name different values for one fact.
     *
     * @param array<string, mixed> $facts
     * @param array<string, mixed>|null $more
     * @return array<string, mixed>|null
     */
    private static function merged(array $facts, ?array $more): ?array
    {
        if ($more === null) {
            return null;
        }
        $mine = array_intersect_key($facts, $more);
        $theirs = array_intersect_key($more, $facts);
        ksort($mine);
        ksort($theirs);

        return $mine === $theirs ? $facts + $more : null;
    }

    /**
     * The pipelines a workflow entry runs its job in by itself ({@see CircleciLogic::kinds()}): none for an approval or another `type:`, a `matrix:`
     * (its parameters are not followed), or `filters:` that are not read.
     *
     * @param array<array-key, mixed> $config
     */
    private static function kinds(array $config): int
    {
        return isset($config['type']) || isset($config['matrix']) ? 0 : CircleciLogic::kinds($config['filters'] ?? null) ?? 0;
    }

    /**
     * The parameters a workflow entry passes its job, by their reference (`parameters.x`): every key of the entry that is none of its own.
     *
     * @param array<array-key, mixed> $config
     * @return array<string, mixed>
     */
    private static function passed(array $config): array
    {
        $passed = [];
        foreach (array_diff_key($config, self::RESERVED) as $parameter => $value) {
            $passed['parameters.' . $parameter] = $value;
        }

        // (round 24: a job that does not run for tags is read in the pipelines of a branch, one that runs for tags only in those of a tag)
        return $passed + CircleciLogic::facts(self::kinds($config), $config['filters'] ?? null);
    }

    /**
     * The job names a `requires:` lists: a name, or a map of one name to the statuses it is required in (`- hold: success`,
     * `- hold: [success, failed]`), which is the same dependency.
     *
     * @return list<string>
     */
    private static function required(mixed $requires): array
    {
        $names = [];
        foreach (CiWalk::list($requires) as $entry) {
            if (is_string($entry)) {
                $names[] = $entry;
            } elseif (is_array($entry) && !array_is_list($entry)) {
                array_push($names, ...array_map(strval(...), array_keys($entry)));
            }
        }

        return $names;
    }

    /**
     * A `jobs` entry of a workflow: its key, its name (the `name:` it sets, else the key) and its configuration; `null` for an entry that names no job.
     *
     * @return array{0: string, 1: string, 2: array<array-key, mixed>}|null
     */
    private static function job(mixed $entry): ?array
    {
        $key = is_string($entry) ? $entry : (is_array($entry) ? array_key_first($entry) : null);
        if ($key === null) {
            return null;
        }
        $config = is_array($entry) ? CiWalk::map($entry[$key]) : [];

        return [(string) $key, is_string($config['name'] ?? null) ? $config['name'] : (string) $key, $config];
    }

    /**
     * Why a workflow selects nothing: its `when:` cannot hold or its `unless:` cannot fail with the defaults of the pipeline parameters
     * ({@see CircleciLogic}), one of them is not read, or it has a key that is not read.
     *
     * @param array<array-key, mixed> $workflow
     * @param array<string, mixed> $pipeline
     */
    private static function offReason(array $workflow, array $pipeline): ?string
    {
        $key = CiKeys::unknown('circleci.workflow', $workflow);
        if ($key !== null) {
            return "the key {$key}: of the workflow is not one that is read";
        }
        $when = array_key_exists('when', $workflow) ? CircleciLogic::can($workflow['when'], $pipeline, true) : true;
        $unless = array_key_exists('unless', $workflow) ? CircleciLogic::can($workflow['unless'], $pipeline, false) : true;

        return $when === true && $unless === true ? null : 'the when: or unless: of the workflow never lets it run with the defaults of the pipeline parameters, or is not read';
    }

    /** The `shell` a job sets for all its steps (a run's own `shell` overrides it), or `null`. */
    private static function shellOf(mixed $job): ?string
    {
        $shell = CiWalk::map($job)['shell'] ?? null;

        return is_string($shell) && trim($shell) !== '' ? $shell : null;
    }

    private function steps(mixed $steps, ?string $why, ?string $shell): void
    {
        foreach (CiWalk::list($steps) as $step) {
            $this->out->budget->node();
            if (is_string($step)) {
                $this->reached[] = ['name' => $step, 'why' => $why, 'shell' => $shell];
            } elseif (is_array($step) && $step !== []) {
                // (a step is a map of one key: with more, what CircleCI makes of it is not read)
                $this->step((string) array_key_first($step), reset($step), $why ?? (count($step) === 1 ? null : 'the step has more than one key'), $shell);
            }
        }
    }

    private function step(string $key, mixed $value, ?string $why, ?string $shell): void
    {
        if ($key === 'run') {
            $this->run($value, $why, $shell);
        } elseif ($key === 'when' || $key === 'unless') {
            $this->conditional($key, CiWalk::map($value), $why, $shell);
        } else {
            $this->reached[] = ['name' => $key, 'why' => $why, 'shell' => $shell];
        }
    }

    /**
     * `when` / `unless` steps: they gate when the condition can hold (for `unless`: can fail) with the parameters of some workflow entry that runs the job
     * ({@see CircleciLogic}; round 23 read a literal `true` or `false` only). In a reusable command the parameters are not followed, and a condition
     * that reads one is not read.
     *
     * @param array<array-key, mixed> $block
     */
    private function conditional(string $key, array $block, ?string $why, ?string $shell): void
    {
        $runs = CiKeys::unknown('circleci.when', $block) === null && $this->holds($block['condition'] ?? null, $key === 'when');
        $this->steps($block['steps'] ?? null, $why ?? ($runs ? null : "{$key}: the condition never lets the steps run with the parameters the file gives, or is not read"), $shell);
    }

    /** Whether a condition can hold (`$wanted`; for `unless`, can fail) with the parameters of some workflow entry, and is read with those of every one. */
    private function holds(mixed $condition, bool $wanted): bool
    {
        $some = false;
        foreach ($this->instances ?? [[]] as $parameters) {
            $can = CircleciLogic::can(CircleciLogic::joined($condition, $wanted, $parameters['@workflow'] ?? []), $parameters, true);
            if ($can === null) {
                return false;
            }
            $some = $some || $can;
        }

        return $some;
    }

    /**
     * Why a run does not gate: a background run, or one that runs only when an earlier step failed (`when: on_fail`).
     *
     * @param array<array-key, mixed> $run
     */
    private static function nonGatingReason(array $run): ?string
    {
        $key = CiKeys::unknown('circleci.run', $run);
        if ($key !== null || !CiWalk::isFalse($run['background'] ?? false)) {
            return $key === null ? 'background: true' : "the key {$key}: of the run is not one that is read";
        }

        // (`on_success`, the default, and `always` run on a green build; any other word is not shown to)
        return in_array($run['when'] ?? 'on_success', ['on_success', 'always'], true) ? null : 'when: ' . (is_string($run['when']) ? $run['when'] : 'is not a word that is read');
    }

    /**
     * A run in a shell that CircleCI is told about (`shell:` of the run, else of the job): the flags are the ones written, as a custom shell
     * replaces the default `/bin/bash -eo pipefail` with its flags ({@see ShellModes}).
     */
    private function run(mixed $run, ?string $why, ?string $jobShell): void
    {
        $map = CiWalk::map($run);
        $command = is_string($run) ? $run : ($map['command'] ?? null);
        if (!is_string($command)) {
            return;
        }
        $own = self::shellOf($map) ?? $jobShell;
        [$modes, $notShell] = $own === null ? [0, null] : ShellModes::of($own, false);
        if ($notShell !== null) {
            $this->out->external(CiCollector::NOT_READ . $notShell);

            return;
        }
        // (round 23: the `environment:` of the run over the job's; a first line that is a `#!` line takes the options of the default shell away)
        // (round 28: the variables of the job are read again for each run, charged to the work meter)
        CiRegex::work(count($this->env));
        $env = CiEnvironment::ofMap($map['environment'] ?? null, false) + $this->env;
        $modes |= CiEnvironment::modes($env) | ShellModes::ofShebang($command) | self::directoryModes($map['working_directory'] ?? null);
        $this->out->command($command, $why ?? self::nonGatingReason($map), null, false, $modes, $this->out->names($env));
    }

    /**
     * Round 24: a `working_directory` of a run is a `cd` in front of the script, as the `working-directory` of a GitHub step is: into a directory of the
     * checkout that is written out ({@see CiCommands::CWD_INSIDE}), or to a place the reading does not follow ({@see CiCommands::CWD_OUTSIDE}).
     */
    private static function directoryModes(mixed $directory): int
    {
        if ($directory === null) {
            return 0;
        }
        // (round 29: a text the pattern cannot match, one with a byte outside its parts or `//`, is not run through it: the pattern backtracks for
        // about 3 ms on such a text, for each run; its bytes are charged to the work meter, since the same directory is read for each run)
        CiRegex::bytesOf($directory);
        $inside = is_string($directory) && preg_match('~^[\w.@+/-]+$~', $directory) === 1 && !str_contains($directory, '//')
            && preg_match('~^(?!/|\~|\.\.(?:/|$))(?:[\w.@+-]+/?)+$~', $directory) === 1 && !str_contains($directory, '/..');

        return $inside ? CiCommands::CWD_INSIDE : CiCommands::CWD_OUTSIDE;
    }
}
