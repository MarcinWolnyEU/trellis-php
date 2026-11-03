<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Symfony\Component\Yaml\Tag\TaggedValue;

/**
 * What the keys of a GitLab job say beside its scripts and its rules, for {@see GitlabWalker} (no upstream file; round 24): the keys that are not read,
 * `extends:` as GitLab merges it, the instances of `parallel: matrix:`, and the variables of the file a job takes (`inherit: variables:`).
 */
final class GitlabJobs
{
    /** The most keys and indexes a `!reference` path may follow. */
    public const MAX_PATH = 8;
    /** The key of a job that `extends:` a job the file does not have, or one that extends itself. */
    public const UNRESOLVED = "\0unresolved";
    /** The keys of a job in which a YAML tag is resolved by the walker ({@see GitlabWalker::rules()}, `collect()`); in any other key a tag is not read. */
    private const RESOLVED = ['script' => 1, 'before_script' => 1, 'after_script' => 1, 'rules' => 1];
    /** GitLab's scanner templates: `Security/…` is an include of `Jobs/…` and nothing else. */
    private const TEMPLATE_RE = '~^(?:(?:Security|Jobs)/(?:SAST|Dependency-Scanning|Container-Scanning|Secret-Detection|SAST-IaC)|(?:Jobs/)?Code-Quality)\.gitlab-ci\.yml$~';
    /** A name a job of a scanner template may have (`sast`, `semgrep-sast`, `dependency_scanning`, `.ds-analyzer`, `.semgrep-exist-rules`, …): a job of the file with such a name is merged with it. */
    public const TEMPLATE_JOB_RE = '~sast|scanning|secret|code_quality|cyclonedx|gemnasium|analyzer|deprecated|rules?$~i';
    /** A reference to a variable a scanner template sets. */
    private const TEMPLATE_VARIABLE_RE = '~\$\{?(?:SECURE_ANALYZERS_|SAST_|DEFAULT_SAST_|SCAN_KUBERNETES_|GITLAB_ADVANCED_SAST_|DS_|CS_|SECRET_DETECTION_|SECRETS_ANALYZER_|CODE_QUALITY_)~';
    /** The most instances of a `parallel: matrix:` that are read. */
    private const MAX_CELLS = 64;
    /** The most variables of an entry of a `parallel: matrix:` that are read (round 27); an entry with more is not read. */
    private const MAX_KEYS = 64;

    /**
     * Whether every entry of `include:` is one of GitLab's own scanner templates, and nothing in the file reads a variable they set. Their source
     * (gitlab.com/gitlab-org/gitlab, `lib/gitlab/ci/templates/`, read 2026-11-14) adds jobs of their own ({@see self::TEMPLATE_JOB_RE}) and
     * variables of their own ({@see self::TEMPLATE_VARIABLE_RE}), and no `default:`, `workflow:`, `stages:`, `image:` or `before_script:`: a job of
     * this file with another name is what it is without them.
     *
     * @param array<array-key, mixed> $data the file
     */
    public static function onlyTemplates(array $data, CiBudget $budget): bool
    {
        $include = $data['include'] ?? null;
        foreach (is_array($include) && array_is_list($include) ? $include : [$include] as $entry) {
            $template = CiWalk::map($entry)['template'] ?? null;
            if (!is_string($template) || preg_match(self::TEMPLATE_RE, $template) !== 1 || array_diff_key(CiWalk::map($entry), ['template' => 1, 'rules' => 1]) !== []) {
                return false;
            }
        }

        return !self::mentions($data, $budget);
    }

    /** Whether a text anywhere in a value reads a variable of the scanner templates. Every node is charged. */
    private static function mentions(mixed $value, CiBudget $budget): bool
    {
        $budget->node();
        if (is_string($value)) {
            return preg_match(self::TEMPLATE_VARIABLE_RE, $value) === 1;
        }
        foreach (is_array($value) ? $value : [] as $inner) {
            if (self::mentions($inner, $budget)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Why a job is not read: it extends a job the file does not have, or a tag (`!reference`) stands in a key where it is not resolved. (Round 25: a key
     * no GitLab job has refuses the whole file, {@see GitlabRefusal}.)
     *
     * @param array<array-key, mixed> $job the job after `extends:`
     */
    public static function unread(array $job, CiBudget $budget): ?string
    {
        if (isset($job[self::UNRESOLVED])) {
            return 'extends: names a job that is not in this file, or the job itself';
        }
        foreach (array_diff_key($job, self::RESOLVED) as $name => $value) {
            if (CiKeys::tagged($value, $budget)) {
                return "{$name}: holds a YAML tag that is not resolved";
            }
        }

        return self::triggered($job);
    }

    /**
     * Why a job runs no script (round 24): it is a trigger job (docs, `trigger`: "Jobs with trigger can only use a limited set of GitLab CI/CD
     * configuration keywords", and `script` is none of them).
     *
     * @param array<array-key, mixed> $job
     */
    private static function triggered(array $job): ?string
    {
        return isset($job['trigger']) ? 'trigger: makes the job a trigger job, which runs no script' : null;
    }

    /**
     * Why a job may fail without failing the pipeline: an `allow_failure` that is not `false` (round 24: `exit_codes:` of any value too, since neither the
     * tool's exit code nor the script's is known).
     *
     * @param array<array-key, mixed> $job
     */
    public static function allowed(array $job): ?string
    {
        return CiWalk::isFalse($job['allow_failure'] ?? false) ? null : 'allow_failure: lets the job fail (true, or exit_codes: with a code the check may leave with)';
    }

    /**
     * The value of a key of `default:`, else of the same key at the top of the file (the older spelling of a default), else `null`.
     *
     * @param array<array-key, mixed> $data the file
     */
    public static function defaulted(array $data, string $key): mixed
    {
        return CiWalk::map($data['default'] ?? null)[$key] ?? $data[$key] ?? null;
    }

    /**
     * The variables the conditions of a job read ({@see self::conditionNames()} of its `rules:`, `only:` and `except:`), then those the rules of
     * `workflow:` read (`$workflow`, worked out once for the file: round 29), as the encoding of the four together read them: none when one fails.
     *
     * @param array<array-key, mixed> $job
     * @param array<string, null>|null $workflow
     * @return array<string, null>
     */
    public static function namesOfJob(array $job, ?array $workflow): array
    {
        $own = self::conditionNames([$job['rules'] ?? null, $job['only'] ?? null, $job['except'] ?? null]);

        return $own === null || $workflow === null ? [] : $own + $workflow;
    }

    /**
     * The variables the conditions of a job read (`$NAME`, `${NAME}` in its rules, its `only:`/`except:` and the rules of `workflow:`), as names whose
     * value the script cannot be read with, in the order the encoding of the list writes them; `null` when the encoding fails (it then gave none).
     * Round 29: the strings of the encoding, each once ({@see CiWalk::texts()}), not the encoding (an alias of 100 KB in 2,000 entries of `only:` was a
     * fatal at 128M), and the rules of `workflow:` are read once for the file, not with each job ({@see GitlabWalker}).
     *
     * @return array<string, null>|null
     */
    public static function conditionNames(mixed $conditions): ?array
    {
        // (each node of the conditions charged to the work meter: the pass is made for each job)
        $texts = CiWalk::texts($conditions, null);
        if ($texts === null) {
            return null;
        }
        $names = [];
        foreach ($texts as $text) {
            preg_match_all('~\$\{?([A-Za-z_]\w*)~', $text, $found);
            $names += array_fill_keys($found[1], null);
        }

        return $names;
    }

    /**
     * A value of a job over the value of the job it extends, as GitLab merges them: two maps are merged key by key, and anything else is replaced
     * (docs, `extends`: "performs a reverse deep merge based on the keys … does not merge arrays").
     */
    public static function merged(mixed $base, mixed $over, int $depth = 0): mixed
    {
        if ($depth > 8 || CiWalk::map($base) === [] || CiWalk::map($over) === []) {
            return $over;
        }
        foreach ($over as $key => $value) {
            $base[$key] = array_key_exists($key, $base) ? self::merged($base[$key], $value, $depth + 1) : $value;
        }

        return $base;
    }

    /**
     * A value with every `!reference [key, …]` in it replaced by what the path names in the file (round 24, for `parallel: matrix:`, where a project
     * keeps the list of its versions in a hidden key: `_TARGET_PHP: !reference [.php_versions]`). A reference that names nothing, or stands more
     * than a few references deep, stays as it is, and the key that holds it is not read. Every node is charged.
     *
     * @param array<array-key, mixed> $root the file
     */
    public static function dereferenced(mixed $value, array $root, CiBudget $budget, int $depth = 0): mixed
    {
        $budget->node();
        if (is_array($value)) {
            return array_map(static fn(mixed $inner): mixed => self::dereferenced($inner, $root, $budget, $depth), $value);
        }
        $named = $value instanceof TaggedValue && $value->getTag() === 'reference' && $depth < 4 ? self::named(CiWalk::list($value->getValue()), $root) : null;

        return $named === null ? $value : self::dereferenced($named, $root, $budget, $depth + 1);
    }

    /**
     * What a path of keys and indexes names in the file; `null` for an empty path and for one that names nothing.
     *
     * @param list<mixed> $path
     * @param array<array-key, mixed> $root
     */
    private static function named(array $path, array $root): mixed
    {
        $named = $path === [] ? null : $root;
        foreach ($path as $step) {
            $named = is_array($named) && (is_string($step) || is_int($step)) ? ($named[$step] ?? null) : null;
        }

        return $named;
    }

    /**
     * The keys of a job over the keys it inherits ({@see self::merged()}); a job that sets none keeps what it inherits.
     *
     * @param array<array-key, mixed> $base
     * @param array<array-key, mixed> $over
     * @return array<array-key, mixed>
     */
    public static function over(array $base, array $over): array
    {
        return $over === [] ? $base : (array) self::merged($base, $over);
    }

    /**
     * The variables each instance of a job has from `parallel: matrix:` (docs: "Use matrix variables in rules": the rules are evaluated for every
     * instance): one map for a job without a matrix; `null` when the matrix is not a list of maps of scalars, or has more instances or an entry more
     * variables than are read.
     *
     * @return list<array<string, string>>|null
     */
    public static function cells(mixed $parallel, CiBudget $budget): ?array
    {
        $matrix = CiWalk::map($parallel)['matrix'] ?? null;
        if ($matrix === null) {
            return [[]];
        }
        $cells = [];
        foreach (CiWalk::list($matrix) as $entry) {
            $product = self::product(CiWalk::map($entry), $budget);
            if ($product === null || count($cells) + count($product) > self::MAX_CELLS) {
                return null;
            }
            array_push($cells, ...$product);
        }

        return $cells === [] ? null : $cells;
    }

    /**
     * Every combination of the values of one entry of a matrix.
     *
     * @param array<array-key, mixed> $entry name => a value, or a list of values
     * @return list<array<string, string>>|null
     */
    private static function product(array $entry, CiBudget $budget): ?array
    {
        // (round 27: the variables an instance holds are counted before an instance is built, each value charged as it was: each variable made every
        // instance wider, and the copies were quadratic, 43 s for an entry of 12,000 variables of one value beside 64 instances)
        if (count($entry) > self::MAX_KEYS) {
            $budget->node(array_sum(array_map(static fn(mixed $values): int => is_array($values) ? count($values) : 1, $entry)));

            return null;
        }
        $cells = $entry === [] ? [] : [[]];
        foreach ($entry as $name => $values) {
            $next = [];
            foreach (is_array($values) ? $values : [$values] as $value) {
                $budget->node();
                $text = self::written($value);
                if ($text === null || count($next) > self::MAX_CELLS) {
                    return null;
                }
                foreach ($cells as $cell) {
                    $next[] = $cell + [(string) $name => $text];
                }
            }
            $cells = $next;
        }

        return $cells === [] ? null : $cells;
    }

    /** A value of a matrix as the text a condition reads; `null` when it is no scalar, or holds a `$` (which the CI may expand). */
    private static function written(mixed $value): ?string
    {
        $text = is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? (string) $value : '$');
        // (round 29: the bytes of a string of the file read for each item of a list, CiRegex::bytes())
        CiRegex::bytes(strlen($text));

        return str_contains($text, '$') ? null : $text;
    }

    /**
     * The variables of the file that a job takes (docs, `inherit:variables`: `true` and no key at all take every one, `false` none, a list the ones it
     * names); with any other value, every variable of the file is one whose value is not known in the job.
     *
     * @param array<string, string> $top the variables of the file, as a condition reads them ({@see CiEnvironment::raw()})
     * @return array<string, string>
     */
    public static function inherited(array $top, mixed $inherit): array
    {
        $variables = CiWalk::map($inherit)['variables'] ?? true;
        if (is_bool($variables)) {
            return $variables ? $top : [];
        }
        $names = array_filter(CiWalk::list($variables), is_string(...));

        return $names === [] || count($names) !== count(CiWalk::list($variables)) ? array_fill_keys(array_keys($top), CiConditions::OPAQUE) : array_intersect_key($top, array_flip($names));
    }

    /**
     * What a `!reference` named, as a `rules:` value: a list (or another reference) as it is, a single rule when the path ends in an
     * index, `null` for anything else (a map of keys is not a rule).
     *
     * @param list<mixed> $path
     */
    public static function asRules(mixed $value, array $path): mixed
    {
        if (is_array($value) && !array_is_list($value) && is_int(end($path))) {
            return [$value];
        }

        return $value instanceof TaggedValue || (is_array($value) && array_is_list($value)) ? $value : null;
    }

    /**
     * The key that marks a `!reference` being resolved (a cycle ends it), or `null` when the list is not a job and at least one key, at most
     * {@see self::MAX_PATH} steps. Round 29: the bytes of the path are charged to the work meter before the key is built (a reference is read for each
     * job that takes it), and a path with a step that is no key or index, which names nothing ({@see GitlabWalker}), is not encoded (a step can be an
     * alias of a long map, written out in full for each).
     *
     * @param list<mixed> $path
     */
    public static function referenceMarker(array $path): ?string
    {
        if (!is_string($path[0] ?? null) || count($path) < 2 || count($path) > self::MAX_PATH) {
            return null;
        }
        $steps = array_slice($path, 1);
        $named = array_filter($steps, static fn(mixed $step): bool => is_string($step) || is_int($step));
        CiRegex::bytes(strlen($path[0]) + array_sum(array_map(static fn(int|string $step): int => strlen((string) $step), $named)));

        return "ref\0" . $path[0] . "\0" . (count($named) === count($steps) ? json_encode($steps) : '?');
    }
}
