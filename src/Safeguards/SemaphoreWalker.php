<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Semaphore walker (no upstream file). Reads `blocks[].task.jobs[].commands`,
 * `blocks[].task.prologue.commands` and `global_job_config.prologue.commands`.
 * An epilogue cannot fail the job's own checks, so its commands are collected
 * as non-gating, as are those of a block that is skipped or not run.
 * `promotions[].pipeline_file` values are returned for {@see CiConfigs} to
 * follow (with its path guards): an automatic promotion (`auto_promote` that is not a literal false and has no literal
 * `when: "false"`, or `auto_promote_on`) as it is, any other as a manual one whose commands are
 * non-gating. A job's `commands_file` is recorded as an external and never
 * read.
 *
 * Round 24 (docs.semaphore.io, "Pipeline YAML", "Conditions DSL"): a block, a task or a job with a key that is not on the list of its position
 * ({@see CiKeys}) is not credited. The `when` of `skip:` and of `run:` is a condition, and is evaluated in the worlds of {@see CiConditions} (`branch`
 * and `tag` are what the run decides): a block runs its jobs when its `run.when` can hold, or its `skip.when` can fail; a condition that is not read
 * (`change_in(…)`) is not shown to do either. The variables of `env_vars:` (of `global_job_config`, a task, a job) and of a job's `matrix:` are the
 * file's, not the environment's ({@see CiEnvironment}): a test of one in a command is no guard.
 *
 * @phpstan-import-type Walked from CiCollector
 */
final class SemaphoreWalker
{
    /**
     * @param array<array-key, mixed> $data
     * @return Walked
     */
    public static function walk(array $data, CiBudget $budget): array
    {
        $out = new CiCollector($budget, CiCommands::NO_PIPEFAIL | CiCommands::POSIX_SH);
        $global = CiWalk::map($data['global_job_config'] ?? null);
        $variables = self::variables($global);
        self::prologue($global, null, $out, $variables);
        self::epilogue($global, $out);
        foreach (CiWalk::list($data['blocks'] ?? null) as $block) {
            $budget->node();
            $block = CiWalk::map($block);
            self::block($block, self::blockReason($block), $out, $variables);
        }
        self::promotions($data, $out);

        return $out->result();
    }

    /**
     * @param array<array-key, mixed> $block
     * @param array<string, list<string>|null> $variables the variables the file sets for every job
     */
    private static function block(array $block, ?string $why, CiCollector $out, array $variables): void
    {
        $task = CiWalk::map($block['task'] ?? null);
        // (round 28: the variables of the file are read again for each block and each job, charged to the work meter)
        CiRegex::work(count($variables));
        $variables = self::variables($task) + $variables;
        $why ??= self::keyReason('semaphore.task', $task);
        self::prologue($task, $why, $out, $variables);
        self::epilogue($task, $out);
        foreach (CiWalk::list($task['jobs'] ?? null) as $job) {
            $out->budget->node();
            $job = CiWalk::map($job);
            CiRegex::work(count($variables));
            $own = self::variables($job) + array_fill_keys(array_filter(array_column(CiWalk::list($job['matrix'] ?? null), 'env_var'), is_string(...)), null) + $variables;
            $out->commands($job['commands'] ?? null, $why ?? self::keyReason('semaphore.job', $job), CiEnvironment::modes($own), $out->names($own));
            if (isset($job['commands_file'])) {
                $out->external('commands_file:');
            }
        }
    }

    /**
     * The variables of an `env_vars:` list (`- name: X`, `value: "1"`), as {@see CiEnvironment} keeps them.
     *
     * @param array<array-key, mixed> $node
     * @return array<string, list<string>|null>
     */
    private static function variables(array $node): array
    {
        $variables = [];
        foreach (CiWalk::list($node['env_vars'] ?? null) as $entry) {
            $entry = CiWalk::map($entry);
            if (is_string($entry['name'] ?? null)) {
                $variables[$entry['name']] = is_scalar($entry['value'] ?? null) && !str_contains((string) $entry['value'], '$') ? [(string) $entry['value']] : null;
            }
        }

        return $variables;
    }

    /** Why what stands at a position is not credited: a key that is not on its list. */
    private static function keyReason(string $position, mixed $map): ?string
    {
        $key = CiKeys::unknown($position, $map);

        return $key === null ? null : "the key {$key}: is not one that is read";
    }

    /**
     * Why a block does not run its jobs: a key that is not read, a `skip.when` that cannot fail or a `run.when` that cannot hold in any run, or one
     * that is not evaluated (docs: a skipped block "will immediately finish with a `passed` result without actually running any of its jobs").
     *
     * @param array<array-key, mixed> $block
     */
    private static function blockReason(array $block): ?string
    {
        $key = self::keyReason('semaphore.block', $block);
        if ($key !== null || (isset($block['skip']) && isset($block['run']))) {
            return $key ?? 'the block has both skip: and run:';
        }
        foreach (['skip' => CiConditions::CAN_BE_FALSE, 'run' => CiConditions::CAN_BE_TRUE] as $name => $wanted) {
            if (array_key_exists($name, $block) && (self::when($block[$name]) & $wanted) === 0) {
                return "{$name}.when never lets the jobs of the block run, or is a condition that is not evaluated";
            }
        }

        return null;
    }

    /** What the `when` of a `skip:` or a `run:` can be (round 25: in Semaphore's own language, {@see SemaphoreWhen}). */
    private static function when(mixed $clause): int
    {
        return SemaphoreWhen::bits(CiWalk::map($clause)['when'] ?? null);
    }

    /**
     * Each `promotions[].pipeline_file` string value: an automatic promotion starts by itself, any other is manual.
     *
     * @param array<array-key, mixed> $data
     */
    private static function promotions(array $data, CiCollector $out): void
    {
        foreach (CiWalk::list($data['promotions'] ?? null) as $promotion) {
            $promotion = CiWalk::map($promotion);
            if (is_string($promotion['pipeline_file'] ?? null)) {
                $out->follow($promotion['pipeline_file'], !self::promotesAutomatically($promotion));
            }
        }
    }

    /**
     * Whether a promotion starts by itself: `auto_promote_on`, or an `auto_promote` that is neither a literal false nor
     * a mapping whose `when` is the literal "false" (its conditions are otherwise not evaluated).
     *
     * @param array<array-key, mixed> $promotion
     */
    private static function promotesAutomatically(array $promotion): bool
    {
        if (isset($promotion['auto_promote_on'])) {
            return true;
        }
        $auto = $promotion['auto_promote'] ?? null;

        return $auto !== null && !CiWalk::isFalse($auto) && !CiWalk::isFalse(CiWalk::map($auto)['when'] ?? null);
    }

    /**
     * The commands of a `prologue` of `$node`.
     *
     * @param array<array-key, mixed> $node
     * @param array<string, list<string>|null> $variables
     */
    private static function prologue(array $node, ?string $why, CiCollector $out, array $variables): void
    {
        $out->commands(CiWalk::map($node['prologue'] ?? null)['commands'] ?? null, $why, CiEnvironment::modes($variables), $out->names($variables));
    }

    /**
     * The commands of an `epilogue` (`always`, `on_pass`, `on_fail`, or a bare `commands`) of `$node`: non-gating.
     *
     * @param array<array-key, mixed> $node
     */
    private static function epilogue(array $node, CiCollector $out): void
    {
        $epilogue = CiWalk::map($node['epilogue'] ?? null);
        $why = 'an epilogue does not fail the job';
        $out->commands($epilogue['commands'] ?? null, $why);
        foreach (['always', 'on_pass', 'on_fail'] as $key) {
            $out->commands(CiWalk::map($epilogue[$key] ?? null)['commands'] ?? null, $why);
        }
    }
}
