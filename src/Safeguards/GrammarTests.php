<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The guards on the environment {@see CreditGrammar} accepts in front of a check (no upstream file; round 20): a check behind one runs
 * whenever the guard lets it, and a guard that stops it is a decision of the environment, credited on purpose. Only these are accepted:
 *
 * - `[ … ]`, `[[ … ]]` and `test …` with one primary: a file test of a path a project checkout has (`composer.json`, `phpunit.xml.dist`, `src`, `tests/…`,
 *   `vendor/autoload.php`: {@see self::PROJECT_PATH_RE}) that the script does not write, `-n` or `-z` of a variable, a variable compared with a literal, or a
 *   variable alone; the variable is one the script never assigns, the CI file does not set, and no CI sets on every run. `!` inside the brackets negates.
 *   The tests are **typed** (round 22), because a test that can never hold is a constant and not a guard: `-eq -ne -lt -gt -le -ge` take an integer literal
 *   (`[ "$V" -ge 8.1 ]` is an error, and false, in every environment), `-f` and `-s` a path that may be a file, `-d` one that may be a directory, `-x` a tool of
 *   `vendor/bin`, and only `-d` and `-e` a path with a slash at the end (`[ -f build/ ]` is false whatever `build` is); `-L`, `-h` and `-w` are not read;
 * - `cd dir` with a literal relative directory (`cd dir && check`).
 *
 * Not a guard on the environment: a test of `$CI` and its kin (every CI sets them: `[ -n "$CI" ] && exit 0` skips the check on the machine
 * that matters), of `$?` and the names of statuses, of a variable the script sets, of a command substitution, of the output of the check, or
 * of a file the script writes; `command -v`, `which`, `type` and `grep -q`.
 */
final class GrammarTests
{
    /**
     * The variables a CI sets, and the variables every shell and every platform sets: the families by prefix (`GITHUB_REF`, `GITHUB_EVENT_NAME`, `CI_COMMIT_REF_NAME`,
     * `CI_MERGE_REQUEST_ID`, `RUNNER_OS`, `BUILD_NUMBER`, `JOB_NAME` are all CI's, whatever the name goes on with), and the few names of the shell itself. A test of one
     * of them is the platform's, and the check that depends on it runs or not for a reason the grammar does not follow. A variable of the project or of a matrix
     * (`SKIP`, `PHP_VERSION`, `DB`) is not in the list.
     */
    private const WELL_KNOWN_RE = '~^(?:(?:GITHUB|RUNNER|ACTIONS|CI|GITLAB|TRAVIS|CIRCLE|JENKINS|HUDSON|BUILD|JOB|SEMAPHORE|BITBUCKET|APPVEYOR|DRONE|BUILDKITE|TEAMCITY|CODEBUILD|AGENT|SYSTEM|TF|BITRISE|NETLIFY|VERCEL|CHANGE|GIT)_[A-Z0-9_]*|BRANCH_NAME|BRANCH_IS_PRIMARY|TAG_NAME|NODE_NAME|NODE_LABELS|EXECUTOR_NUMBER|CI|CIRCLECI|CONTINUOUS_INTEGRATION|TRAVIS|BUILDKITE|APPVEYOR|SEMAPHORE|DRONE|WORKSPACE|HOME|USER|USERNAME|PWD|OLDPWD|SHELL|PATH|HOSTNAME|TERM|LANG|LANGUAGE|LC_[A-Z_]+|LOGNAME|TMPDIR|TEMP|TMP|UID|EUID|PPID|RANDOM|SRANDOM|SECONDS|LINENO|BASH(?:_[A-Z_]*)?|OSTYPE|HOSTTYPE|MACHTYPE|SHLVL|IFS|OPTIND|PS[0-4])$~';
    /** The file tests, and the kind of path each can hold for: `f` a file, `d` a directory, `x` a tool of `vendor/bin`; `-e` and `-r` hold for either. */
    private const FILE_OPS = ['-f' => 'f', '-s' => 'f', '-d' => 'd', '-e' => 'fd', '-r' => 'fd', '-x' => 'x'];
    private const STRING_OPS = ['=' => 1, '==' => 1, '!=' => 1];
    private const INTEGER_OPS = ['-eq' => 1, '-ne' => 1, '-lt' => 1, '-gt' => 1, '-le' => 1, '-ge' => 1];
    /** An integer every shell reads as one: no sign but `-`, no leading zero (`[[ $V -eq 08 ]]` is an error), no more digits than a 32-bit number has. */
    private const INTEGER_RE = '~^-?(?:0|[1-9]\d{0,8})$~';
    /** The paths of {@see self::PROJECT_PATH_RE} that are a directory in a checkout, and the ones that are a file: a path below a directory is a file when its name has an extension (`src/a.php`), a directory when it has none (`src/Foo`). */
    private const DIRECTORY_RE = '~^(?:src|tests?|app|lib|config|public|build|docs|resources|routes|database)$~';
    private const FILE_RE = '~^(?:vendor/.+|[^/]+|.*\.[A-Za-z0-9]+)$~';
    private const LITERAL_RE = '~^[\w.,:@%+=/-]+$~';
    /** The paths a checkout of a PHP project may or may not hold: a test of one is a test of the environment, and of nothing the script made. */
    private const PROJECT_PATH_RE = '~^(?:\./)?(?:(?:src|tests?|app|lib|config|public|build|docs|resources|routes|database)(?:/[\w.-]+)*/?|vendor/(?:autoload\.php|bin/[\w.-]+)|composer\.(?:json|lock|phar)|phpunit(?:\.dist)?\.xml(?:\.dist)?|phpstan(?:\.dist)?\.neon(?:\.dist)?|psalm\.xml(?:\.dist)?|phpcs\.xml(?:\.dist)?|\.php-cs-fixer(?:\.dist)?\.php|\.env(?:\.example)?|Makefile|artisan|package\.json)$~';

    /**
     * Whether a name is an environment variable of the CI or of the project: upper case by the convention of every CI and shell (`SKIP`, `PHP_VERSION`), never
     * assigned by the script, and none that every CI sets. A lower-case name (`out`, `rc`) is the script's own, whatever it has assigned so far.
     */
    public static function isEnvironmentName(string $name, GrammarFacts $facts): bool
    {
        return preg_match('~^[A-Z][A-Z0-9_]*$~', $name) === 1 && !$facts->assigns($name) && !self::wellKnown($name);
    }

    /** Whether a variable is one every CI sets, or the shell itself does. */
    public static function wellKnown(string $name): bool
    {
        return preg_match(self::WELL_KNOWN_RE, $name) === 1;
    }

    /**
     * The directory a `cd` statement goes to when it stays in the checkout, or `null`: a literal relative path (bare, or in one pair of quotes) with no `..`
     * component, no variable, no glob and no `-`, `~` or `/` in front, and nothing else (`cd src`, `cd "tests/unit"`, `cd ./build`). `cd ..`, `cd -`, `cd`, `cd ~`,
     * `cd /tmp`, `cd "$HOME"` and `cd $DIR` leave it, or may.
     */
    public static function cdTarget(string $text): ?string
    {
        if (preg_match('~^cd\s+(?:--\s+)?(?:"([^"$`\\\\*?\[]+)"|\'([^\']+)\'|([A-Za-z0-9_.][\w.@%+=:/-]*))$~', $text, $m) !== 1) {
            return null;
        }
        $target = $m[1] ?: ($m[2] ?? '') ?: ($m[3] ?? '');

        return $target === '' || strpbrk($target[0], '/~-') !== false || preg_match('~(?:^|/)\.\.(?:/|$)~', $target) === 1 || preg_match('~[$`*?\[]~', $target) === 1 ? null : $target;
    }

    /**
     * Whether the statement is `cd` into a directory of a project checkout (`cd src`), the one `cd` of the script, to a directory the script does not make or remove.
     * A second `cd` is relative to the first directory, and no longer the checkout's.
     */
    public static function isCd(string $text, GrammarState $s): bool
    {
        $target = self::cdTarget($text);
        $path = $target === null ? '' : self::normal($target);

        return $target !== null && $s->cds === 1 && preg_match(self::PROJECT_PATH_RE, $path) === 1 && !$s->touches($path);
    }

    /** A path without `./` in front of it and without a slash at the end. */
    private static function normal(string $path): string
    {
        return rtrim((string) preg_replace('~^(?:\./)+~', '', trim($path, '"\'')), '/');
    }

    /**
     * How a test reads the variable that holds the status a script captured, or `null` when it is no such test: `str` (`[ -n "$V" ]`: true
     * when the variable was set at all), `nz` (`[ "$V" -ne 0 ]`: true for a status other than 0, and false when the variable is unset) or
     * `ne0` (`[ "$V" != 0 ]`: true for any other value, the unset one too).
     */
    public static function statusTest(string $text, string $name): ?string
    {
        $inner = self::inner($text);
        $words = $inner === null ? [] : array_column(ShellLexer::tokens($inner), 'text');
        $double = str_starts_with($text, '[[');
        if (count($words) === 2) {
            return $words[0] === '-n' && self::reads($words[1], $name, $double) ? 'str' : null;
        }

        return count($words) === 3 && self::reads($words[0], $name, $double) ? self::compared($words[1], $words[2]) : null;
    }

    /** `nz` for `-ne 0`, `ne0` for `!= 0`, as the test of a status. */
    private static function compared(string $operator, string $value): ?string
    {
        if ($value !== '0' && $value !== '"0"') {
            return null;
        }

        return match ($operator) {
            '-ne', '-gt' => 'nz',
            '!=' => 'ne0',
            default => null,
        };
    }

    /** Whether a word is the variable, in a form a test may rely on: quoted, or inside `[[ ]]` where a word is not split. */
    private static function reads(string $word, string $name, bool $double): bool
    {
        return preg_match('~^"?\$(?:' . $name . '|\{' . $name . '\})"?$~', $word) === 1 && ($double || str_starts_with($word, '"'));
    }

    /** Whether the statement is a test of the environment. */
    public static function isEnvTest(string $text, GrammarState $s): bool
    {
        $inner = self::inner($text);
        if ($inner === null) {
            return false;
        }
        $words = array_column(ShellLexer::tokens($inner), 'text');
        if (($words[0] ?? '') === '!') {
            array_shift($words);
            if (self::vendorTest($text)) {
                // the test holds when the installed tools are missing: what it guards runs without them
                return false;
            }
        }

        return self::primary($words, $s, str_starts_with($text, '[['));
    }

    /** Whether the statement is a test command (`[ … ]`, `[[ … ]]`, `test …`, with or without a `!` in front), whatever it tests. */
    public static function isTestCommand(string $text): bool
    {
        return preg_match('~^(?:!\s+)?(?:\[\[?|test)(?:\s|$)~', $text) === 1;
    }

    /** Whether the statement is a file test of a path under `vendor/`: what runs when it fails runs without the installed tools, and no check does. */
    public static function vendorTest(string $text): bool
    {
        $words = array_column(ShellLexer::tokens(self::inner($text) ?? ''), 'text');
        $words = ($words[0] ?? '') === '!' ? array_slice($words, 1) : $words;

        return count($words) === 2 && isset(self::FILE_OPS[$words[0]]) && preg_match('~^vendor(?:/|$)~', self::normal($words[1])) === 1;
    }

    /** The words between the brackets of `[ … ]` and `[[ … ]]`, or after `test`; `null` for any other statement. */
    private static function inner(string $text): ?string
    {
        if (str_starts_with($text, '[[ ') && str_ends_with($text, ' ]]')) {
            return substr($text, 3, -3);
        }
        if (str_starts_with($text, '[ ') && str_ends_with($text, ' ]')) {
            return substr($text, 2, -2);
        }

        return str_starts_with($text, 'test ') ? substr($text, 5) : null;
    }

    /**
     * @param list<string> $w the words of the test without its brackets
     * @param bool $double the test is `[[ … ]]`, where a word is not split
     */
    private static function primary(array $w, GrammarState $s, bool $double): bool
    {
        return match (count($w)) {
            1 => self::environmentVariable($w[0], $s->facts),
            2 => self::unary($w, $s, $double),
            3 => self::binary($w, $s->facts),
            default => false,
        };
    }

    /**
     * A file test of a path of the project, or `-n` and `-z` of a variable of the environment (`-n` of a word in quotes, or in `[[ … ]]`).
     *
     * @param list<string> $w
     */
    private static function unary(array $w, GrammarState $s, bool $double): bool
    {
        if (isset(self::FILE_OPS[$w[0]])) {
            return self::typedPath(self::FILE_OPS[$w[0]], $w[1]) && self::unwrittenPath($w[1], $s);
        }
        if ($w[0] === '-n' && !$double && !str_starts_with($w[1], '"')) {
            // `[ -n $V ]` is `[ -n ]` when V is empty, which holds: without quotes the test holds in every environment
            return false;
        }

        return ($w[0] === '-n' || $w[0] === '-z') && self::environmentVariable($w[1], $s->facts);
    }

    /**
     * Whether a file test of this kind can hold for the path: a file for `-f` and `-s`, a directory for `-d`, a tool for `-x`, and no slash at the end but for a
     * test that holds for a directory.
     */
    private static function typedPath(string $kinds, string $word): bool
    {
        $path = self::normal($word);
        if (preg_match(self::DIRECTORY_RE, $path) === 1 || preg_match(self::FILE_RE, $path) !== 1) {
            return str_contains($kinds, 'd');
        }
        if (str_ends_with(trim($word, '"\''), '/')) {
            // a slash at the end asks for a directory: no file of the project is one (`[ -e composer.json/ ]` is false in every checkout)
            return false;
        }

        return $kinds === 'x' ? str_starts_with($path, 'vendor/bin/') : $kinds !== 'd';
    }

    /**
     * A variable of the environment compared with a literal, on either side: a string with `=`, `==` and `!=`, an integer with `-eq` and the other orders.
     *
     * @param list<string> $w
     */
    private static function binary(array $w, GrammarFacts $facts): bool
    {
        $integer = isset(self::INTEGER_OPS[$w[1]]);
        if (!$integer && !isset(self::STRING_OPS[$w[1]])) {
            return false;
        }
        foreach ([[$w[0], $w[2]], [$w[2], $w[0]]] as [$variable, $literal]) {
            if (self::environmentVariable($variable, $facts) && ($integer ? preg_match(self::INTEGER_RE, trim($literal, '"\'')) === 1 : self::literal($literal))) {
                return true;
            }
        }

        return false;
    }

    /** `$NAME`, `"$NAME"` or `"${NAME}"` of a variable the environment holds. */
    private static function environmentVariable(string $word, GrammarFacts $facts): bool
    {
        return preg_match('~^"?\$\{?([A-Za-z_]\w*)\}?"?$~', $word, $m) === 1 && self::isEnvironmentName($m[1], $facts);
    }

    private static function literal(string $word): bool
    {
        return preg_match(self::LITERAL_RE, trim($word, '"\'')) === 1;
    }

    /** A file of the project that no statement of the script touches, in the directory the script started in. */
    private static function unwrittenPath(string $word, GrammarState $s): bool
    {
        $path = self::normal($word);

        return $s->cds === 0 && preg_match(self::PROJECT_PATH_RE, $path) === 1 && !$s->touches($path);
    }
}
