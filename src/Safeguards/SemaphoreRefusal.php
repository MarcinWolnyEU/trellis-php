<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Why Semaphore refuses a pipeline file as a whole (no upstream file; round 25). Semaphore validates a pipeline against its schema
 * (semaphoreio/semaphore `plumber/spec/priv/v1.0.yml`, read 2026-11-17): every object has `additionalProperties: false`, the root requires `version`,
 * `agent` and `blocks`, and a pipeline "failed … due to a pipeline YAML syntax error" runs no block. The file is read against that schema
 * ({@see self::TABLE}: the root, `agent`, blocks, tasks, jobs, `prologue`/`epilogue`, `env_vars`, `secrets`, `global_job_config`, `promotions`,
 * `queue`, `auto_cancel`, `fail_fast`, `priority`, `execution_time_limit`), and against the rules beside it: the only `version` is `v1.0`; a job has
 * one of `commands` and `commands_file`, and not both `matrix` and `parallelism`; a block has one of `task` and `task_file`, and at most one of
 * `skip`, `run` and `filters`; "if you use the `dependencies` property in one block, you have to specify dependencies for all other blocks as well",
 * and a dependency names a block of the file.
 */
final class SemaphoreRefusal
{
    private const WHEN = ['map', ['when' => ['or', 'nestr', 'bool']], 'req' => 'when'];
    private const TABLE = [
        'when' => self::WHEN,
        'limit' => ['map', ['minutes' => ['int', 1, PHP_INT_MAX], 'hours' => ['int', 1, PHP_INT_MAX]]],
        'commands' => ['map', ['commands' => ['list', 'str'], 'commands_file' => 'str']],
        'epilogue' => ['map', ['always' => '@commands', 'on_pass' => '@commands', 'on_fail' => '@commands', 'commands' => ['list', 'str'], 'commands_file' => 'str']],
        'envVars' => ['list', ['map', ['name' => 'str', 'value' => 'str'], 'req' => 'name value']],
        'secrets' => ['list', ['map', ['name' => 'str', 'env_var_names' => ['list', 'str'], 'config_file_paths' => ['list', 'str']], 'req' => 'name']],
        'priority' => ['list', ['map', ['value' => ['int', 0, 100], 'when' => ['or', 'nestr', 'bool']], 'req' => 'value when']],
        'agent' => ['map', ['machine' => ['map', ['type' => 'nestr', 'os_image' => 'str'], 'req' => 'type'],
            'containers' => ['list', ['map', ['name' => 'str', 'image' => 'str', 'command' => 'str', 'entrypoint' => 'str', 'user' => 'str', 'env_vars' => '@envVars',
                'secrets' => '@secrets'], 'req' => 'name image']],
            'image_pull_secrets' => ['list', ['map', ['name' => 'str'], 'req' => 'name']]], 'req' => 'machine'],
        'job' => ['map', ['name' => 'nestr', 'commands' => ['list', 'str'], 'commands_file' => 'str', 'priority' => '@priority', 'parallelism' => ['or', ['int', 1, 50], 'str'],
            'matrix' => ['list', ['map', ['env_var' => 'nestr', 'values' => ['or', ['list', 'str'], 'str']], 'req' => 'env_var values']], 'env_vars' => '@envVars',
            'execution_time_limit' => '@limit']],
        'task' => ['map', ['jobs' => ['list', '@job'], 'agent' => '@agent', 'boosters' => ['list', ['dict', 'any']], 'prologue' => '@commands', 'secrets' => '@secrets',
            'env_vars' => '@envVars', 'epilogue' => '@epilogue', 'fail_fast' => '@failFast']],
        'failFast' => ['map', ['cancel' => self::WHEN, 'stop' => self::WHEN]],
        'block' => ['map', ['name' => 'nestr', 'dependencies' => ['list', 'str'], 'execution_time_limit' => '@limit', 'filters' => ['list', ['dict', 'any']], 'skip' => self::WHEN,
            'run' => self::WHEN, 'task' => '@task', 'task_file' => 'str', 'partial_rerun' => ['enum', 'jobs block']]],
        'promotion' => ['map', ['name' => 'nestr', 'pipeline_file' => 'str', 'deployment_target' => 'nestr', 'auto_promote_on' => ['list', ['dict', 'any']], 'auto_promote' => self::WHEN,
            'parameters' => ['map', ['env_vars' => ['list', ['dict', 'any']]], 'req' => 'env_vars']], 'req' => 'name pipeline_file'],
        'queue' => ['map', ['name' => 'nestr', 'scope' => ['enum', 'project organization'], 'processing' => ['enum', 'serialized parallel'], 'when' => ['or', 'nestr', 'bool']]],
        'root' => ['map', ['version' => ['enum', 'v1.0'], 'name' => 'str', 'agent' => '@agent', 'blocks' => ['list', '@block'], 'after_pipeline' => ['dict', 'any'],
            'promotions' => ['list', '@promotion'], 'execution_time_limit' => '@limit', 'global_job_config' => ['map', ['prologue' => '@commands', 'secrets' => '@secrets',
                'env_vars' => '@envVars', 'epilogue' => '@epilogue', 'priority' => '@priority']], 'fail_fast' => '@failFast',
            'auto_cancel' => ['map', ['queued' => self::WHEN, 'running' => self::WHEN]], 'queue' => ['or', '@queue', ['list', '@queue']], 'partial_rerun' => ['enum', 'jobs block']],
            'req' => 'version agent blocks'],
    ];

    /**
     * Why Semaphore refuses the pipeline, or `null`.
     *
     * @param array<array-key, mixed> $data
     */
    public static function of(array $data, CiBudget $budget): ?string
    {
        $wrong = CiSchema::check($data, '@root', self::TABLE, $budget);
        if ($wrong !== null) {
            return "{$wrong} is not what Semaphore allows there";
        }
        $blocks = CiWalk::list($data['blocks']);
        if ($blocks === []) {
            return 'blocks: holds no block';
        }
        $names = array_filter(array_map(static fn(mixed $block): mixed => CiWalk::map($block)['name'] ?? null, $blocks), is_string(...));
        $dependent = 0;
        foreach ($blocks as $i => $block) {
            $budget->node();
            $wrong = self::block(CiWalk::map($block), $names);
            if ($wrong !== null) {
                return "the block {$i} {$wrong}";
            }
            $dependent += (int) array_key_exists('dependencies', CiWalk::map($block));
        }

        return $dependent === 0 || $dependent === count($blocks) ? null : 'dependencies: is set in some blocks and not in the others';
    }

    /**
     * Why a block is refused.
     *
     * @param array<array-key, mixed> $block
     * @param array<int, string> $names the names of the blocks
     */
    private static function block(array $block, array $names): ?string
    {
        if (isset($block['task']) === isset($block['task_file']) || count(array_intersect_key($block, ['skip' => 1, 'run' => 1, 'filters' => 1])) > 1) {
            return 'has both or neither of task: and task_file:, or more than one of skip:, run: and filters:';
        }
        if (array_diff(CiWalk::list($block['dependencies'] ?? null), $names) !== []) {
            return 'depends on a block the file does not have';
        }

        return isset($block['task']) ? self::task(CiWalk::map($block['task'])) : null;
    }

    /**
     * Why the task of a block is refused: it has no jobs, or a job has both or neither of `commands:` and `commands_file:`, or `matrix:` with
     * `parallelism:`.
     *
     * @param array<array-key, mixed> $task
     */
    private static function task(array $task): ?string
    {
        $jobs = CiWalk::list($task['jobs'] ?? null);
        if ($jobs === [] && !isset($task['boosters'])) {
            return 'has a task without jobs';
        }
        foreach ($jobs as $job) {
            $job = CiWalk::map($job);
            if (isset($job['commands']) === isset($job['commands_file']) || (isset($job['matrix']) && isset($job['parallelism']))) {
                return 'has a job with both or neither of commands: and commands_file:, or with both matrix: and parallelism:';
            }
        }

        return null;
    }
}
