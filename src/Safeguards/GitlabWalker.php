<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Symfony\Component\Yaml\Tag\TaggedValue;

/**
 * GitLab CI walker (no upstream file). Top-level jobs are mappings under keys
 * that are not reserved globals (`stages`, `variables`, `include`,
 * `workflow`, `image`, `services`, `cache`, `default`, `before_script`,
 * `after_script`, `spec`; `pages` is a real job). Only visible jobs are read
 * (in file order), each through its **effective** configuration: `extends`
 * (a string or a list) is resolved per key — a job's own value wins, a later
 * `extends` entry overrides an earlier one, and a list replaces rather than
 * merges — so a hidden `.base` contributes exactly the keys the job does not
 * override. Per job it reads `before_script`, `script` and `run[].script` (a
 * string, or a nested list); at the top level and in `default` it reads
 * `before_script`. A `!reference [.job, key]` tagged value reads only the key
 * it names, from that job's effective configuration. `after_script` is
 * non-gating (a failure there does not fail the job): its commands are collected
 * with a reason.
 *
 * Round 24 (C1, the keys by position): a job whose `allow_failure` is anything but `false` (also `exit_codes:` of any value, and in a rule), whose
 * `when` is not `on_success`, `always` or `delayed`, that is a `trigger:` job, or that extends a job the file does not have ({@see GitlabJobs::unread()})
 * is non-gating (collected with a reason). Round 25: a key or a value GitLab refuses refuses the whole file ({@see GitlabRefusal}, applied by
 * {@see CiRefusal}); the walker no longer refuses a job alone. `rules:`, `only:`/`except:` and `workflow:
 * rules:` are read together, first match, in the worlds of {@see CiConditions} ({@see GitlabRules}): the variables of the file (top, job, `extends:`,
 * filtered by `inherit: variables:`, one matrix instance at a time) are constants, a variable a rule of `workflow:` sets has a value that is not read,
 * and `changes:`/`exists:` can go either way; in the scripts a test of a variable the file sets is no guard on the environment. A `!reference [job, key,
 * …]` in `rules:` or `parallel:` is replaced by what the path names; one that cannot be resolved makes the job non-gating. A job that `needs:` (or
 * `dependencies:`, `optional:` or not) a job that does not run by itself does not run by itself either: the jobs that wait are the ones reached from
 * the jobs that do not run, backwards, once each. `workflow: rules:` that never create a pipeline make every command non-gating. A job without a
 * `before_script` of its own runs the one of `default:` (or of the top of the file) in front of its script, in one shell; the global and `default`
 * `before_script` are also read alone, gating only when some visible job runs by itself. A local `include:` is read and merged ({@see GitlabIncludes});
 * any other entry is recorded as an external and the file's commands do not gate, except beside GitLab's scanner templates ({@see GitlabJobs}). A
 * job's `trigger:` is recorded as an external too.
 *
 * @phpstan-import-type Walked from CiCollector
 */
final class GitlabWalker
{
    private const RESERVED = [
        'stages', 'variables', 'include', 'workflow', 'image', 'services', 'cache', 'default', 'before_script',
        'after_script', 'spec',
    ];
    private const AFTER_SCRIPT = 'after_script does not fail the job';
    /** The keys that matter for commands and gating; the rest of a job is never read. */
    private const KEYS = ['before_script', 'script', 'after_script', 'run', 'when', 'allow_failure', 'rules', 'trigger', 'needs', 'dependencies', 'inherit', 'image', 'only', 'except', 'parallel', 'variables'];
    /** The key of a job that `extends:` a job the file does not have, or one that extends itself ({@see GitlabJobs::UNRESOLVED}). */
    public const UNRESOLVED = GitlabJobs::UNRESOLVED;
    private const NEEDS = 'the job needs a job that does not run by itself';
    private const NO_JOB = 'no job runs by itself';

    /** @var array<string, array<array-key, mixed>> */
    private array $effective = [];
    /** @var array<string, true> */
    private array $resolving = [];
    /** @var array<string, string|null> */
    private array $reasons = [];
    /** Why nothing in the file runs (`workflow: rules:`), or `null`. */
    private ?string $pipelineOff = null;
    private ?bool $anyAutomatic = null;
    /** The image the jobs run in when they name none (`default: image:`, else the global `image:`): it decides whether the runner's shell is bash ({@see ShellImages}). */
    private mixed $defaultImage = null;
    /** The `before_script` of `default:`, else of the file: a job that sets none and takes the defaults runs it in front of its script. */
    private mixed $defaultBefore = null;
    /** @var list<string>|null the script items of the job being read, joined into one value when the job is read (null: each item is a command) */
    private ?array $items = null;
    /** @var array<string, string|null> why each job is idle by itself (`when`, `rules`), memoised */
    private array $own = [];
    /** @var array<string, true>|null the jobs that wait for a job that does not run, with those jobs */
    private ?array $waiting = null;
    /** @var array<string, list<string>|null> the variables the file sets for every job (`variables:` at the top level): {@see CiEnvironment} */
    private array $variables = [];
    private const INCLUDED = 'include: merges a configuration that is not read into this one (default:, workflow:, variables:, a job of the same name)';
    /** Why no command of the file is credited although nothing else takes its credit: the file has an `include:`; else `null`. */
    private ?string $included = null;
    /** Every `include:` of the file is one of GitLab's scanner templates ({@see GitlabJobs::onlyTemplates()}): only a job with a name of theirs is merged with something that is not read. */
    private bool $templates = false;
    /** @var array<string, string> the variables of the file as a condition reads them ({@see CiEnvironment::raw()}) */
    private array $top = [];
    /** @var list<array<array-key, mixed>>|null the rules of `workflow:`, resolved; `null` when it has none */
    private ?array $workflow = null;
    /** @var array<string, string>|null the variables the rules of `workflow:` set, each not written out */
    private ?array $late = null;
    /** Why the script of the job being read is not credited although nothing else stops it: a `!reference` in it names nothing (GitLab refuses the file). */
    private ?string $broken = null;
    /** @var array{0: int, 1: list<string>} the modes and the names a script outside a job is read with: those of the file's variables */
    private array $outside = [CiCommands::POSIX_SH | CiCommands::NO_PIPEFAIL, []];
    /** The modes of the variables the file sets for every job, with the ones the rules of `workflow:` set (round 29, F2 of the review of round 28). */
    private int $modes = 0;
    /** @var array<string, null>|null the variables the rules of `workflow:` read ({@see GitlabJobs::conditionNames()}), once for the file */
    private ?array $workflowNames = [];

    /**
     * @param array<string, array<array-key, mixed>> $jobs
     * @param array<array-key, mixed> $root the file
     */
    private function __construct(private readonly array $jobs, private readonly CiCollector $out, private readonly array $root = []) {}

    /**
     * @param array<array-key, mixed> $data
     * @return Walked
     */
    public static function walk(array $data, CiBudget $budget): array
    {
        $jobs = [];
        foreach ($data as $key => $value) {
            if (!in_array((string) $key, self::RESERVED, true) && CiWalk::map($value) !== []) {
                $jobs[(string) $key] = $value;
            }
        }
        $out = new CiCollector($budget);
        $walker = new self($jobs, $out, $data);
        $walker->globals($data);
        foreach ($data as $key => $value) {
            $walker->top((string) $key, $value);
        }
        if (isset($data['include'])) {
            $out->external('include:');
        }

        return $out->result();
    }

    /**
     * What the file says for every job: the image, the variables, and whether `workflow:` creates a pipeline at all.
     *
     * @param array<array-key, mixed> $data
     */
    private function globals(array $data): void
    {
        $this->defaultImage = GitlabJobs::defaulted($data, 'image');
        $this->defaultBefore = GitlabJobs::defaulted($data, 'before_script');
        $this->variables = CiEnvironment::ofMap($data['variables'] ?? null, true);
        $this->top = CiEnvironment::raw($data['variables'] ?? null);
        $this->outside = [CiCommands::POSIX_SH | CiCommands::NO_PIPEFAIL | CiEnvironment::modes($this->variables), $this->out->names($this->variables)];
        $this->includes($data);
        $this->pipelineOff = $this->workflowReason($data['workflow'] ?? null) ?? $this->edgeOnly();
        // (read after workflowReason(), which adds the variables of the rules of `workflow:`: round 28 read them in `outside`, before it)
        $this->modes = CiEnvironment::modes($this->variables);
        $this->workflowNames = GitlabJobs::conditionNames([$this->workflow]);
    }

    /** Why no pipeline runs (docs, `stages`: "If a pipeline contains only jobs in the .pre or .post stages, it does not run"), or `null` (round 24). */
    private function edgeOnly(): ?string
    {
        $stages = [];
        foreach (array_keys($this->jobs) as $name) {
            $stage = $this->raw((string) $name, 'stage', 0);
            str_starts_with((string) $name, '.') || $stages[] = is_string($stage) ? $stage : 'test';
        }

        return $stages !== [] && array_diff($stages, ['.pre', '.post']) === [] ? 'every job is in the .pre or the .post stage: such a pipeline does not run' : null;
    }

    /**
     * Notes an `include:` ({@see self::$included}): the included configuration is merged with this one, and what it sets in `default:`, `workflow:`,
     * `variables:` or in a job of the same name is not read, so no command of the file is credited when nothing else takes its credit first. (Round 25:
     * the keys of the file, which GitLab refuses the whole file for, are read by {@see GitlabRefusal}.)
     *
     * @param array<array-key, mixed> $data
     */
    private function includes(array $data): void
    {
        $this->templates = isset($data['include']) && GitlabJobs::onlyTemplates($data, $this->out->budget);
        $this->included = isset($data['include']) && !$this->templates ? self::INCLUDED : null;
    }

    /** One top-level entry in file order: the global `before_script` and `default`, or a visible job. */
    private function top(string $name, mixed $value): void
    {
        if ($name === 'before_script') {
            $this->collect($value, $this->globalReason());
        } elseif ($name === 'after_script') {
            $this->collect($value, self::AFTER_SCRIPT);
        } elseif ($name === 'default') {
            $this->collect(CiWalk::map($value)['before_script'] ?? null, $this->globalReason());
            $this->collect(CiWalk::map($value)['after_script'] ?? null, self::AFTER_SCRIPT);
        } elseif (isset($this->jobs[$name]) && !str_starts_with($name, '.')) {
            $this->visit($name);
        }
    }

    /** Read a visible job through its effective configuration. */
    private function visit(string $name): void
    {
        $job = $this->effective($name);
        $why = $this->reason($name);
        $this->broken = null;
        $items = $this->scriptItems($job, $why);
        $why ??= $this->broken;
        if ($items !== []) {
            // (round 28: the variables of the file are copied for each job, charged to the work meter; and their modes, the same for each, are read once)
            $own = $this->lateVariables($job) + CiEnvironment::ofMap($job['variables'] ?? null, true);
            CiRegex::copies(count($own) + count($this->variables));
            $variables = $own + $this->variables;
            $modes = ShellImages::modes($job['image'] ?? $this->defaultImage) | CiEnvironment::modes($own) | $this->modes;
            $this->out->script($items, $why ?? $this->pipelineOff, $modes, $this->out->names($variables));
        }
        $this->collect($job['after_script'] ?? null, self::AFTER_SCRIPT);
        $this->trigger($job['trigger'] ?? null);
    }

    /**
     * The runner writes `before_script` and `script` into one shell script: the items of a job are one value, so a `set +e`, a status
     * captured in one item (`check || rc=$?`) and the `exit $rc` of a later one, or a `pipefail`, are read across them.
     *
     * @param array<mixed> $job
     * @return list<string>
     */
    private function scriptItems(array $job, ?string $why): array
    {
        $this->items = [];
        // (round 24: a job without a `before_script` of its own runs the one of `default:` or of the file in the same shell, in front of its script)
        $this->collect(self::inheritsBeforeScript($job) ? $this->defaultBefore : $job['before_script'] ?? null, $why);
        $this->collect($job['script'] ?? null, $why);
        foreach (CiWalk::list($job['run'] ?? null) as $step) {
            $this->collect(CiWalk::map($step)['script'] ?? null, $why);
        }
        $items = $this->items ?? [];
        $this->items = null;

        return $items;
    }

    /**
     * A trigger job starts a child or downstream pipeline whose configuration is elsewhere: recorded as an external,
     * never followed (`trigger: {include: …}` is a child pipeline, `trigger: project` / `trigger: {project: …}` another project's).
     */
    private function trigger(mixed $trigger): void
    {
        if ($trigger === null) {
            return;
        }
        $this->out->external(isset(CiWalk::map($trigger)['include']) ? 'trigger: include' : 'trigger: project');
    }

    /** Why the global and `default` `before_script` do not gate: no job runs by itself; `null` when one does. */
    private function globalReason(): ?string
    {
        if ($this->anyAutomatic === null) {
            $this->anyAutomatic = false;
            foreach (array_keys($this->jobs) as $name) {
                if (!str_starts_with($name, '.') && $this->reason($name) === null && self::inheritsBeforeScript($this->effective($name))) {
                    $this->anyAutomatic = true;
                    break;
                }
            }
        }

        return $this->anyAutomatic ? $this->included : self::NO_JOB;
    }

    /**
     * Whether a job takes the `default` (and the global) `before_script`: it sets none of its own and `inherit: default:` is not
     * `false` or a list without `before_script`.
     *
     * @param array<array-key, mixed> $job
     */
    private static function inheritsBeforeScript(array $job): bool
    {
        $default = CiWalk::map($job['inherit'] ?? null)['default'] ?? true;
        if (array_key_exists('before_script', $job) || CiWalk::isFalse($default)) {
            return false;
        }

        return !is_array($default) || in_array('before_script', $default, true);
    }

    /**
     * Why a visible job does not run by itself and gate: the pipeline is off, the job has a key that is not read ({@see GitlabJobs::unread()}), an
     * `allow_failure` in any form but `false` (round 24: `exit_codes:` lets the job pass with the codes it lists, and neither the code the tool leaves
     * with nor the one the script maps it to is known: php-cs-fixer leaves with 8 when files need fixing), or the job does not run by itself
     * ({@see self::idle()}); `null` when it gates.
     */
    private function reason(string $name): ?string
    {
        if (array_key_exists($name, $this->reasons)) {
            return $this->reasons[$name];
        }
        $job = $this->effective($name);
        $merged = $this->templates && preg_match(GitlabJobs::TEMPLATE_JOB_RE, $name) === 1 ? self::INCLUDED : $this->included;

        return $this->reasons[$name] = $this->pipelineOff ?? GitlabJobs::unread($job, $this->out->budget) ?? GitlabJobs::allowed($job) ?? $this->idle($name) ?? $merged;
    }

    /**
     * The variables a job sets late, with a value the script cannot be read with: the ones of its matrix, the ones a rule sets when it matches, and (round
     * 24) the ones its conditions read: a test of one in its script is no guard on an environment the conditions leave free.
     *
     * @param array<array-key, mixed> $job
     * @return array<string, null>
     */
    private function lateVariables(array $job): array
    {
        $names = self::ruleVariables(array_key_exists('rules', $job) ? $this->rules($job['rules']) ?? [] : []);
        $names += GitlabJobs::namesOfJob($job, $this->workflowNames);
        foreach (CiWalk::list(CiWalk::map($job['parallel'] ?? null)['matrix'] ?? null) as $entry) {
            $names += array_fill_keys(array_map(strval(...), array_keys(CiWalk::map($entry))), null);
        }

        return $names;
    }

    /**
     * The variables a rule of the list may set (`rules: - variables:`): what such a variable holds in a script depends on the rule that matched.
     *
     * @param list<array<array-key, mixed>> $rules
     * @return array<string, null>
     */
    private static function ruleVariables(array $rules): array
    {
        $names = [];
        foreach ($rules as $rule) {
            $names += array_fill_keys(array_map(strval(...), array_keys(CiWalk::map($rule['variables'] ?? null))), null);
        }

        return $names;
    }

    /**
     * Why a job does not run by itself: its own reason ({@see self::ownIdle()}) or a `needs:` of a job that does not run by itself,
     * directly or through the jobs it needs ({@see self::waiting()}); `null` when it can.
     */
    private function idle(string $name): ?string
    {
        return $this->ownIdle($name) ?? (isset($this->waiting()[$name]) ? self::NEEDS : null);
    }

    /**
     * Why a job does not run by itself, whatever it needs: a literal `when: never|manual|on_failure`, or `rules:` that never start it
     * ({@see GitlabRules::never()}) or cannot be resolved; `null` when it can.
     */
    private function ownIdle(string $name): ?string
    {
        if (array_key_exists($name, $this->own)) {
            return $this->own[$name];
        }
        $job = $this->effective($name);
        $when = $job['when'] ?? 'on_success';
        $manual = in_array($when, GitlabRules::AUTOMATIC, true) ? null : 'when: ' . (is_string($when) ? $when : 'is not one of the words that are read');

        return $this->own[$name] = $manual ?? $this->rulesReason($job);
    }

    /**
     * Why the `rules:`, `only:` and `except:` of a job never add it by itself as a job that gates ({@see GitlabRules::never()}), or cannot be read.
     *
     * @param array<array-key, mixed> $job
     */
    private function rulesReason(array $job): ?string
    {
        $rules = array_key_exists('rules', $job) ? $this->rules($job['rules']) : null;
        $cells = GitlabJobs::cells($job['parallel'] ?? null, $this->out->budget);
        if (array_key_exists('rules', $job) && $rules === null) {
            return 'rules: a !reference could not be resolved';
        }
        if ($cells === null) {
            return 'parallel: matrix: is not a list of maps of values that are written out, or has too many instances or variables';
        }

        return GitlabRules::allowFailure($rules ?? []) ?? GitlabRules::never($job, $rules, $this->scope($job, $cells));
    }

    /**
     * The variables that have a value in the conditions of a job (round 24): for each instance of its matrix, the variables of the instance over the
     * job's own (with those of the jobs it extends) over the ones of the file it takes ({@see GitlabJobs::inherited()}); a variable a rule sets is set
     * after the rule matched, and is not among them. `workflow:` reads the variables of the file.
     *
     * @param array<array-key, mixed> $job
     * @param list<array<string, string>> $cells
     * @return array{cells: list<array<string, string|null>>, own: array<string, string|null>, top: array<string, string|null>, workflow: list<array<array-key, mixed>>|null}
     */
    private function scope(array $job, array $cells): array
    {
        // (a variable a rule of `workflow:` sets stands between the job's and the file's: its value depends on the rule that matched)
        // (round 28: the variables of the rules of `workflow:` are listed once, and the copy for each job is charged to the work meter)
        $late = $this->late ??= array_fill_keys(array_keys(self::ruleVariables($this->workflow ?? [])), CiConditions::OPAQUE);
        CiRegex::copies(count($late) + count($this->top));
        $own = CiEnvironment::raw($job['variables'] ?? null) + $late + GitlabJobs::inherited($this->top, $job['inherit'] ?? null);

        // (round 27: the instances and the job's variables apart, joined one instance at a time by GitlabRules::never(): 64 instances, each a copy of
        // thousands of variables, were built at once)
        return ['cells' => $cells, 'own' => $own, 'top' => $this->top, 'workflow' => $this->workflow];
    }

    /**
     * The jobs that wait for a job that does not run by itself, with those jobs: the nodes reached backwards over `needs:` from the jobs
     * that are idle on their own, once each, every edge charged. `needs:` is a list of names or of `{job: name}` maps.
     *
     * @return array<string, true>
     */
    private function waiting(): array
    {
        if ($this->waiting !== null) {
            return $this->waiting;
        }
        $seeds = [];
        $dependents = [];
        foreach (array_keys($this->jobs) as $name) {
            $name = (string) $name;
            if ($this->ownIdle($name) !== null) {
                $seeds[] = $name;
            }
            foreach ($this->needed($name) as $needed) {
                $dependents[$needed][] = $name;
            }
        }

        return $this->waiting = CiWalk::reach($seeds, $dependents, $this->out->budget);
    }

    /**
     * The jobs a job `needs:` that exist (a name, or a `{job: name}` map), every one charged.
     *
     * @return list<string>
     */
    private function needed(string $name): array
    {
        $job = $this->effective($name);
        $found = [];
        // (round 24: `dependencies:` names the jobs whose artifacts the job takes, and is read like `needs:`. An `optional: true` need is waited for too:
        // the docs let the job start without it only when the needed job is not in the pipeline, and a manual job is in it)
        foreach ([...self::names($job['needs'] ?? null), ...self::names($job['dependencies'] ?? null)] as $need) {
            $this->out->budget->node();
            $needed = is_string($need) ? $need : CiWalk::map($need)['job'] ?? null;
            if (is_string($needed) && isset($this->jobs[$needed])) {
                $found[] = $needed;
            }
        }

        return $found;
    }

    /**
     * A `needs:` or a `dependencies:` as a list of entries (a single name is a list of one).
     *
     * @return list<mixed>
     */
    private static function names(mixed $value): array
    {
        return is_string($value) ? [$value] : CiWalk::list($value);
    }

    /**
     * The rules of a `rules:` value with every `!reference [job, rules]` replaced by the rules of that job's effective
     * configuration, or `null` when one cannot be resolved (a missing job or key, a cycle, a tag that is not a reference).
     *
     * @return list<array<array-key, mixed>>|null
     */
    private function rules(mixed $value, int $depth = 0): ?array
    {
        $this->out->budget->node();
        if ($value instanceof TaggedValue) {
            return $this->referencedRules($value, $depth);
        }
        $flat = [];
        foreach (CiWalk::list($value) as $rule) {
            $this->out->budget->node();
            $inner = $rule instanceof TaggedValue ? $this->referencedRules($rule, $depth) : [CiWalk::map($rule)];
            if ($inner === null) {
                return null;
            }
            array_push($flat, ...$inner);
        }

        return $flat;
    }

    /**
     * The rules a `!reference [job, key, …]` names: the value at that path of the job's configuration, resolved like a `rules:` value.
     *
     * @return list<array<array-key, mixed>>|null
     */
    private function referencedRules(TaggedValue $tagged, int $depth): ?array
    {
        $path = CiWalk::list($tagged->getValue());
        $job = $path[0] ?? null;
        $marker = GitlabJobs::referenceMarker($path);
        if ($tagged->getTag() !== 'reference' || $marker === null || !is_string($job) || $depth > 8 || isset($this->resolving[$marker])) {
            return null;
        }
        $value = GitlabJobs::asRules($this->at($job, array_slice($path, 1)), $path);
        if ($value === null) {
            return null;
        }
        $this->resolving[$marker] = true;
        $rules = $this->rules($value, $depth + 1);
        unset($this->resolving[$marker]);

        return $rules;
    }

    /**
     * The value at `$path` (keys and list indexes) of a job: the first key from its effective configuration, or, for a key the
     * walker does not read, from the job and its `extends` (the last entry wins); `null` when it is not there.
     *
     * @param list<mixed> $path
     */
    private function at(string $job, array $path): mixed
    {
        $key = array_shift($path);
        if (!is_string($key) || !isset($this->jobs[$job])) {
            return null;
        }
        $value = in_array($key, self::KEYS, true) ? ($this->effective($job)[$key] ?? null) : $this->raw($job, $key, 0);
        foreach ($path as $step) {
            $this->out->budget->node();
            $value = is_array($value) && (is_string($step) || is_int($step)) ? ($value[$step] ?? null) : null;
        }

        return $value;
    }

    /** The value of `$key` in the configuration of `$job` or of the jobs it extends (the last entry first), a few levels deep. */
    private function raw(string $job, string $key, int $depth): mixed
    {
        $this->out->budget->node();
        $config = $this->jobs[$job] ?? [];
        if (array_key_exists($key, $config) || $depth > 8) {
            return $config[$key] ?? null;
        }
        $extends = $config['extends'] ?? null;
        foreach (array_reverse(is_string($extends) ? [$extends] : CiWalk::list($extends)) as $parent) {
            $value = is_string($parent) ? $this->raw($parent, $key, $depth + 1) : null;
            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Why `workflow:` creates no pipeline: its `rules:` is empty, cannot be resolved, or has no rule that can match with a `when` other than
     * `never` (first match decides, {@see GitlabRules::noPipeline()}; an `if:` is read with the variables of the file, round 23); `null` when it can.
     */
    private function workflowReason(mixed $workflow): ?string
    {
        $workflow = CiWalk::map($workflow);
        if (!array_key_exists('rules', $workflow)) {
            return null;
        }
        $this->workflow = $this->rules($workflow['rules']);
        if ($this->workflow === null) {
            return 'workflow:rules could not be resolved';
        }
        // (a variable a rule of the workflow may set has a value in the scripts that depends on the rule that matched)
        $this->variables = self::ruleVariables($this->workflow) + $this->variables;

        return GitlabRules::noPipeline($this->workflow, $this->top);
    }

    /**
     * The command-relevant keys of a job after `extends`: parents first (later entries override earlier ones), then the job's own.
     *
     * @return array<array-key, mixed>
     */
    private function effective(string $name): array
    {
        if (isset($this->effective[$name])) {
            return $this->effective[$name];
        }
        if (!isset($this->jobs[$name]) || isset($this->resolving[$name])) {
            return [self::UNRESOLVED => true];
        }
        $this->out->budget->node();
        $this->resolving[$name] = true;
        $job = $this->jobs[$name];
        $merged = [];
        $extends = $job['extends'] ?? null;
        // (round 24: GitLab merges two maps key by key, a few levels deep, and replaces anything else: a job that sets `only: variables:` keeps the
        // `only: refs:` of the job it extends)
        foreach (is_string($extends) ? [$extends] : CiWalk::list($extends) as $parent) {
            $merged = GitlabJobs::over($merged, is_string($parent) ? $this->effective($parent) : [self::UNRESOLVED => true]);
        }
        $merged = GitlabJobs::over($merged, array_intersect_key($job, array_flip(self::KEYS)));
        if (isset($merged['parallel'])) {
            $merged['parallel'] = GitlabJobs::dereferenced($merged['parallel'], $this->root, $this->out->budget);
        }
        unset($this->resolving[$name]);

        return $this->effective[$name] = $merged;
    }

    /** Collect a `script`-like value: a string, a nested list, or a `!reference` (resolved to the key it names). */
    private function collect(mixed $value, ?string $why): void
    {
        $why ??= $this->pipelineOff;
        if (is_string($value)) {
            // a script outside a job (the global `before_script`, an `after_script`) runs in the image of whichever job takes it: the shell may be /bin/sh
            // (the modes and the names of the file's variables are read once, in globals(): reading them for every item was quadratic)
            $this->items === null ? $this->out->command($value, $why, null, false, $this->outside[0], $this->outside[1]) : $this->items[] = $value;
        } elseif ($value instanceof TaggedValue) {
            $this->reference($value, $why);
        } else {
            foreach (CiWalk::list($value) as $item) {
                $this->out->budget->node();
                $this->collect($item, $why);
            }
        }
    }

    /**
     * `!reference [.job, key, …]`: what the path names in that job's configuration (a key it reads, or any key of the job or its
     * `extends`, then keys and list indexes), once per resolution (cycle-safe), at most {@see GitlabJobs::MAX_PATH} steps.
     */
    private function reference(TaggedValue $tagged, ?string $why): void
    {
        $path = CiWalk::list($tagged->getValue());
        $marker = GitlabJobs::referenceMarker($path);
        if ($tagged->getTag() !== 'reference' || $marker === null || !is_string($path[0]) || isset($this->resolving[$marker])) {
            return;
        }
        $this->resolving[$marker] = true;
        $value = $this->at($path[0], array_slice($path, 1));
        $this->broken = $value === null ? 'a !reference names a key the file does not have' : $this->broken;
        $this->collect($value, $why);
        unset($this->resolving[$marker]);
    }
}
