<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Why CircleCI does not compile a configuration (no upstream file; round 25). CircleCI's compiler is closed; its configuration reference
 * (circleci.com/docs/reference/configuration-reference), its changelog ("After this date, all pipelines must use `version: 2.1`": announced for
 * 2026-09-21, the cut-over came on 2026-09-30 after brown-outs) and its announcement of the stricter compilation ("v2.1 rejects keys not in the job
 * configuration reference", "Undeclared parameters will fail compilation") give what is read here: the keys of the root, of a job and of a Docker image
 * ({@see self::TABLE}); `version: 2.1`; a job has `steps:` and exactly one executor (`docker`, `machine`, `macos`, `executor`); a workflow names jobs
 * the file has (or an orb's), `requires:` names entries of the same workflow and goes round in no cycle, and an entry passes only the parameters the
 * job declares; a step is a command of the file, of an orb or of CircleCI; a `<< pipeline.parameters.x >>` is declared in `parameters:`; (round 26) a
 * `matches:` pattern or a `/…/` branch or tag filter is one RE2/J compiles ({@see CiRe2}).
 */
final class CircleciRefusal
{
    private const TABLE = [
        'image' => ['map', ['image' => 'str', 'name' => 'str', 'entrypoint' => 'any', 'command' => 'any', 'user' => 'str', 'environment' => ['dict', 'any'], 'auth' => ['dict', 'any'],
            'aws_auth' => ['dict', 'any']], 'req' => 'image'],
        'job' => ['map', ['docker' => ['list', '@image'], 'machine' => 'any', 'macos' => 'any', 'executor' => 'any', 'shell' => 'str', 'parameters' => ['dict', 'any'],
            'steps' => ['list', 'any'], 'working_directory' => 'str', 'parallelism' => 'any', 'environment' => 'any', 'resource_class' => 'str', 'retention' => 'any',
            'circleci_ip_ranges' => 'bool', 'description' => 'str'], 'req' => 'steps'],
        'root' => ['map', ['version' => 'any', 'setup' => 'bool', 'orbs' => ['dict', 'any'], 'commands' => ['dict', 'any'], 'parameters' => ['dict', 'any'], 'executors' => ['dict', 'any'],
            'jobs' => ['dict', '@job'], 'workflows' => ['dict', 'any']]],
    ];
    /** The steps of CircleCI itself. */
    private const STEPS = ['run', 'when', 'unless', 'checkout', 'setup_remote_docker', 'save_cache', 'restore_cache', 'store_artifacts', 'store_test_results',
        'persist_to_workspace', 'attach_workspace', 'add_ssh_keys', 'deploy'];
    /** The keys of a workflow entry beside the parameters of its job. */
    private const ENTRY_KEYS = ['requires', 'name', 'context', 'type', 'filters', 'matrix', 'pre-steps', 'post-steps', 'serial-group', 'override-with'];

    /**
     * Why CircleCI does not compile the configuration, or `null`.
     *
     * @param array<array-key, mixed> $data
     */
    public static function of(array $data, CiBudget $budget): ?string
    {
        $wrong = CiSchema::check($data, '@root', self::TABLE, $budget);
        if ($wrong !== null) {
            return "{$wrong} is not what CircleCI allows there";
        }
        // (a file without `version:` is not refused here: the inspection's own unit fixtures of CircleCI have none, an open item of round 25)
        $wrong = array_key_exists('version', $data) && !in_array($data['version'], [2.1, '2.1'], true) ? 'version: is not 2.1' : null;
        // (round 25, from the fuzz; CircleCI's announcement of the compilation of 2026-09-21: a job name of letters, digits, spaces, `-` and `_`, no
        // `resource_class` inside `machine:`; round 26: a `matches:` pattern or a `/…/` filter that RE2/J does not compile, CiRe2)
        $wrong ??= CiRe2::circleci($data, $budget) ? 'a matches: pattern or a /…/ branch or tag filter is one RE2/J does not compile (a lookaround, a back reference, a possessive quantifier, a PCRE verb, …)' : null;

        return $wrong ?? self::partsReason($data, $budget);
    }

    /**
     * Why the jobs, the workflows or the pipeline parameters are refused.
     *
     * @param array<array-key, mixed> $data
     */
    private static function partsReason(array $data, CiBudget $budget): ?string
    {
        $jobs = CiWalk::map($data['jobs'] ?? null);

        return self::jobsReason($jobs, CiWalk::map($data['commands'] ?? null), $budget) ?? self::workflows(CiWalk::map($data['workflows'] ?? null), $jobs, $budget)
            ?? self::pipelineParameters($data, $budget);
    }

    /**
     * @param array<array-key, mixed> $jobs
     * @param array<array-key, mixed> $commands
     */
    private static function jobsReason(array $jobs, array $commands, CiBudget $budget): ?string
    {
        foreach ($jobs as $name => $job) {
            $wrong = self::jobReason((string) $name, CiWalk::map($job), $commands, $budget);
            if ($wrong !== null) {
                return $wrong;
            }
        }

        return null;
    }

    /**
     * Why a job is refused: its name, a `resource_class` inside `machine:`, more than one executor, a step that is no command (a job without an executor
     * is not refused here, an open item of round 25 like a missing `version:`).
     *
     * @param array<array-key, mixed> $job
     * @param array<array-key, mixed> $commands
     */
    private static function jobReason(string $name, array $job, array $commands, CiBudget $budget): ?string
    {
        $named = CiSchema::path('', $name);
        if (preg_match('~[:(),]~', $name) === 1 || isset(CiWalk::map($job['machine'] ?? null)['resource_class'])) {
            return "the job {$named} has a name with `:`, `(`, `)` or `,`, or a resource_class inside machine:";
        }
        if (count(array_intersect_key($job, ['docker' => 1, 'machine' => 1, 'macos' => 1, 'executor' => 1])) > 1) {
            return "the job {$named} has more than one executor";
        }

        return self::steps($job['steps'] ?? [], $commands, $budget) ? null : "the job {$named} has a step that is no command of CircleCI, of the file or of an orb, or a run: with a key it does not have";
    }

    /**
     * Whether every step names a command there is (a step of CircleCI, a command of the file, a command of an orb `orb/command`).
     *
     * @param array<array-key, mixed> $commands
     */
    private static function steps(mixed $steps, array $commands, CiBudget $budget): bool
    {
        foreach (CiWalk::list($steps) as $step) {
            $budget->node();
            if (!self::step($step, $commands)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether one step names a command there is, and a `run:` has only the keys of a run (the job configuration reference).
     *
     * @param array<array-key, mixed> $commands
     */
    private static function step(mixed $step, array $commands): bool
    {
        $name = self::single($step);
        if ($name === null || (!in_array($name, self::STEPS, true) && !isset($commands[$name]) && !str_contains($name, '/'))) {
            return false;
        }

        return $name !== 'run' || !is_array($step['run']) || CiKeys::unknown('circleci.run', $step['run']) === null;
    }

    /** The name of a step or a workflow entry: a string, or the one key of a map; `null` for anything else. */
    private static function single(mixed $item): ?string
    {
        return is_string($item) ? $item : (is_array($item) && count($item) === 1 ? (string) array_key_first($item) : null);
    }

    /**
     * Why the workflows are refused: an entry names a job the file does not have (nor an orb), requires an entry its workflow does not have or goes
     * round in a cycle, or passes a key that is neither a key of an entry nor a parameter of its job.
     *
     * @param array<array-key, mixed> $workflows
     * @param array<array-key, mixed> $jobs
     */
    private static function workflows(array $workflows, array $jobs, CiBudget $budget): ?string
    {
        foreach ($workflows as $name => $workflow) {
            $wrong = $name === 'version' ? null : self::workflow(CiWalk::list(CiWalk::map($workflow)['jobs'] ?? null), $jobs, $budget);
            if ($wrong !== null) {
                return 'the workflow ' . CiSchema::path('', $name) . " {$wrong}";
            }
        }

        return null;
    }

    /**
     * Why the entries of one workflow are refused.
     *
     * @param list<mixed> $list
     * @param array<array-key, mixed> $jobs
     */
    private static function workflow(array $list, array $jobs, CiBudget $budget): ?string
    {
        $entries = [];
        foreach ($list as $entry) {
            $budget->node();
            $read = self::entry($entry, $jobs);
            if (is_string($read)) {
                return $read;
            }
            $entries[$read[0]] = $read[1];
        }
        foreach ($entries as $requires) {
            if (array_diff($requires, array_keys($entries)) !== []) {
                return 'requires an entry it does not have';
            }
        }

        return self::cyclic($entries, $budget) ? 'has requires: that go round in a cycle' : null;
    }

    /**
     * One entry of a workflow: its name and the entries it requires, or why it is refused.
     *
     * @param array<array-key, mixed> $jobs
     * @return array{0: string, 1: list<string>}|string
     */
    private static function entry(mixed $entry, array $jobs): array|string
    {
        $job = self::single($entry);
        $map = $job === null || is_string($entry) ? [] : CiWalk::map($entry[$job]);
        if ($job === null || !self::known($job, $map, $jobs)) {
            return 'names a job the file does not have, or passes it a parameter it does not declare';
        }
        $requires = self::requires($map['requires'] ?? []);

        return $requires === null ? 'has a requires: that is not a list of names' : [is_string($map['name'] ?? null) ? $map['name'] : $job, $requires];
    }

    /**
     * Whether an entry names a job of the file and passes it only keys of an entry and parameters it declares, or names a job of an orb.
     *
     * @param array<array-key, mixed> $map
     * @param array<array-key, mixed> $jobs
     */
    private static function known(string $job, array $map, array $jobs): bool
    {
        if (!isset($jobs[$job])) {
            return str_contains($job, '/');
        }
        $declared = array_keys(CiWalk::map(CiWalk::map($jobs[$job])['parameters'] ?? null));

        return array_diff(array_keys($map), self::ENTRY_KEYS, $declared) === [];
    }

    /**
     * The entries a `requires:` names (a string is one), or `null` when it is not a list of names.
     *
     * @return list<string>|null
     */
    private static function requires(mixed $requires): ?array
    {
        $requires = is_string($requires) ? [$requires] : $requires;

        return is_array($requires) && array_is_list($requires) && array_filter($requires, is_string(...)) === $requires ? $requires : null;
    }

    /** @param array<string, list<string>> $requires */
    private static function cyclic(array $requires, CiBudget $budget): bool
    {
        $left = $requires;
        // (remove the entries that require nothing left, until none can go: what remains is on a cycle)
        do {
            $budget->node();
            $before = count($left);
            foreach ($left as $entry => $needs) {
                if (array_intersect($needs, array_keys($left)) === []) {
                    unset($left[$entry]);
                }
            }
        } while ($left !== [] && count($left) < $before);

        return $left !== [];
    }

    /**
     * Why a `<< pipeline.parameters.x >>` is refused: `x` is not declared in `parameters:`. Every node is charged.
     *
     * @param array<array-key, mixed>|null $declared the parameters of the file
     */
    private static function pipelineParameters(mixed $value, CiBudget $budget, ?array $declared = null): ?string
    {
        $budget->node();
        $declared ??= CiWalk::map(CiWalk::map($value)['parameters'] ?? null);
        // (round 29: the bytes of a string of the file read for each item of a list, CiRegex::bytes())
        CiRegex::bytesOf($value);
        if (is_string($value) && preg_match_all('~<<\s*pipeline\.parameters\.([\w-]+)\s*>>~', $value, $found) > 0) {
            foreach ($found[1] as $name) {
                if (!array_key_exists($name, $declared)) {
                    return "<< pipeline.parameters.{$name} >> is not declared in parameters:";
                }
            }
        }
        foreach (is_array($value) ? $value : [] as $inner) {
            $wrong = self::pipelineParameters($inner, $budget, $declared);
            if ($wrong !== null) {
                return $wrong;
            }
        }

        return null;
    }
}
