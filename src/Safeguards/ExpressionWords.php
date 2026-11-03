<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;

/**
 * The `${{ … }}` expressions of a GitHub `run` script (no upstream file; round 21). GitHub replaces an expression by its value **before** the shell reads the
 * script, so `C ${{ matrix.flags }}` with `flags: ['|| true']` is `C || true`: the expression is shell syntax, not a word. {@see CreditGrammar} reads a script
 * with an expression in it only when every expression is one of
 *
 * - a context whose value is of a fixed shape (`github.workspace`, `github.sha`, `github.run_id`, `github.repository`, `github.event_name`, `runner.os`, `runner.temp`,
 *   `job.status`, `steps.x.outcome`, `hashFiles('…')`);
 * - a `matrix.x` or an `env.X` whose every value the workflow lists is a scalar with no character the shell reads (`|&;<>()$` backtick, quotes, a blank, a
 *   backslash, `#`).
 *
 * Any other expression (`github.ref_name`, `github.head_ref`, `github.event.…`, `inputs.x`, `secrets.X`, `vars.X`, `format(…)`) can hold anything: the command is given the mode
 * {@see CiCommands::EXPRESSION}, and the script is outside the grammar and credits nothing.
 */
final class ExpressionWords
{
    private const SAFE_RE = '~^(?:github\.(?:workspace|sha|run_id|run_number|run_attempt|repository|repository_owner|event_name|job|action|actor|triggering_actor|server_url|api_url)|runner\.(?:os|arch|temp|tool_cache|name)|job\.status|steps\.[\w-]+\.(?:outcome|conclusion)|strategy\.(?:job-index|job-total)|hashFiles\(\s*(?:\x27[\w.*\x2f-]*\x27\s*,?\s*)+\))$~';
    private const META_RE = '~[\s|&;<>()$`"\'\\\\#]~';

    /**
     * Whether the script holds an expression that may hold shell syntax.
     *
     * @param Closure(string): (list<string>|null) $values the values a `matrix.x` or `env.X` expression can have, or `null` when they are not known
     */
    public static function unsafe(string $script, Closure $values): bool
    {
        if (!str_contains($script, '${{')) {
            return false;
        }
        preg_match_all('~\$\{\{(.*?)\}\}~s', $script, $found);
        foreach ($found[1] as $expression) {
            if (!self::safe(trim($expression), $values)) {
                return true;
            }
        }

        return false;
    }

    /** @param Closure(string): (list<string>|null) $values */
    private static function safe(string $expression, Closure $values): bool
    {
        if (preg_match(self::SAFE_RE, $expression) === 1) {
            return true;
        }
        if (preg_match('~^(?:matrix|env)\.[\w.-]+$~', $expression) !== 1) {
            return false;
        }
        $found = $values($expression);
        if ($found === null || $found === []) {
            return false;
        }
        foreach ($found as $value) {
            // (round 29: the bytes of a string of the file read for each item of a list, CiRegex::bytes())
            CiRegex::bytes(strlen($value));
            if (preg_match(self::META_RE, $value) === 1) {
                return false;
            }
        }

        return true;
    }
}
