<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Why GitHub refuses a workflow as a whole (no upstream file; round 25). GitHub's workflow parser is strict ("Unexpected value", "Required property is
 * missing", actions/runner `src/Sdk/WorkflowParser/workflow-v1.0.json`), and "if `.github/workflows` contains an invalid workflow file, GitHub Actions
 * generates a failed workflow run for every new commit": no job of the file runs. The workflow is read here against that schema
 * ({@see self::TABLE}: the root, `on:` and its events, `defaults`, `permissions`, `concurrency`, jobs, `container`, `services`, `environment`,
 * `strategy`, steps), and against the rules the docs give beside it:
 *
 * - `on:` and `jobs:` are there; a job without `uses:` has `runs-on:`; a step has exactly one of `uses:` and `run:`, and only the keys of its kind;
 * - a job id and a step id start with a letter or `_`, hold only letters, digits, `-` and `_`, and do not start with `__`; step ids are unique in a job;
 * - `needs:` names jobs of the file, and goes round in no cycle;
 * - one event does not have both `branches` and `branches-ignore` (likewise `tags`, `paths`);
 * - an expression `${{ … }}` is closed and well formed; `runs-on:` reads no context it may not (`env`, `secrets`, `steps`, `job`, `runner`); an
 *   `if:` reads no `secrets`; a cron has five fields;
 * - a YAML merge key (`<<:`), which GitHub's reader does not merge.
 */
final class GithubRefusal
{
    private const ID_RE = '~^(?!__)[A-Za-z_][A-Za-z0-9_-]*$~';
    private const EVENTS = 'branch_protection_rule check_run check_suite create delete deployment deployment_status discussion discussion_comment fork gollum image_version'
        . ' issue_comment issues label merge_group milestone page_build project project_card project_column public pull_request pull_request_comment pull_request_review'
        . ' pull_request_review_comment pull_request_target push registry_package release repository_dispatch schedule status watch workflow_call workflow_dispatch workflow_run';
    private const STRINGS = ['or', 'str', ['list', 'str']];
    private const TABLE = [
        'flag' => ['or', 'bool', 'expr'],
        'number' => ['or', 'num', 'expr'],
        'env' => ['or', 'expr', ['dict', ['or', 'scalar', 'null']]],
        'run' => ['map', ['shell' => 'str', 'working-directory' => 'str'], 'null' => true],
        'defaults' => ['map', ['run' => '@run'], 'null' => true],
        'permissions' => ['or', ['enum', 'read-all write-all'], 'expr', ['map', ['actions' => '@level', 'artifact-metadata' => '@level', 'attestations' => '@level', 'checks' => '@level',
            'code-quality' => '@level', 'contents' => '@level', 'copilot-requests' => '@level', 'deployments' => '@level', 'discussions' => '@level', 'drives' => '@level',
            'id-token' => '@level', 'issues' => '@level', 'models' => '@level', 'packages' => '@level', 'pages' => '@level', 'pull-requests' => '@level',
            'repository-projects' => '@level', 'security-events' => '@level', 'statuses' => '@level', 'vulnerability-alerts' => '@level']]],
        'level' => ['enum', 'read write none'],
        'concurrency' => ['or', 'str', ['map', ['group' => 'str', 'cancel-in-progress' => '@flag', 'queue' => 'any'], 'req' => 'group']],
        'filters' => ['map', ['types' => self::STRINGS, 'branches' => self::STRINGS, 'branches-ignore' => self::STRINGS, 'tags' => self::STRINGS, 'tags-ignore' => self::STRINGS,
            'paths' => self::STRINGS, 'paths-ignore' => self::STRINGS, 'names' => self::STRINGS, 'versions' => self::STRINGS, 'workflows' => self::STRINGS,
            'inputs' => ['dict', 'any'], 'outputs' => ['dict', 'any'], 'secrets' => ['dict', 'any']], 'null' => true],
        'event' => ['or', 'null', '@filters'],
        'schedule' => ['list', ['map', ['cron' => 'str', 'timezone' => 'str'], 'req' => 'cron']],
        'container' => ['or', 'str', ['map', ['image' => 'str', 'options' => 'str', 'env' => '@env', 'ports' => ['list', 'scalar'], 'volumes' => ['list', 'str'],
            'credentials' => ['dict', 'any'], 'entrypoint' => 'any', 'command' => 'any'], 'null' => true]],
        'environment' => ['or', 'str', ['map', ['name' => 'str', 'url' => 'str', 'deployment' => 'any'], 'req' => 'name']],
        'strategy' => ['map', ['matrix' => ['or', 'expr', ['dict', 'any']], 'fail-fast' => '@flag', 'max-parallel' => '@number'], 'null' => true],
        'runsOn' => ['or', 'nestr', ['list', 'nestr'], ['map', ['group' => 'str', 'labels' => self::STRINGS]]],
        'step' => ['map', ['id' => 'str', 'if' => ['or', 'scalar'], 'name' => 'str', 'uses' => 'str', 'run' => 'str', 'working-directory' => 'str', 'shell' => 'str',
            'with' => ['or', 'expr', ['dict', 'any']], 'env' => '@env', 'continue-on-error' => '@flag', 'timeout-minutes' => '@number', 'background' => 'any', 'wait' => 'any',
            'wait-all' => 'any', 'cancel' => 'any', 'parallel' => 'any'], 'null' => true],
        'job' => ['map', ['name' => 'str', 'permissions' => '@permissions', 'needs' => self::STRINGS, 'if' => ['or', 'scalar'], 'runs-on' => '@runsOn', 'snapshot' => 'any',
            'environment' => '@environment', 'concurrency' => '@concurrency', 'cache-mode' => 'any', 'outputs' => ['dict', 'str'], 'env' => '@env', 'defaults' => '@defaults',
            'steps' => ['list', '@step'], 'timeout-minutes' => '@number', 'cancel-timeout-minutes' => '@number', 'strategy' => '@strategy', 'continue-on-error' => '@flag',
            'container' => '@container', 'services' => ['dict', '@container'], 'uses' => 'str', 'with' => ['dict', 'any'], 'secrets' => ['or', ['enum', 'inherit'], ['dict', 'any']]],
            'null' => true],
        'root' => ['map', ['on' => 'any', 'name' => 'str', 'description' => 'str', 'run-name' => 'str', 'defaults' => '@defaults', 'env' => '@env', 'permissions' => '@permissions',
            'concurrency' => '@concurrency', 'cache-mode' => 'any', 'jobs' => ['dict', 'any']], 'req' => 'on jobs'],
    ];
    /** The keys of a step of each kind (`run-step`, `regular-step`). */
    private const RUN_ONLY = ['run', 'working-directory', 'shell'];
    private const USES_ONLY = ['uses', 'with'];
    /** The contexts `runs-on:` may read (docs, "Context availability"). */
    private const RUNS_ON_CONTEXTS = ['github', 'needs', 'strategy', 'matrix', 'vars', 'inputs'];

    private function __construct(private readonly CiBudget $budget) {}

    /**
     * Why GitHub refuses the workflow, or `null`.
     *
     * @param array<array-key, mixed> $data
     */
    public static function of(array $data, string $text, CiBudget $budget): ?string
    {
        if (preg_match('~^[ \t]*(?:-[ \t]+)?<<[ \t]*:~m', $text) === 1) {
            return 'a YAML merge key (<<:), which GitHub does not merge';
        }

        return (new self($budget))->reason($data);
    }

    /** @param array<array-key, mixed> $data */
    private function reason(array $data): ?string
    {
        $key = CiKeys::unknown('github.root', $data);
        if ($key !== null) {
            return "the key {$key}: is not a key of the root of a workflow";
        }
        $wrong = CiSchema::check($data, '@root', self::TABLE, $this->budget) ?? $this->on($data['on'] ?? null);
        if ($wrong !== null) {
            return str_contains($wrong, ' ') ? $wrong : "{$wrong} is not what GitHub allows there";
        }
        $jobs = CiWalk::map($data['jobs']);

        return $jobs === [] ? 'jobs: holds no job' : $this->jobsReason($jobs) ?? $this->cycle($jobs) ?? GithubExpressions::malformed($data, $this->budget);
    }

    /** @param array<array-key, mixed> $jobs */
    private function jobsReason(array $jobs): ?string
    {
        foreach ($jobs as $id => $job) {
            $wrong = $this->job((string) $id, $job, $jobs);
            if ($wrong !== null) {
                return $wrong;
            }
        }

        return null;
    }

    /** Why `on:` is refused: an event GitHub does not have, or filters that exclude each other. */
    private function on(mixed $on): ?string
    {
        $events = is_string($on) ? [$on => null] : (is_array($on) && array_is_list($on) ? array_fill_keys(array_map(static fn(mixed $e): string => is_string($e) ? $e : '?', $on), null) : $on);
        if (!is_array($events)) {
            return 'on: names no event';
        }
        $known = array_flip(explode(' ', self::EVENTS));
        foreach ($events as $event => $filters) {
            $this->budget->node();
            // (an event named in a string or a list has no filters: `on: [push, schedule]` is accepted, a schedule without a cron)
            $wrong = !isset($known[(string) $event]) ? 'on: names ' . CiSchema::path('', $event) . ', which is no event of GitHub'
                : (is_array($on) && !array_is_list($on) ? $this->event((string) $event, $filters) : null);
            if ($wrong !== null) {
                return $wrong;
            }
        }

        return null;
    }

    /** Why the filters of one event of a map `on:` are refused. */
    private function event(string $event, mixed $filters): ?string
    {
        // (the cron is read only once the schema holds: it is then a string)
        $wrong = CiSchema::check($filters, $event === 'schedule' ? '@schedule' : '@event', self::TABLE, $this->budget, 'on.' . $event);

        return $wrong ?? self::excluding($event, CiWalk::map($filters)) ?? ($event === 'schedule' ? self::crons(CiWalk::list($filters)) : null);
    }

    /**
     * Filters of an event that exclude each other: `branches` and `branches-ignore`, `tags` and `tags-ignore`, `paths` and `paths-ignore`.
     *
     * @param array<array-key, mixed> $filters
     */
    private static function excluding(string $event, array $filters): ?string
    {
        foreach (['branches', 'tags', 'paths'] as $filter) {
            if (array_key_exists($filter, $filters) && array_key_exists("{$filter}-ignore", $filters)) {
                return "on.{$event} has both {$filter} and {$filter}-ignore";
            }
        }

        return null;
    }

    /**
     * A cron of `on.schedule` that is not five fields.
     *
     * @param list<mixed> $entries
     */
    private static function crons(array $entries): ?string
    {
        foreach ($entries as $entry) {
            if (count(preg_split('~\s+~', trim((string) (CiWalk::map($entry)['cron'] ?? ''))) ?: []) !== 5) {
                return 'on.schedule holds a cron that is not five fields';
            }
        }

        return null;
    }

    /**
     * Why a job is refused.
     *
     * @param array<array-key, mixed> $jobs
     */
    private function job(string $id, mixed $job, array $jobs): ?string
    {
        $named = CiSchema::path('', $id);
        if (preg_match(self::ID_RE, $id) !== 1 || CiWalk::map($job) === []) {
            return "the job id {$named} is not one GitHub allows, or the job is no map of keys";
        }
        $wrong = CiSchema::check($job, '@job', self::TABLE, $this->budget, "jobs.{$named}");
        if ($wrong !== null) {
            return "{$wrong} is not what GitHub allows there";
        }

        return self::runner($named, CiWalk::map($job)) ?? self::needsReason($id, CiWalk::map($job), $jobs)
            ?? (self::secretIf($job['if'] ?? null) ? "the if: of the job {$named} reads secrets" : $this->steps($named, CiWalk::list($job['steps'] ?? null)));
    }

    /**
     * Why the runner of a job is refused: no `runs-on:` without `uses:`, `runs-on:` or `steps:` beside `uses:`, a context `runs-on:` may not read.
     *
     * @param array<array-key, mixed> $job
     */
    private static function runner(string $named, array $job): ?string
    {
        $reusable = isset($job['uses']);
        if ($reusable ? isset($job['steps']) || isset($job['runs-on']) : !isset($job['runs-on'])) {
            return "the job {$named} has no runs-on:, or has runs-on: or steps: beside uses:";
        }

        return is_string($job['runs-on'] ?? null) && self::contexts($job['runs-on'], self::RUNS_ON_CONTEXTS) ? "runs-on: of the job {$named} reads a context it may not" : null;
    }

    /**
     * Why the `needs:` of a job are refused: a job the workflow does not have, or the job itself.
     *
     * @param array<array-key, mixed> $job
     * @param array<array-key, mixed> $jobs
     */
    private static function needsReason(string $id, array $job, array $jobs): ?string
    {
        foreach (is_string($job['needs'] ?? null) ? [$job['needs']] : CiWalk::list($job['needs'] ?? null) as $need) {
            if (!isset($jobs[(string) $need]) || $need === $id) {
                return 'needs: of the job ' . CiSchema::path('', $id) . ' names a job that is not in the workflow, or the job itself';
            }
        }

        return null;
    }

    /** @param list<mixed> $steps */
    private function steps(string $named, array $steps): ?string
    {
        $ids = [];
        foreach ($steps as $i => $step) {
            $step = CiWalk::map($step);
            $id = $step['id'] ?? null;
            $wrong = self::step($step) ?? ($id !== null && (!is_string($id) || preg_match(self::ID_RE, $id) !== 1 || isset($ids[$id])) ? 'has an id GitHub does not allow, or one another step has' : null);
            if ($wrong !== null) {
                return "the step {$i} of the job {$named} {$wrong}";
            }
            is_string($id) && $ids[$id] = true;
        }

        return null;
    }

    /**
     * Why one step is refused: both or neither of `uses:` and `run:`, a key of the other kind of step, an `if:` that reads `secrets`.
     *
     * @param array<array-key, mixed> $step
     */
    private static function step(array $step): ?string
    {
        $kind = isset($step['run']) === isset($step['uses']) ? null : (isset($step['run']) ? self::USES_ONLY : self::RUN_ONLY);
        if ($kind === null || array_intersect_key($step, array_flip($kind)) !== []) {
            return 'has both or neither of uses: and run:, or a key of the other kind';
        }

        return self::secretIf($step['if'] ?? null) ? 'has an if: that reads secrets' : null;
    }

    /** Whether an `if:` reads the `secrets` context, which no `if:` may. */
    private static function secretIf(mixed $if): bool
    {
        // (round 29: the bytes of a string of the file read for each item of a list, CiRegex::bytes())
        CiRegex::bytesOf($if);

        return is_string($if) && preg_match('~(?<![\w.-])secrets\s*[.\[]~i', $if) === 1;
    }

    /**
     * Whether the expressions of a value read a context other than the ones allowed.
     *
     * @param list<string> $allowed
     */
    private static function contexts(string $value, array $allowed): bool
    {
        preg_match_all('~\$\{\{(.*?)\}\}~s', $value, $found);
        preg_match_all('~(?<![\w.\'-])([A-Za-z_][\w-]*)\s*(?=[.\[])~', preg_replace("~'(?:[^']|'')*'~", "''", implode(' ', $found[1])) ?? '', $names);

        return array_diff(array_map(strtolower(...), $names[1]), $allowed) !== [];
    }

    /**
     * Why the needs of the jobs are refused: they go round in a cycle.
     *
     * @param array<array-key, mixed> $jobs
     */
    private function cycle(array $jobs): ?string
    {
        $needs = [];
        foreach ($jobs as $id => $job) {
            $needs[(string) $id] = array_map(strval(...), is_string(CiWalk::map($job)['needs'] ?? null) ? [$job['needs']] : CiWalk::list(CiWalk::map($job)['needs'] ?? null));
        }
        $done = [];
        foreach (array_keys($needs) as $start) {
            $path = [];
            $at = $start;
            // (each job needs few others: a walk along the first unexplored need, with the jobs on the path, finds a cycle through it)
            if ($this->cyclic($at, $needs, $path, $done)) {
                return 'needs: of the jobs go round in a cycle';
            }
        }

        return null;
    }

    /**
     * @param array<string, list<string>> $needs
     * @param array<string, true> $path
     * @param array<string, true> $done
     */
    private function cyclic(string $at, array $needs, array $path, array &$done, int $depth = 0): bool
    {
        $this->budget->node();
        if (isset($path[$at]) || $depth > 256) {
            return isset($path[$at]);
        }
        if (isset($done[$at])) {
            return false;
        }
        $path[$at] = true;
        foreach ($needs[$at] ?? [] as $next) {
            if (isset($needs[$next]) && $this->cyclic($next, $needs, $path, $done, $depth + 1)) {
                return true;
            }
        }
        $done[$at] = true;

        return false;
    }
}
