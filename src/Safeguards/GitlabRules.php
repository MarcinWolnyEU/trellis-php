<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;

/**
 * Whether the `rules:`, `only:` and `except:` of a GitLab job, with the `rules:` of `workflow:`, add the job to some pipeline as a job that runs by itself
 * and whose failure fails the pipeline (no upstream file; the reading of rounds 13 to 19 moved out of {@see GitlabWalker}, the conditions evaluated in
 * round 23, over the worlds of {@see CiConditions} since round 24).
 *
 * `rules:` are read the way GitLab reads them: in order, the first rule that matches decides, and a rule matches when its `if:` holds and its `changes:`
 * and `exists:` do (those two depend on the commit and the tree: they can go either way in any world). Round 23 asked each rule on its own whether its
 * `if:` can be true; two rules, or a rule and the `workflow:`, that exclude each other (`- if: $A` with `when: never`, then `- if: $A`) were each
 * possible. The whole decision is now taken in one world at a time ({@see CiConditions::some()}): the `workflow:` rules create a pipeline there, with the
 * variables the rule that matched sets, and then the job's own rules add it, or its `only:` and `except:` do. A rule adds the job as one that gates only
 * with a `when` that starts by itself ({@see self::AUTOMATIC}), no `allow_failure` but `false`, and no key that is not read ({@see self::RULE_KEYS}).
 *
 * @phpstan-type Scope array{cells: list<array<string, string|null>>, own?: array<string, string|null>, top: array<string, string|null>, workflow: list<array<array-key, mixed>>|null}
 */
final class GitlabRules
{
    /** The `when` values that start a job by itself (`delayed` starts it after a while). */
    public const AUTOMATIC = ['on_success', 'always', 'delayed'];
    /** The keys of a rule that are read; a rule with any other key is not shown to add the job. `needs:` in a rule replaces what the job waits for. */
    private const RULE_KEYS = ['if' => 1, 'changes' => 1, 'exists' => 1, 'when' => 1, 'allow_failure' => 1, 'variables' => 1, 'start_in' => 1, 'interruptible' => 1];
    /** The keys of a rule of `workflow:` (docs: `start_in`, `allow_failure` and `needs` "are not supported in `workflow:rules`, but do not cause a syntax violation"). */
    private const WORKFLOW_RULE_KEYS = ['if' => 1, 'changes' => 1, 'exists' => 1, 'when' => 1, 'variables' => 1, 'auto_cancel' => 1, 'start_in' => 1, 'allow_failure' => 1, 'needs' => 1];
    /** The words of `only:` and `except:` that name a kind of pipeline, not a branch. */
    private const KINDS = 'api branches chat external external_pull_requests merge_requests pipelines pushes schedules tags triggers web';
    private const UNREAD = 'a condition (rules: if, only: variables, workflow: rules) is in a form that is not evaluated, or reads a variable whose value is not written out';

    /**
     * Why a job may fail without failing the pipeline: a rule with an `allow_failure` that is not `false` (round 19; any such rule counts, whichever
     * rule matches).
     *
     * @param list<array<array-key, mixed>> $rules
     */
    public static function allowFailure(array $rules): ?string
    {
        foreach ($rules as $rule) {
            if (!CiWalk::isFalse($rule['allow_failure'] ?? false)) {
                return 'rules: allow_failure';
            }
        }

        return null;
    }

    /**
     * Why `workflow: rules:` never create a pipeline, or `null` when they can.
     *
     * @param list<array<array-key, mixed>> $rules
     * @param array<string, string|null> $top the variables of the file, as its `workflow:` reads them
     */
    public static function noPipeline(array $rules, array $top): ?string
    {
        $can = CiConditions::some(false, self::conditions($rules, $top), static fn(Closure $holds): bool => self::creates($rules, $holds));

        return $can === null ? 'workflow: rules: ' . self::UNREAD : ($can ? null : 'workflow:rules never creates the pipeline');
    }

    /**
     * Why no pipeline has the job as one that starts by itself, or `null` when one can.
     *
     * @param array<array-key, mixed> $job the configuration of the job
     * @param list<array<array-key, mixed>>|null $rules its `rules:`, resolved; `null` when it has none
     * @param Scope $scope the variables that have a value in its conditions (each instance of its matrix over `own`, the job's) and in those of `workflow:`, and the
     *        rules of `workflow:`
     */
    public static function never(array $job, ?array $rules, array $scope): ?string
    {
        $static = $rules === null ? self::refsNever($job) : ($rules === [] ? 'rules: is empty, so the job never runs' : null);
        if ($static !== null) {
            return $static;
        }
        $clauses = [self::clause($job, 'only')['variables'], self::clause($job, 'except')['variables']];
        $unread = false;
        foreach ($scope['cells'] as $cell) {
            $can = self::added($rules, $clauses, $cell + ($scope['own'] ?? []), $scope);
            if ($can === true) {
                return null;
            }
            $unread = $unread || $can === null;
        }

        return $unread ? self::UNREAD : 'no pipeline the file allows adds the job by itself: its rules:, only:, except: and the workflow: rules exclude it with the variables the file sets';
    }

    /**
     * Whether some world has a pipeline with the job in it, for one instance of the job.
     *
     * @param list<array<array-key, mixed>>|null $rules
     * @param array{0: list<mixed>, 1: list<mixed>} $clauses the conditions of `only: variables:` and of `except: variables:`
     * @param array<string, string|null> $fixed
     * @param Scope $scope
     */
    private static function added(?array $rules, array $clauses, array $fixed, array $scope): ?bool
    {
        $workflow = $scope['workflow'];
        $own = $rules ?? array_map(static fn(mixed $condition): array => ['if' => $condition], [...$clauses[0], ...$clauses[1]]);
        $base = count($workflow ?? []);

        return CiConditions::some(false, [...self::conditions($workflow ?? [], $scope['top']), ...self::conditions($own, $fixed)], static function (Closure $holds) use ($workflow, $rules, $clauses, $base): bool {
            $at = static fn(int $i): bool => $holds($base + $i);

            return ($workflow === null || self::creates($workflow, $holds)) && ($rules === null ? self::refsAdd($clauses, $at) : self::firstMatch($rules, $at));
        });
    }

    /**
     * The `if:` of each rule with the variables it is read with (a rule without one holds).
     *
     * @param list<array<array-key, mixed>> $rules
     * @param array<string, string|null> $fixed
     * @return list<array{0: mixed, 1: array<string, string|null>}>
     */
    private static function conditions(array $rules, array $fixed): array
    {
        // (one array for every rule: a copy for each of thousands of rules over thousands of variables went past 128M, round 24; round 28: the rules of
        // `workflow:` are listed again for each instance of each job, charged to the work meter)
        CiRegex::work(count($rules));
        CiRegex::copies(count($fixed));
        $all = $fixed + CiConditions::GITLAB_CONSTANTS;

        return array_map(static fn(array $rule): array => [$rule['if'] ?? null, $all], $rules);
    }

    /**
     * Whether the `workflow:` rules can create a pipeline in a world: the first rule that matches there does not say `when: never` (docs: `when` "can
     * only be `always` or `never`"). A rule with `changes:` or `exists:` whose `if:` holds may match or not, as in {@see self::firstMatch()}. The
     * variables such a rule sets rank below those of a job and above those of the file: in the conditions of a job they have a value that is not known
     * ({@see GitlabWalker::scope()}).
     *
     * @param list<array<array-key, mixed>> $rules
     * @param Closure(int): bool $holds
     */
    private static function creates(array $rules, Closure $holds): bool
    {
        foreach ($rules as $i => $rule) {
            if (!$holds($i)) {
                continue;
            }
            $creates = ($rule['when'] ?? 'always') === 'always' && array_diff_key($rule, self::WORKFLOW_RULE_KEYS) === [];
            if ($creates || (!isset($rule['changes']) && !isset($rule['exists']))) {
                return $creates;
            }
        }

        return false;
    }

    /**
     * Whether the first rule that matches can be one that adds the job by itself as a job that gates. A rule with `changes:` or `exists:` whose `if:`
     * holds may match or not: when it would add the job it is taken to match, and when it would not, the reading goes on to the rules after it.
     *
     * @param list<array<array-key, mixed>> $rules
     * @param Closure(int): bool $holds whether the `if:` of the rule at an index holds
     */
    private static function firstMatch(array $rules, Closure $holds): bool
    {
        foreach ($rules as $i => $rule) {
            if (!$holds($i)) {
                continue;
            }
            $adds = in_array($rule['when'] ?? 'on_success', self::AUTOMATIC, true) && CiWalk::isFalse($rule['allow_failure'] ?? false) && array_diff_key($rule, self::RULE_KEYS) === [];
            if ($adds || (!isset($rule['changes']) && !isset($rule['exists']))) {
                return $adds;
            }
        }

        return false;
    }

    /**
     * Whether `only: variables:` and `except: variables:` add the job in a world: one of the first holds (or there is none), and none of the second.
     *
     * @param array{0: list<mixed>, 1: list<mixed>} $clauses
     * @param Closure(int): bool $holds whether the condition at an index holds (those of `only:` first)
     */
    private static function refsAdd(array $clauses, Closure $holds): bool
    {
        $only = count($clauses[0]);
        $some = $only === 0;
        for ($i = 0; $i < $only; $i++) {
            $some = $some || $holds($i);
        }
        for ($i = 0, $n = count($clauses[1]); $i < $n; $i++) {
            $some = $some && !$holds($only + $i);
        }

        return $some;
    }

    /**
     * Why the refs of `only:` and `except:` never add a job: an empty `only:`, or an `except:` that names every kind of ref the `only:` lets through.
     *
     * @param array<array-key, mixed> $job
     */
    private static function refsNever(array $job): ?string
    {
        $only = self::clause($job, 'only')['refs'];
        if ($only === []) {
            return 'only: is empty, so the job never runs';
        }
        // (round 25: a name git does not allow for a ref, `$NOPE !~ /^.*$/` among them, is the name of no branch and no tag)
        if ($only !== null && array_filter($only, self::someRef(...)) === []) {
            return 'only: names no ref there can be, so the job never runs';
        }

        return self::exceptsAll($only ?? ['branches', 'tags'], self::clause($job, 'except')['refs'] ?? []) ? 'except: names every kind of ref that only: lets through' : null;
    }

    /**
     * Whether an entry of `only:` can let a ref through: a kind of pipeline, a pattern, or a name git allows for a ref (`git check-ref-format`: no
     * space, control character, `~ ^ : ? * [ \`, `..`, `@{`, `//`, no `/` or `.` at an end, no part that starts with `.` or ends with `.lock`).
     */
    private static function someRef(mixed $ref): bool
    {
        // (round 29: the bytes of a string of the file read for each item of a list, CiRegex::bytes())
        CiRegex::bytesOf($ref);
        $name = is_string($ref) ? (string) preg_replace('~@[\w./-]+$~', '', $ref) : '';

        return is_string($ref) && (str_starts_with($ref, '/') || preg_match('#[\x00-\x20\x7f~^:?*\[\\\\]|\.\.|@\{|//|^/|/$|\.$|\.lock(?:/|$)|(?:^|/)\.|^$#', $name) !== 1);
    }

    /**
     * Whether every ref `only:` lets through is a kind of pipeline (`branches`, `tags`, …) that `except:` names as well.
     *
     * @param list<mixed> $let
     * @param list<mixed> $except
     */
    private static function exceptsAll(array $let, array $except): bool
    {
        $kinds = explode(' ', self::KINDS);
        foreach ($let as $ref) {
            if (!is_string($ref) || !in_array($ref, $kinds, true) || !in_array($ref, $except, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The `only:` or the `except:` of a job as its refs and its variables: a list is the refs; a map has `refs` and `variables`. The refs are `null` when the
     * job names none.
     *
     * @param array<array-key, mixed> $job
     * @return array{refs: list<mixed>|null, variables: list<mixed>}
     */
    private static function clause(array $job, string $key): array
    {
        $value = $job[$key] ?? null;
        if (is_array($value) && array_is_list($value)) {
            return ['refs' => $value, 'variables' => []];
        }
        $map = CiWalk::map($value);
        $list = static fn(string $part): ?array => array_key_exists($part, $map) ? (is_string($map[$part]) ? [$map[$part]] : CiWalk::list($map[$part])) : null;

        return ['refs' => is_string($value) ? [$value] : $list('refs'), 'variables' => $list('variables') ?? []];
    }
}
