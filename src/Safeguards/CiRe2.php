<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;
use Symfony\Component\Yaml\Tag\TaggedValue;

/**
 * Where GitLab and CircleCI compile a pattern of a configuration, and whether one of them is a pattern RE2 does not compile (no upstream file; round
 * 26). Such a pattern makes the whole configuration invalid ({@see Re2Syntax}), and the CI refuses the file ({@see GitlabRefusal}, {@see
 * CircleciRefusal}). Round 25 left the pattern unread and credited the jobs beside it (rollun-lc/rollun-datahandler: an `except:` ref
 * `/^(?!master).+@/` on two jobs, and phpunit and phpcs credited in the others). The places:
 *
 * - GitLab (`lib/gitlab/ci/config/entry/*.rb`, `lib/gitlab/config/entry/validators.rb`, `lib/gitlab/ci/pipeline/expression/lexeme/pattern.rb`): each
 *   `/…/` that GitLab's lexer finds in an expression (outside its strings; `\/` is read as `/`) of `rules: if:` of a job, `workflow: rules: if:`,
 *   `include: rules: if:` and `only:`/`except:` `variables:` ("Invalid expression syntax"); a ref of `only:`/`except:` (or of their `refs:`) written
 *   `/…/` ("should be an array of strings or regular expressions using re2 syntax"); `coverage:` ("must be a regular expression with re2 syntax"). A
 *   job is read after `extends:`, and a `!reference` is followed.
 * - CircleCI (configuration reference: "matches uses RE2/J regular expressions"; its language server's `ValidateRegexes`): the `pattern` of a
 *   `matches:` statement anywhere, and a branch or tag filter (`filters: branches|tags: only|ignore`) written `/…/`.
 */
final class CiRe2
{
    /** A pattern of a GitLab expression (`Lexeme::Pattern::PATTERN`, two characters at least), or another lexeme that may hold a `/`: a string, a run. */
    private const LEXEME_RE = '~\G(?:\s+|"[^"\n]*"|\'[^\'\n]*\'|(?<re>/(?:[^/]|\\\\/)+[^\\\\]/[ismU]*)|[^"\'/\s]+|.)~s';
    /** GitLab's `/pattern/flags` (`UntrustedRegexp::RubySyntax::PATTERN`; Ruby's `^` and `$` are line anchors); the flags go in front as `(?flags)`. */
    private const SLASHED_RE = '~^/(.*)/([ismU]*)$~m';
    /** Round 25's check of a CircleCI `matches:` pattern, kept beside RE2's: it also refuses `\\1` and `\++`, so no file reads wired that it refused. */
    private const ROUND25_RE = '~\(\?<?[=!]|\\\\[1-9]|\\\\k<|[*+?}]\+~';
    /** How many `!reference`s are followed one inside another (GitLab's `MAX_NESTING_LEVELS`). */
    private const MAX_REFERENCES = 10;

    /**
     * The place outside the jobs of a GitLab configuration that has a pattern RE2 does not compile (`workflow: rules:`, `include: rules:`), or `null`.
     *
     * @param array<array-key, mixed> $data
     * @param Closure(TaggedValue): mixed $resolve what a `!reference` names
     */
    public static function gitlabRoot(array $data, Closure $resolve, CiBudget $budget): ?string
    {
        if (self::rules(CiWalk::map($data['workflow'] ?? null)['rules'] ?? null, $resolve, $budget, 0)) {
            return 'workflow: rules:';
        }
        $include = $data['include'] ?? null;
        foreach (is_array($include) && array_is_list($include) ? $include : [$include] as $entry) {
            if (self::rules(CiWalk::map($entry)['rules'] ?? null, $resolve, $budget, 0)) {
                return 'include: rules:';
            }
        }

        return null;
    }

    /**
     * The key of a GitLab job (after `extends:`) with a pattern RE2 does not compile: `rules`, `only`, `except` or `coverage`; `null` when none.
     *
     * @param array<array-key, mixed> $job
     * @param Closure(TaggedValue): mixed $resolve what a `!reference` names
     */
    public static function gitlabJob(array $job, Closure $resolve, CiBudget $budget): ?string
    {
        if (self::rules($job['rules'] ?? null, $resolve, $budget, 0)) {
            return 'rules';
        }
        foreach (['only', 'except'] as $key) {
            if (self::policy($job[$key] ?? null, $resolve, $budget)) {
                return $key;
            }
        }
        $coverage = $job['coverage'] ?? null;

        return is_string($coverage) && preg_match(self::SLASHED_RE, $coverage) === 1 && self::slashedRefused($coverage) ? 'coverage' : null;
    }

    /** Whether a GitLab expression has a pattern RE2 does not compile: each `/…/` GitLab's lexer finds, with `\/` read as `/`. */
    public static function expressionRefused(string $expression): bool
    {
        for ($at = 0, $n = strlen($expression); $at < $n && preg_match(self::LEXEME_RE, $expression, $m, PREG_UNMATCHED_AS_NULL, $at) === 1; $at += strlen((string) $m[0])) {
            if ($m['re'] !== null && self::slashedRefused(str_replace('\/', '/', $m['re']))) {
                return true;
            }
        }

        return false;
    }

    /** Whether a CircleCI configuration has a pattern RE2/J does not compile: a `matches:` pattern anywhere, or a branch or tag filter `/…/`. Every node is charged. */
    public static function circleci(mixed $value, CiBudget $budget): bool
    {
        $budget->node();
        $map = CiWalk::map($value);
        $pattern = CiWalk::map($map['matches'] ?? null)['pattern'] ?? null;
        CiRegex::bytesOf($pattern);
        if (self::javaRefused($pattern, true) || self::filters(CiWalk::map($map['filters'] ?? null))) {
            return true;
        }
        foreach (is_array($value) ? $value : [] as $inner) {
            if (self::circleci($inner, $budget)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a branch or tag filter of CircleCI is written `/…/` with a pattern RE2/J does not compile.
     *
     * @param array<array-key, mixed> $filters
     */
    private static function filters(array $filters): bool
    {
        $entries = [];
        foreach (['branches', 'tags'] as $kind) {
            $filter = CiWalk::map($filters[$kind] ?? null);
            $entries = [...$entries, ...self::entries($filter['only'] ?? null), ...self::entries($filter['ignore'] ?? null)];
        }
        foreach ($entries as $entry) {
            if (is_string($entry) && preg_match('~^/(.*)/$~s', $entry, $m) === 1 && self::javaRefused($m[1], false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The entries of `only:` or `ignore:`: a list, or one.
     *
     * @return list<mixed>
     */
    private static function entries(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [$value];
    }

    /** Whether RE2/J does not compile a CircleCI pattern; a `matches:` pattern (`$matches`) is also refused by round 25's check. */
    private static function javaRefused(mixed $pattern, bool $matches): bool
    {
        return is_string($pattern) && (($matches && preg_match(self::ROUND25_RE, $pattern) === 1) || Re2Syntax::rejects($pattern, true));
    }

    /**
     * Whether a `rules:` value (rules, lists of them, `!reference`s) has an `if:` with a pattern RE2 does not compile. Every node is charged.
     *
     * @param Closure(TaggedValue): mixed $resolve
     */
    private static function rules(mixed $rules, Closure $resolve, CiBudget $budget, int $depth): bool
    {
        $budget->node();
        if ($rules instanceof TaggedValue) {
            return $depth < self::MAX_REFERENCES && self::rules($resolve($rules), $resolve, $budget, $depth + 1);
        }
        if (CiWalk::map($rules) !== []) {
            return self::rule(CiWalk::map($rules), $resolve, $depth);
        }
        foreach (CiWalk::list($rules) as $rule) {
            if (self::rules($rule, $resolve, $budget, $depth)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $rule
     * @param Closure(TaggedValue): mixed $resolve
     */
    private static function rule(array $rule, Closure $resolve, int $depth): bool
    {
        $if = $rule['if'] ?? null;
        $if = $if instanceof TaggedValue && $depth < self::MAX_REFERENCES ? $resolve($if) : $if;
        // (round 29: the bytes of a string of the file read for each item of a list, CiRegex::bytes())
        CiRegex::bytesOf($if);

        return is_string($if) && self::expressionRefused($if);
    }

    /**
     * Whether `only:` or `except:` has a ref `/…/` or a `variables:` expression with a pattern RE2 does not compile.
     *
     * @param Closure(TaggedValue): mixed $resolve
     */
    private static function policy(mixed $policy, Closure $resolve, CiBudget $budget): bool
    {
        $map = CiWalk::map($policy) !== [] ? CiWalk::map($policy) : ['refs' => $policy];
        foreach (self::strings($map['refs'] ?? null, $resolve, $budget) as $ref) {
            if (preg_match(self::SLASHED_RE, $ref) === 1 && self::slashedRefused($ref)) {
                return true;
            }
        }
        foreach (self::strings($map['variables'] ?? null, $resolve, $budget) as $expression) {
            if (self::expressionRefused($expression)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The strings of a value: itself, the items of a list, and what a `!reference` names (GitLab flattens one level).
     *
     * @param Closure(TaggedValue): mixed $resolve
     * @return list<string>
     */
    private static function strings(mixed $value, Closure $resolve, CiBudget $budget): array
    {
        $strings = [];
        foreach (is_array($value) ? $value : [$value] as $item) {
            $budget->node();
            $item = $item instanceof TaggedValue ? $resolve($item) : $item;
            foreach (is_array($item) ? $item : [$item] as $inner) {
                is_string($inner) && $strings[] = $inner;
            }
        }

        return $strings;
    }

    /** Whether GitLab refuses a `/pattern/flags`: it is not one, or RE2 does not compile the pattern with its flags in front. */
    private static function slashedRefused(string $slashed): bool
    {
        if (preg_match(self::SLASHED_RE, $slashed, $m) !== 1) {
            return true;
        }

        return Re2Syntax::rejects(($m[2] !== '' ? "(?{$m[2]})" : '') . $m[1]);
    }
}
