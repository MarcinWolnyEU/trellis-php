<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * What a word of a script says once the shell has read it (no upstream file; round 22). The lists of round 21 compared the text of a word with the text of a
 * path, and every spelling the shell reads as the same path went by them: `b''uild`, `bu\ild`, `"$PWD/build"`, `vendor//bin/phpstan`, `./build/`. A word is
 * read here the way the shell reads it, or it is not read at all:
 *
 * - {@see self::literal()} removes the quotes and the backslashes (`'…'`, `"…"`, `\x`, and the pieces of a word put side by side) and gives the text the command
 *   gets. A word the script itself expands (`$x`, a variable it assigns, `$(…)`, a backtick, `${X:-word}`, `$1`, `$_`, a brace list `{a,b}`, a bracket of a glob)
 *   has no such text: the answer is `null`, and the caller must take the word for anything. Three expansions are read: the directory the script is in (`$PWD`,
 *   and the variables in which a CI gives the checkout: `$GITHUB_WORKSPACE`, `$CI_PROJECT_DIR`, `$TRAVIS_BUILD_DIR`, …) in front of a word is `.`; a `~` in front
 *   and a variable of the environment (an upper-case name the script never sets: `"$HOME/.cache"`, `--password="$DB_PASSWORD"`), when the facts of the script
 *   are given, are kept as the byte {@see self::ELSEWHERE}: a place or a value the environment decides, which is no path of the checkout that the script could
 *   name. The `*` and `?` of a glob that are not quoted are kept as the bytes {@see self::STAR} and {@see self::ANY}, for {@see self::pattern()};
 * - {@see self::path()} gives a path one form: no `./`, no doubled or trailing slash, and a `..` taken with the directory before it.
 */
final class GrammarWords
{
    /** An unquoted `*` of a word. */
    public const STAR = "\x01";
    /** An unquoted `?` of a word. */
    public const ANY = "\x02";
    /** What the environment decides: the value of one of its variables, the home directory. */
    public const ELSEWHERE = "\x03";
    /** The bytes that start an expansion the reading does not follow: a backtick, a bracket of a glob, a brace list. */
    private const EXPANDED = ['`' => 1, '[' => 1, '{' => 1];
    private const GLOBS = ['*' => self::STAR, '?' => self::ANY];
    /** The variables that hold the directory the script starts in: the shell's, and the checkout of each CI. */
    private const HERE_RE = '~^("?)\$(?:(?:PWD|GITHUB_WORKSPACE|CI_PROJECT_DIR|TRAVIS_BUILD_DIR|WORKSPACE|CIRCLE_WORKING_DIRECTORY|BITBUCKET_CLONE_DIR|BUILD_SOURCESDIRECTORY)\b|\{(?:PWD|GITHUB_WORKSPACE|CI_PROJECT_DIR|TRAVIS_BUILD_DIR|WORKSPACE|CIRCLE_WORKING_DIRECTORY|BITBUCKET_CLONE_DIR|BUILD_SOURCESDIRECTORY)\}|\{\{\s*github\.workspace\s*\}\})(?=["/]|$)~';
    /** The variables the shell itself sets as the script runs: none of them is the environment's. */
    private const SHELL_SET_RE = '~^(?:_|OLDPWD|PWD|RANDOM|SRANDOM|SECONDS|LINENO|REPLY|OPTARG|OPTIND|IFS|PIPESTATUS|FUNCNAME|BASH\w*|SHLVL|PPID|UID|EUID|GROUPS|HISTCMD|COLUMNS|LINES)$~';

    /** The most texts one word is read as when it holds variables the script sets ({@see self::literals()}). */
    private const MAX_LITERALS = 16;

    /**
     * The texts a word can be when the variables in it that the script sets are replaced by the values the script gives them ({@see GrammarFacts::valuesOf()}: one
     * level, each value a word that is read itself); the one text of {@see self::literal()} when it has none. `null` when a part of the word is not followed.
     *
     * @return list<string>|null
     */
    public static function literals(string $word, GrammarFacts $facts): ?array
    {
        $literal = self::literal($word, $facts);
        if ($literal !== null) {
            return [$literal];
        }
        $texts = [];
        foreach (self::bindings($word, $facts) as $binding) {
            $text = self::literal($word, $facts, $binding);
            if ($text === null) {
                return null;
            }
            $texts[] = $text;
        }

        return $texts === [] ? null : $texts;
    }

    /**
     * The texts the variables of a word that the script sets can have together: one map of name and text for each combination, none when there are more than
     * are read. A variable whose values are not followed is left out, and the word is then not read.
     *
     * @return list<array<string, string>>
     */
    private static function bindings(string $word, GrammarFacts $facts): array
    {
        preg_match_all('~\$(?:([A-Za-z_]\w*)\b|\{([A-Za-z_]\w*)\})~', $word, $found, PREG_SET_ORDER);
        $bindings = [[]];
        foreach (array_unique(array_map(static fn(array $m): string => $m[2] ?? $m[1] ?? '', $found)) as $name) {
            $next = [];
            foreach (self::textsOf($name, $facts) as $value) {
                foreach ($bindings as $binding) {
                    $next[] = $binding + [$name => $value];
                }
            }
            if (count($next) > self::MAX_LITERALS) {
                return [];
            }
            $bindings = $next === [] ? $bindings : $next;
        }

        return $bindings;
    }

    /**
     * The texts of the values the script gives a variable ({@see GrammarFacts::valuesOf()}); none when one of them is not read.
     *
     * @return list<string>
     */
    private static function textsOf(string $name, GrammarFacts $facts): array
    {
        $texts = [];
        foreach ($facts->valuesOf($name) ?? [] as $value) {
            $text = self::literal($value, $facts, $facts->constants());
            if ($text === null) {
                return [];
            }
            $texts[] = $text;
        }

        return $texts;
    }

    /**
     * The text of a word after the shell has removed its quotes, or `null` when the script expands it and what it becomes is not known.
     *
     * @param GrammarFacts|null $facts the facts of the script: with them, a variable of the environment is read as {@see self::ELSEWHERE}
     * @param array<string, string> $values the text of the variables the script sets, for {@see self::literals()}
     */
    public static function literal(string $word, ?GrammarFacts $facts = null, array $values = []): ?string
    {
        $word = (string) preg_replace(self::HERE_RE, '$1.', $word);
        if (strpbrk($word, '\'"\\$`*?[{~') === false) {
            return $word;
        }
        $out = '';
        for ($i = 0, $n = strlen($word); $i < $n; $i++) {
            $i = self::piece($word, $i, $out, $facts, $values);
            if ($i < 0) {
                return null;
            }
        }

        return $out;
    }

    /**
     * Append the text of the piece of a word at `$i` (a quoted string, an expansion, an escaped byte, a plain byte) and give the offset of its last byte; -1 when
     * the piece is not read.
     *
     * @param array<string, string> $values
     */
    private static function piece(string $word, int $i, string &$out, ?GrammarFacts $facts, array $values): int
    {
        $c = $word[$i];
        if ($c === "'" || $c === '"') {
            return self::quoted($word, $i, $out, $facts, $values) ?? -1;
        }
        if ($c === '$') {
            return self::environment($word, $i, $facts, $values, $out);
        }
        if ($c === '\\') {
            $out .= $word[$i + 1] ?? '';

            return $i + 1;
        }

        return self::bare($word, $i, $out, $facts !== null);
    }

    /**
     * Append the text of a byte that is neither quoted nor escaped and give its offset: a `~` in front of the word is the home directory (with `$elsewhere`; not
     * read without), a `*` and a `?` are a glob; -1 for a byte that starts an expansion the reading does not follow.
     */
    private static function bare(string $word, int $i, string &$out, bool $elsewhere): int
    {
        $c = $word[$i];
        if ($c === '~' && $i === 0) {
            $out .= self::ELSEWHERE;

            return $elsewhere && in_array(substr($word, 1, 1), ['', '/'], true) ? $i : -1;
        }
        if (isset(self::EXPANDED[$c])) {
            return -1;
        }
        $out .= self::GLOBS[$c] ?? $c;

        return $i;
    }

    /**
     * The offset of the last byte of `$NAME` or `${NAME}` at `$i` when the name is a variable of the environment (upper case, never set by the script, or by the CI
     * file: {@see GrammarFacts::assigns()}, nor by the shell), whose value is appended as {@see self::ELSEWHERE}, or a variable of `$values`, whose text is
     * appended. -1 for any other expansion.
     *
     * @param array<string, string> $values
     */
    private static function environment(string $word, int $i, ?GrammarFacts $facts, array $values, string &$out): int
    {
        if ($facts === null || preg_match('~\G\$(?:([A-Za-z_]\w*)\b|\{([A-Za-z_]\w*)\})~', $word, $m, 0, $i) !== 1) {
            return -1;
        }
        $name = $m[2] ?? $m[1];
        if (!isset($values[$name]) && (preg_match('~^_*[A-Z][A-Z0-9_]*$~', $name) !== 1 || preg_match(self::SHELL_SET_RE, $name) === 1 || $facts->assigns($name))) {
            return -1;
        }
        $out .= $values[$name] ?? self::ELSEWHERE;

        return $i + strlen($m[0]) - 1;
    }

    /**
     * Append the text of the quoted string that opens at `$i` and give the offset of its closing quote; `null` when it is not closed or the script expands something in it.
     *
     * @param array<string, string> $values
     */
    private static function quoted(string $word, int $i, string &$out, ?GrammarFacts $facts, array $values): ?int
    {
        $quote = $word[$i];
        for ($i++, $n = strlen($word); $i < $n; $i++) {
            if ($word[$i] === $quote) {
                return $i;
            }
            if ($quote === "'") {
                $out .= $word[$i];

                continue;
            }
            $i = self::inDoubleQuotes($word, $i, $out, $facts, $values);
            if ($i < 0) {
                return null;
            }
        }

        return null;
    }

    /**
     * Append the text of the byte or the expansion at `$i` of a string in double quotes and give the offset of its last byte; -1 when the script expands it.
     *
     * @param array<string, string> $values
     */
    private static function inDoubleQuotes(string $word, int $i, string &$out, ?GrammarFacts $facts, array $values): int
    {
        if ($word[$i] === '`') {
            return -1;
        }
        if ($word[$i] === '$') {
            return self::environment($word, $i, $facts, $values, $out);
        }
        if ($word[$i] === '\\' && strpbrk($word[$i + 1] ?? ' ', '$`"\\') !== false) {
            $i++;
        }
        $out .= $word[$i];

        return $i;
    }

    /** Whether the text of a word ({@see self::literal()}) holds a glob. */
    public static function isPattern(string $literal): bool
    {
        return strpbrk($literal, self::STAR . self::ANY) !== false;
    }

    /** The pattern that matches what the glob of a word matches, and more (a `*` crosses a `/`): for a word with {@see self::STAR} or {@see self::ANY}. */
    public static function pattern(string $literal): string
    {
        return '~^' . str_replace([preg_quote(self::STAR, '~'), preg_quote(self::ANY, '~')], ['.*', '.'], preg_quote($literal, '~')) . '$~s';
    }

    /**
     * A path in one form: no `./` component, no doubled slash, no slash at the end, a `..` taken with the directory before it (`a/../b` is `b`; one that leaves the
     * directory the path starts in stays in front: `../x`); `.` for the directory itself.
     */
    public static function path(string $literal): string
    {
        $parts = [];
        foreach (explode('/', $literal) as $i => $part) {
            $top = end($parts);
            if ($part === '..' && !in_array($top, [false, '..', ''], true)) {
                array_pop($parts);
            } elseif ($part === '' ? $i === 0 && $literal !== '' : $part !== '.') {
                $parts[] = $part;
            }
        }

        return match ($parts) {
            [] => '.',
            [''] => '/',
            default => implode('/', $parts),
        };
    }
}
