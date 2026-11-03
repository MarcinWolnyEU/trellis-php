<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;
use Symfony\Component\Yaml\Tag\TaggedValue;

/**
 * The variables a CI file sets for its own scripts (no upstream file; round 23): GitLab `variables:` (the file's and a job's), Travis `env:` (`global`, the
 * entries of a matrix, a job's own), CircleCI `environment:` (a job, its executor, its first container, a step) and Jenkins `environment { }` and `withEnv`.
 * Round 22 read them for a GitHub workflow only; everywhere else such a variable counted as the environment's, so `variables: SKIP: "1"` with
 * `if [ -z "$SKIP" ]; then check; fi` read as a guard on the environment, and the check never ran.
 *
 * A variable is kept with the values the file gives it: one for a plain setting, several when the jobs of a matrix have one each, and `null` when the value is
 * not written out (the CI or the shell expands something in it, or it is no scalar). {@see self::names()} gives them to the grammar ({@see GrammarFacts}): a
 * test of such a variable is no test of the environment, and a word with it is read with the file's values. {@see self::constants()} gives the ones with one
 * value to the conditions of the file ({@see CiConditions}). {@see self::modes()} says when one of them changes how the shell itself starts (`SHELLOPTS`,
 * `BASH_ENV`, `PATH`, …: {@see GrammarNames}), which the reading does not follow: such a script is not credited ({@see CiCommands::UNVERIFIED}).
 *
 * @phpstan-type Variables array<string, list<string>|null>
 */
final class CiEnvironment
{
    /** The most variables that are given to the grammar by name; with more, every variable counts as set by the file. */
    private const MAX_NAMES = 64;
    /** The most values of one variable that are kept. */
    private const MAX_VALUES = 8;
    private const PAIR_RE = '~(?:^|\s)(?:export\s+)?([A-Za-z_]\w*)=("[^"]*"|\x27[^\x27]*\x27|[^\s"\x27]*)(?=\s|$)~';

    /**
     * The variables as the grammar takes them: `NAME=value` for each value that is written out (the value as one quoted word of a shell), `NAME` alone for a
     * variable whose value is not; `*` (every variable) past {@see self::MAX_NAMES}. Round 29: each word is built once in `$words`, by name and value, and
     * shared by every command it is given to ({@see CiCollector::names()}): the words of 64 variables of 4 KB were built again, and kept, for each of 500
     * GitLab jobs (a fatal at 128M, F3 of the review of round 28).
     *
     * @param Variables $variables
     * @param array<array-key, array<array-key, string>> $words
     * @return list<string>
     */
    public static function names(array $variables, array &$words = []): array
    {
        if (count($variables) > self::MAX_NAMES) {
            return ['*'];
        }
        $names = [];
        foreach ($variables as $name => $values) {
            foreach ($values ?? [null] as $value) {
                $names[] = $value === null ? (string) $name : ($words[$name][$value] ??= $name . "='" . str_replace("'", "'\\''", $value) . "'");
            }
        }

        return $names;
    }

    /**
     * The variables with one value that is written out.
     *
     * @param Variables $variables
     * @return array<string, string>
     */
    public static function constants(array $variables): array
    {
        $constants = [];
        foreach ($variables as $name => $values) {
            if ($values !== null && count($values) === 1) {
                $constants[(string) $name] = $values[0];
            }
        }

        return $constants;
    }

    /**
     * {@see CiCommands::UNVERIFIED} when a variable the file sets changes how the shell starts or what a runner runs ({@see GrammarNames}).
     *
     * @param array<array-key, mixed> $variables the variables by name, whatever their values
     */
    public static function modes(array $variables): int
    {
        foreach ($variables as $name => $value) {
            if (GrammarNames::prefix((string) $name) || GrammarNames::special((string) $name, '')) {
                return CiCommands::UNVERIFIED;
            }
        }

        return 0;
    }

    /**
     * The values a GitHub workflow is known to give the variables and the expressions of a script, as {@see GrammarFacts::argumentsOf()} takes them
     * (`?NAME=word`, `?{{matrix.x}}=text`): for the arguments of a check, which a value such as `--version` turns into no check at all. Only what the
     * script mentions is given. Round 29: each word is built once in `$words` (and a value is looked at once for an expression in it), shared by every
     * command it is given to ({@see CiCollector::arguments()}): 40 values of 8 KB that 400 steps mention were joined again, and kept, for each step (a
     * fatal at 128M, F4 of the review of round 28).
     *
     * @param array<array-key, mixed> $env the `env:` in force for the script, the nearest level first
     * @param Closure(string): (list<string>|null) $values the values a `matrix.x` or `env.X` expression can have, or `null` when they are not known
     * @param array<array-key, array<array-key, string>> $words
     * @return list<string>
     */
    public static function arguments(string $script, array $env, Closure $values, array &$words = []): array
    {
        if (!str_contains($script, '$')) {
            return [];
        }
        $given = [];
        preg_match_all('~\$\{\{\s*((?:matrix|env)\.[\w.-]+)\s*\}\}~', $script, $found);
        foreach (array_unique($found[1]) as $expression) {
            foreach (array_slice($values($expression) ?? [], 0, self::MAX_VALUES) as $value) {
                $given[] = $words['{' . $expression][$value] ??= '?{{' . $expression . '}}=' . $value;
            }
        }
        // (the names the script mentions, in one pass: a scan of the script for each variable of the file was quadratic)
        preg_match_all('~\$\{?(\w+)~', $script, $mentioned);
        foreach (array_intersect_key($env, array_flip($mentioned[1])) as $name => $value) {
            $word = self::argument((string) $name, self::text($value), $words);
            $word === '' || $given[] = $word;
        }

        return $given;
    }

    /**
     * The word `?NAME='value'` of a variable a script mentions, once for each name and value in `$words`; `''` for a value that is not written out or
     * that holds an expression, which is not given.
     *
     * @param array<array-key, array<array-key, string>> $words
     */
    private static function argument(string $name, ?string $text, array &$words): string
    {
        return $text === null ? '' : $words['?' . $name][$text] ??= str_contains($text, '${{') ? '' : '?' . $name . "='" . str_replace("'", "'\\''", $text) . "'";
    }

    /**
     * The variables of a map of name and value (GitLab `variables:`, CircleCI `environment:`), or of a list of `NAME=value` strings. A GitLab value may be a
     * map with a `value`; `$expands` says the CI replaces a `$NAME` inside a value (GitLab), which is then not written out, and neither is a value with a
     * parameter of the CI in it (`<< parameters.x >>`).
     *
     * @return Variables
     */
    public static function ofMap(mixed $map, bool $expands): array
    {
        $variables = [];
        foreach (CiWalk::list($map) as $entry) {
            self::pairs($entry, $variables);
        }
        foreach (CiWalk::map($map) as $name => $value) {
            $value = is_array($value) && !array_is_list($value) ? ($value['value'] ?? null) : $value;
            $text = self::text($value);
            // (round 29: the bytes of a string of the file read for each item of a list, CiRegex::bytes())
            CiRegex::bytesOf($text);
            $variables[(string) $name] = $text === null || str_contains($text, '<<') || ($expands && str_contains($text, '$')) ? null : [$text];
        }

        return $variables;
    }

    /**
     * The variables of a GitLab `variables:` map as a condition of the file reads them (round 24): the text as it is written. A value that is no scalar,
     * and one with a `$` in it, is {@see CiConditions::OPAQUE}: `rules:if` compares the text of a value without expanding a `$NAME` inside it, the
     * script gets it expanded, and a condition that reads such a variable is not evaluated either way.
     *
     * @return array<string, string>
     */
    public static function raw(mixed $map): array
    {
        $raw = [];
        foreach (CiWalk::map($map) as $name => $value) {
            $text = self::text(is_array($value) && !array_is_list($value) ? ($value['value'] ?? null) : $value);
            CiRegex::bytesOf($text);
            $raw[(string) $name] = $text === null || str_contains($text, '$') ? CiConditions::OPAQUE : $text;
        }

        return $raw;
    }

    /** A scalar as the text a CI exports; `null` for anything else. */
    private static function text(mixed $value): ?string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => null,
        };
    }

    /**
     * The variables of a Travis `env:`: a string of `NAME=value` pairs, a list of such strings (one job of the matrix for each: the values of a name are
     * its alternatives), or a map with `global` and `jobs` / `matrix`. A `secure:` entry names nothing that can be read. The shell expands a value, so one
     * with a `$` or a backtick is not written out.
     *
     * @return Variables
     */
    public static function ofTravis(mixed $env): array
    {
        if ($env instanceof TaggedValue) {
            return [];
        }
        $variables = [];
        $map = CiWalk::map($env);
        $parts = array_intersect_key($map, ['global' => 1, 'jobs' => 1, 'matrix' => 1]);
        foreach ($map === [] ? [$env] : $parts as $part) {
            foreach (is_string($part) ? [$part] : CiWalk::list($part) as $entry) {
                self::pairs($entry, $variables);
            }
        }
        // (a map of names and values, beside or without the parts)
        self::pairs(array_diff_key($map, $parts), $variables);

        return $variables;
    }

    /**
     * The variables of a Travis `env:` as a condition reads them (round 24): the assignments of `env.global` in order, then (with `$jobs`: for the `if:`
     * of the build and of a stage, and for the `env:` of one job) those of the entries of `env.jobs` / `env.matrix`, or of the whole value when it has no
     * such parts. A later assignment of a name wins (Travis exports them in order); a value the shell expands is {@see CiConditions::OPAQUE}.
     *
     * @return array<string, string>
     */
    public static function travisFixed(mixed $env, bool $jobs): array
    {
        $fixed = [];
        foreach (self::travisEntries($env instanceof TaggedValue ? null : $env, $jobs) as $entry) {
            CiRegex::bytesOf($entry);
            preg_match_all(self::PAIR_RE, is_string($entry) ? $entry : '', $found, PREG_SET_ORDER);
            $pairs = array_column($found, 2, 1) + array_map(self::text(...), array_diff_key(CiWalk::map($entry), ['secure' => 1]));
            foreach ($pairs as $name => $value) {
                $text = trim((string) $value, '"\'');
                $fixed[(string) $name] = $value === null || strpbrk($text, '$`') !== false ? CiConditions::OPAQUE : $text;
            }
        }

        return $fixed;
    }

    /**
     * The entries of a Travis `env:` in the order Travis exports them: those of `global`, then (with `$jobs`) of `jobs` and `matrix`, or the whole value
     * when it has no such parts; last, the names and values that stand beside the parts.
     *
     * @return list<mixed>
     */
    private static function travisEntries(mixed $env, bool $jobs): array
    {
        $map = CiWalk::map($env);
        $whole = $jobs ? [$env] : [];
        $parts = $jobs ? ['global', 'jobs', 'matrix'] : ['global'];
        $entries = [];
        foreach ($map === [] ? $whole : array_map(static fn(string $part): mixed => $map[$part] ?? [], $parts) as $part) {
            array_push($entries, ...(is_array($part) && array_is_list($part) ? $part : [$part]));
        }

        return [...$entries, array_diff_key($map, ['global' => 1, 'jobs' => 1, 'matrix' => 1])];
    }

    /**
     * Add the `NAME=value` pairs of one entry of a Travis `env:` (a string, or a map of names and values).
     *
     * @param Variables $variables
     */
    private static function pairs(mixed $entry, array &$variables): void
    {
        if (is_array($entry)) {
            foreach (array_diff_key(CiWalk::map($entry), ['secure' => 1]) as $name => $value) {
                self::add($variables, (string) $name, self::text($value));
            }

            return;
        }
        // (round 29: the bytes of a string of the file read for each item of a list, CiRegex::bytes())
        CiRegex::bytesOf($entry);
        preg_match_all(self::PAIR_RE, is_string($entry) ? $entry : '', $found, PREG_SET_ORDER);
        foreach ($found as $m) {
            self::add($variables, $m[1], trim($m[2], '"\''));
        }
    }

    /**
     * One more value of a variable; a value the shell expands, and a variable with more values than are kept, is not written out.
     *
     * @param Variables $variables
     */
    private static function add(array &$variables, string $name, ?string $value): void
    {
        $known = array_key_exists($name, $variables) ? $variables[$name] : [];
        if ($value === null || strpbrk($value, '$`') !== false || $known === null || count($known) >= self::MAX_VALUES) {
            $variables[$name] = null;
        } elseif (!in_array($value, $known, true)) {
            $variables[$name] = [...$known, $value];
        }
    }

    /**
     * The variables a Jenkinsfile sets anywhere: the assignments of its `environment { }` blocks and the `NAME=value` strings of its `withEnv([…])` steps. A
     * value is written out when it is one quoted string without a `$`; the variables of every block count for every step (a script only loses credit to it).
     *
     * @return Variables
     */
    public static function ofJenkins(string $text): array
    {
        $variables = [];
        // (a block ends at its closing brace: a `${…}` inside a value has braces of its own)
        preg_match_all('~\benvironment\s*\{((?:[^{}]|\{(?:[^{}]|\{[^{}]*\})*\})*)\}~', $text, $blocks);
        foreach ($blocks[1] as $body) {
            preg_match_all('~(?:^|[\n;])\s*([A-Za-z_]\w*)\s*=\s*([^\n;]*)~', $body, $found, PREG_SET_ORDER);
            foreach ($found as $m) {
                self::add($variables, $m[1], preg_match('~^(["\x27])([^"\x27$\\\\]*)\1\s*$~', $m[2], $q) === 1 ? $q[2] : null);
            }
        }
        preg_match_all('~\bwithEnv\s*\(\s*(\[[^\]]*\])?~', $text, $lists, PREG_SET_ORDER);
        foreach ($lists as $call) {
            $list = substr($call[1] ?? '', 1, -1);
            preg_match_all('~(["\x27])([A-Za-z_]\w*)=([^"\x27]*)\1~', $list, $found, PREG_SET_ORDER);
            foreach ($found as $m) {
                self::add($variables, $m[2], $m[3]);
            }
            // (an argument that is no list of strings alone may set any name)
            // (round 29: the same pattern without backtracking first, which matches the same texts: on a text it does not match, the pattern backtracked
            // for about 3 ms, for each call)
            isset($call[1]) && preg_match('~^\s*+(?:(["\x27])[A-Za-z_]\w*+=[^"\x27]*+\1\s*+,?+\s*+)*+$~', $list) === 1
                && preg_match('~^\s*(?:(["\x27])[A-Za-z_]\w*=[^"\x27]*\1\s*,?\s*)*$~', $list) === 1 || $variables['*'] = null;
        }

        return $variables;
    }
}
