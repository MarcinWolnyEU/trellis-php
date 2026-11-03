<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;

/**
 * The conditions of a CircleCI file: the logic statements of a `when:` / `unless:` (a step, a workflow) and the `filters:` of a workflow job (no upstream
 * file; round 24). Round 23 read a literal `true` or `false` and nothing else: `when: {condition: {equal: [a, b]}}`, a job parameter whose default is
 * `false`, and `filters:` whose `branches: ignore:` is a pattern that matches every name each left a job that never runs credited.
 *
 * A statement is made into a tree of {@see CiConditions} and asked in every world (docs, "Logic statements"): `and`, `or`, `not`, `equal`, `matches`
 * (the whole value: "Provide a full match pattern"), over values that are a boolean, a number, a string, or a reference. A value is falsy when it is
 * `false`, `null`, `0`, the empty string, or a statement without arguments. `<< parameters.x >>` is the value the workflow passes the job, else the default
 * of the parameter (a parameter with neither is required, and nothing is known of it); `<< pipeline.parameters.x >>` is the default the file gives it
 * (a pipeline that is triggered with another value is a value set outside the file); any other `<< pipeline.… >>` is what the pipeline decides. A value is
 * kept with its type (`b:`, `n:`, `s:` in front of its text), because `equal` of a boolean and of the string of the same letters is false. A statement in
 * any other form (an expression in a string, a list, an unknown key) has no tree, and the steps or the workflow that depend on it are not credited.
 */
final class CircleciLogic
{
    /** The texts that are falsy, beside no value at all. */
    private const FALSY = [['lit', null], ['lit', 'b:false'], ['lit', 'n:0'], ['lit', 's:']];
    private const REFERENCE_RE = '~^\s*<<\s*((?:pipeline\.)?parameters\.[\w-]+|pipeline\.[\w.-]+)\s*>>\s*$~';
    /** What makes a string an expression, which is not read. */
    private const EXPRESSION_RE = '~<<|==|!=|>=|<=|\b(?:and|or|not|matches|starts-with)\b~';

    /**
     * Whether a condition can hold (`$wanted`) or can fail (`!$wanted`) in some world; `null` when it is not read.
     *
     * @param array<string, mixed> $parameters the value of each parameter that is known, by its reference (`parameters.x`, `pipeline.parameters.x`)
     */
    public static function can(mixed $condition, array $parameters, bool $wanted): ?bool
    {
        $fixed = [];
        $tree = self::tree($condition, $parameters, $fixed);
        // (the facts of the pipeline the walker knows count in every world, read in the condition or not)
        foreach (array_intersect_key($parameters, ['pipeline.git.tag' => true, 'pipeline.git.branch' => true]) as $name => $value) {
            $fixed += [$name => (string) self::typed($value)[1]];
        }

        return $tree === null ? null : CiConditions::some(false, [[['tree' => $tree], $fixed]], static fn(Closure $holds): bool => $holds(0) === $wanted);
    }

    /**
     * What a job knows of its pipeline from the pipelines it runs in (round 24): one that does not run for tags has no tag, and the branch its filter
     * names when it lets one name through; one that runs for tags only has no branch.
     *
     * @return array<string, string>
     */
    public static function facts(int $kinds, mixed $filters): array
    {
        if (($kinds & self::BRANCHES) === 0) {
            return ['pipeline.git.branch' => ''];
        }
        $only = CiWalk::map(CiWalk::map($filters)['branches'] ?? null)['only'] ?? null;
        $only = is_array($only) && count($only) === 1 ? reset($only) : $only;
        $branch = is_string($only) && preg_match('~^/.*/$~', $only) !== 1 ? ['pipeline.git.branch' => $only] : [];

        return ($kinds & self::TAGS) === 0 ? ['pipeline.git.tag' => ''] + $branch : [];
    }

    /**
     * A condition that holds where a step condition is what is wanted of it and the workflow runs (round 24): the `when:` of the workflow, the negation
     * of its `unless:`, and the condition (or its negation, for an `unless:` step), as one `and`.
     *
     * @param array<array-key, mixed> $workflow the `when:` and the `unless:` of the workflow, when it has them
     */
    public static function joined(mixed $condition, bool $wanted, array $workflow): mixed
    {
        $own = $wanted ? $condition : ['not' => $condition];
        $all = array_key_exists('when', $workflow) ? [$workflow['when']] : [];
        array_key_exists('unless', $workflow) && $all[] = ['not' => $workflow['unless']];

        return $all === [] ? $own : ['and' => [...$all, $own]];
    }

    /** A pipeline for a branch, and one for a tag ({@see self::kinds()}). */
    public const BRANCHES = 1;
    public const TAGS = 2;

    /**
     * The pipelines a job with these `filters:` runs in: for some branch ({@see self::BRANCHES}), for some tag ({@see self::TAGS}) (docs: a pattern
     * "must match the entire string"; "CircleCI does not run workflows for tags unless you explicitly specify tag filters"); `null` when a filter is not
     * read. Round 24: kinds, not one answer, so that a job that runs for tags only and requires a job that does not is seen to wait.
     */
    public static function kinds(mixed $filters): ?int
    {
        if ($filters === null) {
            return self::BRANCHES;
        }
        $filters = CiWalk::map($filters);
        if ($filters === [] || array_diff_key($filters, ['branches' => 1, 'tags' => 1]) !== []) {
            return null;
        }
        $branch = self::named($filters['branches'] ?? []);
        $tag = isset($filters['tags']) ? self::named($filters['tags']) : false;

        return $branch === null || $tag === null ? null : ($branch ? self::BRANCHES : 0) | ($tag ? self::TAGS : 0);
    }

    /** Whether some name passes the `only:` and the `ignore:` of a filter (`[]`: no filter); `null` when the filter is not read. */
    private static function named(mixed $filter): ?bool
    {
        $map = CiWalk::map($filter);
        if (($filter !== [] && $map === []) || array_diff_key($map, ['only' => 1, 'ignore' => 1]) !== []) {
            return null;
        }

        return CiPatterns::someName($map['only'] ?? null, $map['ignore'] ?? [], true);
    }

    /**
     * The tree of a logic statement, or `null` when it is not one that is read.
     *
     * @param array<string, mixed> $parameters
     * @param array<string, string> $fixed the references of the statement whose value is not known, filled in on the way
     * @return array<int, mixed>|null
     */
    private static function tree(mixed $condition, array $parameters, array &$fixed, int $depth = 0): ?array
    {
        if (!is_array($condition)) {
            $value = self::value($condition, $parameters, $fixed);

            return $value === null ? null : ['in', true, $value, self::FALSY];
        }
        $operator = count($condition) === 1 && $depth < 16 ? (string) array_key_first($condition) : '';
        $operand = reset($condition);

        return match ($operator) {
            'and', 'or' => self::all($operator, $operand, $parameters, $fixed, $depth),
            'not' => self::negated(self::tree($operand, $parameters, $fixed, $depth + 1)),
            'equal' => self::equal($operand, $parameters, $fixed),
            'matches' => self::matches(CiWalk::map($operand), $parameters, $fixed),
            default => null,
        };
    }

    /**
     * @param array<int, mixed>|null $tree
     * @return array<int, mixed>|null
     */
    private static function negated(?array $tree): ?array
    {
        return $tree === null ? null : ['not', $tree];
    }

    /**
     * `and:` / `or:` of a list of statements; a list without statements is falsy.
     *
     * @param array<string, mixed> $parameters
     * @param array<string, string> $fixed
     * @return array<int, mixed>|null
     */
    private static function all(string $operator, mixed $list, array $parameters, array &$fixed, int $depth): ?array
    {
        $tree = ['const', $list !== [] && $operator === 'and'];
        foreach (is_array($list) && array_is_list($list) ? $list : [null] as $item) {
            $inner = $item === null ? null : self::tree($item, $parameters, $fixed, $depth + 1);
            if ($inner === null) {
                return null;
            }
            $tree = [$operator, $tree, $inner];
        }

        return $tree;
    }

    /**
     * `equal: [a, b, …]`: every value is the first.
     *
     * @param array<string, mixed> $parameters
     * @param array<string, string> $fixed
     * @return array<int, mixed>|null
     */
    private static function equal(mixed $list, array $parameters, array &$fixed): ?array
    {
        $values = [];
        foreach (is_array($list) && array_is_list($list) ? $list : [[]] as $item) {
            $value = self::value($item, $parameters, $fixed);
            if ($value === null) {
                return null;
            }
            $values[] = $value;
        }
        $tree = ['const', $values !== []];
        foreach (array_slice($values, 1) as $value) {
            $tree = ['and', $tree, ['eq', false, $values[0], $value]];
        }

        return $tree;
    }

    /**
     * `matches: {pattern: …, value: …}`: the pattern matches the whole value, which is a string.
     *
     * @param array<array-key, mixed> $statement
     * @param array<string, mixed> $parameters
     * @param array<string, string> $fixed
     * @return array<int, mixed>|null
     */
    private static function matches(array $statement, array $parameters, array &$fixed): ?array
    {
        $pattern = $statement['pattern'] ?? null;
        $value = self::value($statement['value'] ?? [], $parameters, $fixed);
        if (!is_string($pattern) || $value === null || count($statement) !== 2 || CiPatterns::compile($pattern) === null) {
            return null;
        }
        $whole = (string) CiPatterns::compile('^(?:' . $pattern . ')$');
        $typed = (string) CiPatterns::prefixed($pattern, 's:');
        $samples = CiPatterns::samples('^(?:' . $pattern . ')$', $whole);

        return $samples === null ? null : ['match', false, $value, $typed, array_map(static fn(string $sample): string => 's:' . $sample, $samples)];
    }

    /**
     * A value of a statement as an operand of a tree: a text with its type, or a variable for what the pipeline decides; `null` when it is not read.
     *
     * @param array<string, mixed> $parameters
     * @param array<string, string> $fixed
     * @return array{0: string, 1: mixed}|null
     */
    private static function value(mixed $value, array $parameters, array &$fixed): ?array
    {
        if (is_string($value) && preg_match(self::REFERENCE_RE, $value, $m) === 1) {
            return self::referred($m[1], $parameters, $fixed);
        }

        return (is_string($value) && preg_match(self::EXPRESSION_RE, $value) === 1) || (!is_scalar($value) && $value !== null) ? null : self::typed($value);
    }

    /**
     * The operand a reference stands for: the value of a parameter that is known, a variable for what the pipeline decides, and a variable whose value
     * is not known for a parameter that is not passed and has no default, or is passed something that is not written out.
     *
     * @param array<string, mixed> $parameters
     * @param array<string, string> $fixed
     * @return array{0: string, 1: mixed}
     */
    private static function referred(string $name, array $parameters, array &$fixed): array
    {
        $known = array_key_exists($name, $parameters) && (is_scalar($parameters[$name]) || $parameters[$name] === null);
        if (str_contains($name, 'parameters.') && !$known) {
            $fixed[$name] = CiConditions::OPAQUE;
        }
        // (round 24: a fact of the pipeline the walker knows, `pipeline.git.tag` of a job that does not run for tags, stays a variable with its value,
        // so that the worlds see it beside `pipeline.git.branch`)
        if ($known && str_starts_with($name, 'pipeline.git.')) {
            $fixed[$name] = (string) self::typed($parameters[$name])[1];

            return ['var', $name];
        }

        return $known ? self::typed($parameters[$name]) : ['var', $name];
    }

    /**
     * A scalar as a text with its type in front.
     *
     * @return array{0: string, 1: string|null}
     */
    private static function typed(mixed $value): array
    {
        // (round 29: the bytes of a string of the file read for each item of a list, CiRegex::bytes())
        CiRegex::bytesOf($value);

        return ['lit', match (true) {
            $value === null => null,
            is_bool($value) => $value ? 'b:true' : 'b:false',
            is_int($value), is_float($value) => 'n:' . (float) $value,
            default => 's:' . $value,
        }];
    }
}
