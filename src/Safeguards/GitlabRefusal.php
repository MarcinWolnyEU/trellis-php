<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Symfony\Component\Yaml\Tag\TaggedValue;

/**
 * Why GitLab refuses a configuration as a whole (no upstream file; round 25). GitLab validates the configuration after the includes and `extends:` are
 * merged (`Config#build_config`), and any error of any entry fails the creation of the pipeline: no job of the file runs. Round 24 refused a job alone
 * for a few such errors (a stage, a need, a rule key) and still credited the other jobs of the file. The configuration is read here against GitLab's
 * own entries (`lib/gitlab/ci/config/entry/*.rb`, gitlab.com/gitlab-org/gitlab, read 2026-11-17 by the round 24 review): the keys of the root, of
 * `default:`, of `workflow:` and of every visible job (after `extends:`) with the types of their values ({@see self::TABLE}), and the rules between them:
 *
 * - a visible job has `script:` (or `trigger:` or `run:`, which exclude it); `rules:` exclude `only:`, `except:` and `start_in:`; `start_in:` goes with
 *   `when: delayed` and the other way round; `publish:` stands in a `pages` job;
 * - a key the root and `default:` both set (`before_script`, `image`, `services`, `cache`, `after_script`); a hidden job that is empty;
 * - a stage that `stages:` lacks; `needs:` and `dependencies:` of a job that is not in the file (an `optional:` need may name none), of the job itself,
 *   of a job of a later stage, or round in a cycle; `dependencies:` outside the `needs:` of a job that has some; a need of a job whose rules never add
 *   it, from a job that is always added (the pipeline fails to start);
 * - `extends:` of a job that is not there, round in a cycle, or more than ten levels deep;
 * - (round 26) a pattern RE2 does not compile, wherever GitLab compiles one: `rules: if:`, `workflow:` and `include:` rules, the refs and
 *   `variables:` of `only:`/`except:`, `coverage:` ({@see CiRe2}).
 *
 * A file with an `include:` that is not read ({@see GitlabIncludes}) may get a script, a stage, a job or a key from it: what such a file names is not
 * required to be in it (a script, a stage, the job of a need, of `extends:` or of a `!reference`), and the rest is read as it stands (an included
 * configuration does not take a key away).
 *
 * Not read (and so not credited) beside them: a `$[[ … ]]` interpolation of inputs.
 */
final class GitlabRefusal
{
    private const COMMANDS = ['strs', 10];
    private const TABLE = [
        'references' => true,
        'commands' => self::COMMANDS,
        'image' => ['or', 'str', ['map', ['name' => 'str', 'entrypoint' => ['list', 'str'], 'ports' => 'any', 'pull_policy' => 'any', 'docker' => 'any', 'kubernetes' => 'any'], 'req' => 'name']],
        'service' => ['or', 'str', ['map', ['name' => 'str', 'entrypoint' => ['list', 'str'], 'ports' => 'any', 'pull_policy' => 'any', 'docker' => 'any', 'kubernetes' => 'any',
            'command' => ['list', 'str'], 'alias' => 'str', 'variables' => '@jobVariables'], 'req' => 'name']],
        'services' => ['list', '@service'],
        'cacheOne' => ['map', ['key' => 'any', 'untracked' => 'bool', 'paths' => ['list', 'str'], 'when' => ['enum', 'on_success on_failure always'], 'policy' => 'str',
            'unprotect' => 'bool', 'fallback_keys' => ['list', 'str']], 'null' => true],
        'cache' => ['or', 'null', '@cacheOne', ['list', '@cacheOne']],
        'artifacts' => ['map', ['name' => 'str', 'untracked' => 'bool', 'paths' => ['list', 'str'], 'reports' => ['dict', 'any'], 'when' => ['enum', 'on_success on_failure always'],
            'expire_in' => 'str', 'expose_as' => 'str', 'exclude' => ['list', 'str'], 'public' => 'bool', 'access' => ['enum', 'none developer maintainer all']], 'null' => true],
        'environment' => ['or', 'str', ['map', ['name' => 'str', 'url' => 'str', 'action' => ['enum', 'start stop prepare verify access'], 'on_stop' => 'str', 'auto_stop_in' => 'str',
            'kubernetes' => ['dict', 'any'], 'deployment_tier' => 'str'], 'req' => 'name', 'null' => true]],
        'retry' => ['or', ['int', 0, 2], ['map', ['max' => ['int', 0, 2], 'when' => ['or', 'str', ['list', 'str']], 'exit_codes' => ['or', 'int', ['list', 'int']]], 'null' => true]],
        'parallel' => ['or', ['int', 1, 200], ['map', ['matrix' => ['list', ['dict', 'any']]], 'req' => 'matrix']],
        'value' => ['or', 'scalar', 'null'],
        'rootVariables' => ['dict', ['or', '@value', ['map', ['value' => '@value', 'description' => ['or', 'str', 'int'], 'expand' => 'bool', 'options' => ['list', 'str']], 'null' => true]]],
        'jobVariables' => ['dict', ['or', '@value', ['map', ['value' => '@value', 'expand' => 'bool'], 'null' => true]]],
        'inherit' => ['map', ['default' => ['or', 'bool', ['list', ['enum', 'before_script after_script hooks cache image services interruptible timeout retry tags artifacts id_tokens']]],
            'variables' => ['or', 'bool', ['list', 'str']]], 'null' => true],
        'need' => ['or', 'nestr', ['map', ['job' => 'str', 'artifacts' => 'bool', 'optional' => 'bool', 'parallel' => 'any'], 'req' => 'job', 'null' => true],
            ['map', ['pipeline' => 'str', 'job' => 'str', 'artifacts' => 'bool', 'optional' => 'bool'], 'req' => 'pipeline job', 'null' => true],
            ['map', ['project' => 'str', 'job' => 'str', 'ref' => 'str', 'artifacts' => 'bool', 'optional' => 'bool'], 'req' => 'project job ref', 'null' => true]],
        'needs' => ['or', ['list', '@need'], ['and-not-str', '@need']],
        'policy' => ['or', ['list', 'str'], ['map', ['refs' => ['list', 'str'], 'kubernetes' => ['enum', 'active'], 'variables' => ['list', 'str'], 'changes' => ['list', 'str']], 'null' => true]],
        'paths' => ['or', ['list', 'str'], ['map', ['paths' => ['list', 'str'], 'compare_to' => 'str', 'regexp' => 'str', 'project' => 'str', 'ref' => 'str'], 'null' => true]],
        'rule' => ['map', ['if' => 'str', 'changes' => '@paths', 'exists' => '@paths', 'when' => ['enum', 'on_success on_failure always manual delayed never'], 'allow_failure' => 'bool',
            'variables' => ['dict', '@value'], 'start_in' => 'str', 'interruptible' => 'bool', 'needs' => ['list', 'any']], 'null' => true],
        'rules' => ['or', 'tag', ['list', ['or', 'tag', '@rule', ['list', ['or', 'tag', '@rule']]]]],
        'trigger' => ['or', 'str', ['map', ['include' => 'any', 'project' => 'str', 'branch' => 'str', 'strategy' => 'str', 'forward' => 'any', 'inputs' => 'any'], 'null' => true]],
        'hooks' => ['map', ['pre_get_sources_script' => self::COMMANDS], 'null' => true],
        'job' => ['map', [
            'script' => self::COMMANDS, 'before_script' => self::COMMANDS, 'after_script' => self::COMMANDS, 'run' => ['list', ['dict', 'any']],
            'when' => ['enum', 'on_success on_failure always manual delayed'], 'allow_failure' => ['or', 'bool', ['map', ['exit_codes' => ['or', 'int', ['list', 'int']]], 'req' => 'exit_codes']],
            'rules' => '@rules', 'only' => '@policy', 'except' => '@policy', 'needs' => '@needs', 'dependencies' => ['list', 'str'], 'inherit' => '@inherit', 'parallel' => '@parallel',
            'extends' => ['or', 'str', ['list', 'str']], 'trigger' => '@trigger', 'variables' => '@jobVariables', 'image' => '@image', 'stage' => 'str', 'services' => '@services',
            'cache' => '@cache', 'artifacts' => '@artifacts', 'coverage' => 'str', 'tags' => ['list', 'str'], 'timeout' => 'str', 'retry' => '@retry', 'interruptible' => 'bool',
            'environment' => '@environment', 'release' => ['map', ['tag_name' => 'str', 'tag_message' => 'str', 'name' => 'str', 'description' => 'str', 'ref' => 'str', 'released_at' => 'str',
                'milestones' => ['or', 'str', ['list', 'str']], 'assets' => 'any'], 'req' => 'tag_name description'],
            'resource_group' => 'str', 'secrets' => ['dict', ['map', ['vault' => 'any', 'file' => 'bool', 'token' => 'str', 'azure_key_vault' => 'any', 'gcp_secret_manager' => 'any',
                'akeyless' => 'any', 'gitlab_secrets_manager' => 'any', 'aws_secrets_manager' => 'any']]], 'id_tokens' => ['dict', 'any'], 'hooks' => '@hooks', 'dast_configuration' => 'any', 'identity' => ['enum', 'google_cloud'],
            'pages' => ['or', 'bool', ['map', ['path_prefix' => 'str', 'expire_in' => 'str', 'publish' => 'str'], 'null' => true]], 'publish' => 'str', 'manual_confirmation' => 'str',
            'start_in' => 'str',
        ], 'null' => true],
        'default' => ['map', ['after_script' => self::COMMANDS, 'artifacts' => '@artifacts', 'before_script' => self::COMMANDS, 'cache' => '@cache', 'hooks' => '@hooks', 'id_tokens' => ['dict', 'any'],
            'image' => '@image', 'interruptible' => 'bool', 'retry' => '@retry', 'services' => '@services', 'tags' => ['list', 'str'], 'timeout' => 'str'], 'null' => true],
        'workflow' => ['map', ['rules' => ['or', 'tag', ['list', ['or', 'tag', ['map', ['if' => 'str', 'changes' => '@paths', 'exists' => '@paths', 'when' => ['enum', 'always never'],
            'variables' => ['dict', '@value'], 'auto_cancel' => 'any', 'start_in' => 'any', 'allow_failure' => 'any', 'needs' => 'any'], 'null' => true]]]], 'name' => 'str',
            'auto_cancel' => ['map', ['on_new_commit' => ['enum', 'conservative interruptible none'], 'on_job_failure' => ['enum', 'none all']], 'null' => true]], 'null' => true],
        'root' => ['map', ['default' => '@default', 'include' => 'any', 'before_script' => self::COMMANDS, 'image' => '@image', 'services' => '@services', 'after_script' => self::COMMANDS,
            'variables' => '@rootVariables', 'stages' => ['strs', 10], 'cache' => '@cache', 'workflow' => '@workflow'], 'null' => true],
    ];
    /** The keys of the root, beside jobs. */
    public const ROOT_KEYS = ['default', 'include', 'before_script', 'image', 'services', 'after_script', 'variables', 'stages', 'cache', 'workflow'];
    /** The keys the root and `default:` may not both set (`Default#overwrite_entry`). */
    private const INHERITED = ['before_script', 'image', 'services', 'cache', 'after_script'];
    private const DEFAULT_STAGES = ['.pre', 'build', 'test', 'deploy', '.post'];
    /** The keys a job may not have together (`mutually_exclusive_keys`, `disallowed_keys` of `rules:`). */
    private const EXCLUSIVE = [['script', 'trigger'], ['run', 'trigger'], ['script', 'run'], ['before_script', 'run'], ['after_script', 'run'], ['rules', 'only'],
        ['rules', 'except'], ['rules', 'start_in']];
    /** The most levels of `extends:` (`MAX_NESTING_LEVELS`). */
    private const MAX_EXTENDS = 10;

    /** @var array<string, array<array-key, mixed>> */
    private array $jobs = [];
    /** @var array<string, string> the stage of each visible job */
    private array $stageOf = [];
    /** @var array<array-key, int> the place of each stage of the file, the first (round 28) */
    private array $stageAt = [];

    /** Whether an `include:` is not read: what the file names may stand there. */
    private readonly bool $open;

    /** @param array<array-key, mixed> $data */
    private function __construct(private readonly array $data, private readonly CiBudget $budget)
    {
        $this->open = isset($data['include']);
    }

    /**
     * Why GitLab refuses the configuration, or `null`.
     *
     * @param array<array-key, mixed> $data the configuration with its local includes merged in
     */
    public static function of(array $data, CiBudget $budget): ?string
    {
        return (new self($data, $budget))->reason();
    }

    private function reason(): ?string
    {
        // (round 25, from the fuzz: GitLab's lexeme `Pattern` takes two characters at least, `/./` is an invalid expression in any condition)
        if (self::singleCharacter($this->data, $this->budget)) {
            return 'a condition holds a pattern of one character (/x/), an invalid expression';
        }
        // (round 26: GitLab compiles every pattern with RE2 alone, and one RE2 does not compile refuses the file, CiRe2)
        $where = CiRe2::gitlabRoot($this->data, $this->target(...), $this->budget);
        if ($where !== null) {
            return "{$where} has a pattern RE2 does not compile";
        }
        $root = $this->sorted();
        if (is_string($root)) {
            return $root;
        }
        $wrong = CiSchema::check($root, '@root', self::TABLE, $this->budget);

        return ($wrong === null ? null : "{$wrong} is not what GitLab allows there") ?? self::inherited($root) ?? $this->jobsReason();
    }

    /**
     * The keys of the root that are keywords; the jobs go to {@see self::$jobs}. A string: why a job or a hidden job is refused.
     *
     * @return array<string, mixed>|string
     */
    private function sorted(): array|string
    {
        $root = [];
        foreach ($this->data as $key => $value) {
            $key = (string) $key;
            if (in_array($key, self::ROOT_KEYS, true)) {
                $root[$key] = $value;

                continue;
            }
            $hidden = str_starts_with($key, '.');
            if ($hidden ? $value === null || $value === [] : CiWalk::map($value) === []) {
                return ($hidden ? 'the hidden job ' : 'the job ') . $this->name($key) . ($hidden ? ' is empty' : ' is not a map of keys');
            }
            $hidden || $this->jobs[$key] = CiWalk::map($value);
        }

        return $root;
    }

    /**
     * A key the root and `default:` both set.
     *
     * @param array<string, mixed> $root
     */
    private static function inherited(array $root): ?string
    {
        foreach (self::INHERITED as $key) {
            if (array_key_exists($key, $root) && array_key_exists($key, CiWalk::map($root['default'] ?? null))) {
                return "{$key}: is set at the top of the file and in default:";
            }
        }

        return null;
    }

    private function jobsReason(): ?string
    {
        $merged = [];
        foreach (array_keys($this->jobs) as $name) {
            $job = $this->extended($name, 0, []);
            if (is_string($job)) {
                return $job;
            }
            $wrong = $this->jobReason($name, $job);
            if ($wrong !== null) {
                return $wrong;
            }
            $merged[$name] = $job;
            $this->stageOf[$name] = is_string($job['stage'] ?? null) ? $job['stage'] : 'test';
        }

        return ($this->open ? null : $this->placed($merged)) ?? $this->cycle($merged);
    }

    /**
     * Why a job after `extends:` is refused on its own: its keys and values, the rules between them, a `!reference` that names nothing.
     *
     * @param array<array-key, mixed> $job
     */
    private function jobReason(string $name, array $job): ?string
    {
        $wrong = CiSchema::check($job, '@job', self::TABLE, $this->budget, $this->name($name)) ?? $this->own($name, $job) ?? $this->patterns($name, $job);
        if ($wrong !== null) {
            return str_contains($wrong, ' ') ? $wrong : "{$wrong} is not what GitLab allows there";
        }

        return $this->open ? null : $this->references($job, $this->name($name));
    }

    /**
     * A key of a job (after `extends:`) with a pattern RE2 does not compile ({@see CiRe2}: `rules:`, `only:`, `except:`, `coverage:`).
     *
     * @param array<array-key, mixed> $job
     */
    private function patterns(string $name, array $job): ?string
    {
        $key = CiRe2::gitlabJob($job, $this->target(...), $this->budget);

        return $key === null ? null : "the {$key}: of the job {$this->name($name)} has a pattern RE2 does not compile";
    }

    /**
     * Why a job is refused where it stands among the others: its stage, its needs and its dependencies.
     *
     * @param array<string, array<array-key, mixed>> $jobs
     */
    private function placed(array $jobs): ?string
    {
        $stages = $this->stages();
        // (round 28: the place of each stage, the first, looked up for each job and each need instead of searched for: they were a product with the stages)
        foreach ($stages as $i => $stage) {
            $this->stageAt[$stage] ??= $i;
        }
        foreach ($jobs as $name => $job) {
            $wrong = isset($this->stageAt[$this->stageOf[$name]]) ? $this->needsReason($name, $job, $jobs) : "the stage of the job {$this->name($name)} is not one of the stages of the file";
            if ($wrong !== null) {
                return $wrong;
            }
        }

        return null;
    }

    /**
     * A job with the keys of the jobs it extends merged in (GitLab's reverse deep merge), or why `extends:` is refused.
     *
     * @param array<string, true> $path
     * @return array<array-key, mixed>|string
     */
    private function extended(string $name, int $depth, array $path): array|string
    {
        $this->budget->node();
        $own = CiWalk::map($this->data[$name] ?? null);
        if ($own === []) {
            return $this->open ? [] : "extends: names {$this->name($name)}, which is not a job of the file";
        }
        if (isset($path[$name]) || $depth > self::MAX_EXTENDS) {
            return 'extends: is circular or more than ' . self::MAX_EXTENDS . ' levels deep';
        }
        $merged = $this->parents($own['extends'] ?? null, $depth + 1, $path + [$name => true]);

        return is_string($merged) ? $merged : GitlabJobs::over($merged, $own);
    }

    /**
     * The jobs an `extends:` names, merged in their order, or why one is refused.
     *
     * @param array<string, true> $path
     * @return array<array-key, mixed>|string
     */
    private function parents(mixed $extends, int $depth, array $path): array|string
    {
        $merged = [];
        foreach (is_string($extends) ? [$extends] : CiWalk::list($extends) as $parent) {
            $base = is_string($parent) ? $this->extended($parent, $depth, $path) : 'extends: names something that is not a job';
            if (is_string($base)) {
                return $base;
            }
            $merged = GitlabJobs::over($merged, $base);
        }

        return $merged;
    }

    /**
     * The rules a job breaks on its own: `script:` and the keys it excludes, `start_in:`, `publish:`, the length of its name.
     *
     * @param array<array-key, mixed> $job
     */
    private function own(string $name, array $job): ?string
    {
        $named = $this->name($name);

        return self::exclusive($job, $named) ?? $this->scriptless($job, $named) ?? self::delays($job, $named) ?? self::values($name, $job, $named);
    }

    /** @param array<array-key, mixed> $job */
    private static function exclusive(array $job, string $named): ?string
    {
        foreach (self::EXCLUSIVE as [$a, $b]) {
            if (array_key_exists($a, $job) && array_key_exists($b, $job)) {
                return "the job {$named} has both {$a}: and {$b}:";
            }
        }

        return null;
    }

    /** @param array<array-key, mixed> $job */
    private function scriptless(array $job, string $named): ?string
    {
        $script = $job['script'] ?? null;
        $none = $script === null || $script === '' || $script === [];

        return $none && !$this->open && !isset($job['trigger']) && !isset($job['run']) ? "the job {$named} has no script:" : null;
    }

    /** @param array<array-key, mixed> $job */
    private static function delays(array $job, string $named): ?string
    {
        if (self::untimed($job)) {
            return "the job {$named} has start_in: without when: delayed, or the other way round";
        }
        foreach (CiWalk::list($job['rules'] ?? null) as $rule) {
            if (is_array($rule) && ($rule === [] || (!array_is_list($rule) && self::untimed($rule)))) {
                return "a rule of the job {$named} is empty, or has start_in: without when: delayed, or the other way round";
            }
        }

        return null;
    }

    /**
     * Whether a job or a rule has `start_in:` without `when: delayed`, or the other way round.
     *
     * @param array<array-key, mixed> $node
     */
    private static function untimed(array $node): bool
    {
        return (($node['when'] ?? null) === 'delayed') !== isset($node['start_in']);
    }

    /** @param array<array-key, mixed> $job */
    private static function values(string $name, array $job, string $named): ?string
    {
        foreach (['timeout', 'start_in'] as $key) {
            if (isset($job[$key]) && !self::duration($job[$key])) {
                return "the job {$named} has a {$key}: that is no duration";
            }
        }

        return strlen($name) > 255 || self::misplaced($name, $job) ? "the job {$named} has a name over 255 bytes, publish: outside a pages job, or a coverage: that is no pattern" : null;
    }

    /**
     * A `publish:` outside a `pages` job, or a `coverage:` that is no pattern.
     *
     * @param array<array-key, mixed> $job
     */
    private static function misplaced(string $name, array $job): bool
    {
        $coverage = $job['coverage'] ?? null;

        return (isset($job['publish']) && $name !== 'pages' && !isset($job['pages'])) || (is_string($coverage) && preg_match('~^/.+/[a-z]*$~s', $coverage) !== 1);
    }

    /**
     * Whether a value can be a duration (ChronicDuration): a string with a number in it, in figures or in words. A text with neither (`zz`) is refused.
     */
    private static function duration(mixed $value): bool
    {
        return is_string($value) && preg_match('~\d|\b(?:an?|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|fifteen|twenty|thirty|forty|fifty|sixty|half)\b~i', $value) === 1;
    }

    /** @return list<string> the stages of the file, `.pre` and `.post` with them */
    private function stages(): array
    {
        $stages = $this->data['stages'] ?? null;
        if (!is_array($stages) || !array_is_list($stages)) {
            return self::DEFAULT_STAGES;
        }
        $known = ['.pre'];
        array_walk_recursive($stages, static function (mixed $stage) use (&$known): void {
            $known[] = (string) $stage;
        });
        $known[] = '.post';

        return $known;
    }

    /**
     * Why the `needs:` or the `dependencies:` of a job are refused.
     *
     * @param array<array-key, mixed> $job
     * @param array<string, array<array-key, mixed>> $jobs
     */
    private function needsReason(string $name, array $job, array $jobs): ?string
    {
        $needed = [];
        foreach (self::needList($job) as $need) {
            $this->budget->node();
            $map = CiWalk::map($need);
            if (isset($map['project']) || isset($map['pipeline'])) {
                continue;
            }
            $other = is_string($need) ? $need : (string) ($map['job'] ?? '');
            $needed[$other] = true;
            $wrong = $this->needReason([$name, $other], $job, ($map['optional'] ?? false) === true, $jobs);
            if ($wrong !== null) {
                return $wrong;
            }
        }

        return $this->dependenciesReason($name, $job, $needed, $jobs);
    }

    /**
     * The needs of a job: the items of its `needs:` list, or the one map it is.
     *
     * @param array<array-key, mixed> $job
     * @return list<mixed>
     */
    private static function needList(array $job): array
    {
        $needs = $job['needs'] ?? null;

        return is_array($needs) && !array_is_list($needs) ? [$needs] : CiWalk::list($needs);
    }

    /**
     * Why one need of a job is refused: it names a job the file does not have (and is not optional), the job itself, a job of a later stage, or a job
     * that is never added while the job always is (the pipeline fails to start).
     *
     * @param array{0: string, 1: string} $pair the job and the job it needs
     * @param array<array-key, mixed> $job
     * @param array<string, array<array-key, mixed>> $jobs
     */
    private function needReason(array $pair, array $job, bool $optional, array $jobs): ?string
    {
        [$name, $other] = $pair;
        $wrong = isset($jobs[$other]) ? $other === $name || $this->later($other, $name) : !$optional;
        if ($wrong) {
            return "needs: of the job {$this->name($name)} names a job that is not in the file, the job itself, or a job of a later stage";
        }

        return !$optional && self::always($job) && self::never($jobs[$other] ?? []) ? "the job {$this->name($name)} needs a job that is never added, so the pipeline fails to start" : null;
    }

    /**
     * Why the `dependencies:` of a job are refused.
     *
     * @param array<array-key, mixed> $job
     * @param array<string, true> $needed the jobs of its `needs:`
     * @param array<string, array<array-key, mixed>> $jobs
     */
    private function dependenciesReason(string $name, array $job, array $needed, array $jobs): ?string
    {
        foreach (CiWalk::list($job['dependencies'] ?? null) as $dependency) {
            $dependency = (string) $dependency;
            $outside = isset($job['needs']) && !isset($needed[$dependency]);
            if (!isset($jobs[$dependency]) || $outside || $this->later($dependency, $name)) {
                return "dependencies: of the job {$this->name($name)} names a job that is not in the file, of a later stage, or not among its needs:";
            }
        }

        return null;
    }

    /**
     * Whether a job stands in a stage after the stage of another.
     */
    private function later(string $job, string $than): bool
    {
        return ($this->stageAt[$this->stageOf[$job]] ?? false) > ($this->stageAt[$this->stageOf[$than]] ?? false);
    }

    /** Why a `!reference` in a value is refused: it names a key the file does not have (`Gitlab::Ci::Config::Yaml::Tags::Reference`). */
    private function references(mixed $value, string $at): ?string
    {
        $this->budget->node();
        if ($value instanceof TaggedValue) {
            return $this->target($value) === null ? "a !reference in {$at} names a key the file does not have" : null;
        }
        foreach (is_array($value) ? $value : [] as $inner) {
            $wrong = $this->references($inner, $at);
            if ($wrong !== null) {
                return $wrong;
            }
        }

        return null;
    }

    /** What a `!reference` names: a key of the root, a job with what it extends, or a value below one (`!reference [.php_versions]` is a whole key). */
    private function target(TaggedValue $tagged): mixed
    {
        $path = CiWalk::list($tagged->getValue());
        $first = is_string($path[0] ?? null) ? $path[0] : null;
        if ($tagged->getTag() !== 'reference' || $first === null || !array_key_exists($first, $this->data)) {
            return null;
        }
        $target = CiWalk::map($this->data[$first]) !== [] ? $this->extended($first, 0, []) : $this->data[$first];

        return is_string($target) && CiWalk::map($this->data[$first]) !== [] ? null : self::below($target, array_slice($path, 1));
    }

    /**
     * The value a path of keys and indexes names below a value.
     *
     * @param list<mixed> $steps
     */
    private static function below(mixed $value, array $steps): mixed
    {
        foreach ($steps as $step) {
            $value = is_array($value) && (is_string($step) || is_int($step)) ? ($value[$step] ?? null) : null;
        }

        return $value;
    }

    /** Whether a condition (a string beside `=~` or `!~`) anywhere in a value has a pattern of one character. Every node is charged. */
    private static function singleCharacter(mixed $value, CiBudget $budget): bool
    {
        $budget->node();
        if (is_string($value)) {
            // (round 29: the bytes of a string of the file read for each item of a list, CiRegex::bytes())
            CiRegex::bytes(strlen($value));

            return preg_match('~[=!]\~\s*/[^/\\\\]/~', $value) === 1;
        }
        foreach (is_array($value) ? $value : [] as $inner) {
            if (self::singleCharacter($inner, $budget)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<array-key, mixed> $job */
    private static function always(array $job): bool
    {
        return !isset($job['rules']) && !isset($job['only']) && !isset($job['except']);
    }

    /**
     * Whether the rules of a job never add it: `rules:` is empty, or every rule says `when: never`.
     *
     * @param array<array-key, mixed> $job
     */
    private static function never(array $job): bool
    {
        $rules = $job['rules'] ?? null;
        if (!is_array($rules) || !array_is_list($rules)) {
            return false;
        }
        foreach ($rules as $rule) {
            if (!is_array($rule) || ($rule['when'] ?? null) !== 'never') {
                return false;
            }
        }

        return true;
    }

    /**
     * Why the needs of the jobs are refused as a whole: they go round in a cycle.
     *
     * @param array<string, array<array-key, mixed>> $jobs
     */
    private function cycle(array $jobs): ?string
    {
        $state = [];
        // (round 28: the needs of each job, read once: they were read again for each of them)
        $needsOf = array_map(static fn(array $job): array => array_values(array_filter(array_map(self::needName(...), CiWalk::list($job['needs'] ?? null)), static fn(string $n): bool => isset($jobs[$n]))), $jobs);
        foreach (array_keys($jobs) as $start) {
            $stack = [[$start, 0]];
            while ($stack !== []) {
                [$name, $i] = array_pop($stack);
                $this->budget->node();
                $state[$name] ??= 1;
                $needs = $needsOf[$name];
                if ($i < count($needs)) {
                    $stack[] = [$name, $i + 1];
                    $next = $needs[$i];
                    if (($state[$next] ?? 0) === 1) {
                        return 'needs: of the jobs go round in a cycle';
                    }
                    ($state[$next] ?? 0) === 0 && $stack[] = [$next, 0];
                } else {
                    $state[$name] = 2;
                }
            }
        }

        return null;
    }

    /** The job of this pipeline a need names (`''` for a need of another project or pipeline). */
    private static function needName(mixed $need): string
    {
        $map = CiWalk::map($need);

        return is_string($need) ? $need : (isset($map['project']) || isset($map['pipeline']) ? '' : (string) ($map['job'] ?? ''));
    }

    private function name(int|string $key): string
    {
        return CiSchema::path('', $key);
    }
}
