<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The simple commands {@see CreditGrammar} accepts (no upstream file; round 20, vocabularies closed in round 21). A statement of a script is checked one
 * command at a time, and what matters about a command is only what it can do to the statements around it:
 *
 * - **a plain command** (`simple()`): a command and arguments, with assignments and redirections in front of or behind it, whose command word is
 *   - **not a builtin or a keyword of a shell** at all (an external program runs apart from the shell and cannot end, skip or rewrite the script), or
 *   - **one of the builtins of the allow-list** ({@see self::ALLOWED_BUILTINS}): `echo`, `printf` without `-v`, `true`, `false`, `:`, `pwd`, `cd` to a literal
 *     directory of the checkout, `export NAME=value` and `unset NAME` of ordinary names, `type`, `test` and `[`;
 *
 *   and which has no process substitution, is not negated, assigns no special variable of the shell (`PATH`, `IFS`, `BASH_*`, `CDPATH`, …: {@see GrammarNames}),
 *   and whose command word is a plain word, or a variable the script never assigns. The statement `exit N` with `N` a literal from 1 to 255 is accepted as
 *   well: a script that leaves with a failure cannot pass. Every other builtin (`mapfile`, `jobs`, `hash`, `enable`, `read`, `let`, `shift`, `eval`, …) is a
 *   word the grammar knows nothing about, and puts the whole script outside it;
 * - **a check statement** (`checkStatement()`): a command that runs a check, named by a tool, `php`, `docker`, `composer`, `xargs` and the like, through the
 *   options of those runners that keep the status of what they run ({@see GrammarRunners}), with no check inside a substitution in it (`$(…)` and backticks
 *   run apart from the status of the statement).
 *
 * Both return `''` when the command is accepted and the reason when it is not; `forbidden` is the reason for a word that changes the script
 * itself: it puts the whole script outside the grammar, where any other reason takes out only the check the statement runs.
 */
final class GrammarCommands
{
    /** Every builtin and keyword of bash, dash and busybox ash: a command word that is none of them is an external program. */
    private const BUILTINS = '. : [ [[ ! { } alias bg bind break builtin caller cd chdir command compgen complete compopt continue coproc declare dirs disown do done echo elif else enable esac eval exec exit export false fc fg fi for function getopts hash help history if in jobs kill let local logout mapfile popd printf pushd pwd read readarray readonly return select set shift shopt source suspend test then time times trap true type typeset ulimit umask unalias unset until wait while';
    /** The builtins a statement may start with ({@see self::allowedBuiltin()} reads the arguments of some). */
    private const ALLOWED_BUILTINS = 'echo printf true false : pwd cd export unset type test [ [[ command';
    /** What a command inside a subshell must not be: nothing else can touch the script around it (`set` and `cd` end in the subshell); a word that runs another word reaches out with `kill`, or ends the subshell with a status. */
    private const SUBSHELL_WORDS = 'kill coproc time exit return eval exec source . builtin command disown';
    private const PLAIN_WORD_RE = '#^[A-Za-z0-9_./+:@%,=~-]+$#';
    private const REDIRECT_RE = '~^(?:[0-9]+|\{[A-Za-z_]\w*\})?(?:<<<|<<-?|<>|>>|>\||>&|<&|&>>|&>|>|<)(.*)$~s';
    private const ASSIGN_RE = '~^([A-Za-z_]\w*)(\[[^\]]*\])?\+?=(.*)$~s';
    private const SUBSTITUTION_RE = '~\$\(((?:[^()]|\((?:[^()]|\([^()]*\))*\))*)\)|`([^`]*)`~';

    /** Whether `$word` is one of the space-separated `$words`. */
    private static function in(string $words, string $word): bool
    {
        static $sets = [];

        return isset(($sets[$words] ??= array_flip(explode(' ', $words)))[$word]);
    }

    /** Whether the statement `exit N`, `N` from 1 to 255: it leaves the script with a failure. */
    public static function failingExit(string $text): bool
    {
        return preg_match('~^exit\s+([1-9][0-9]{0,2})$~', $text, $m) === 1 && (int) $m[1] <= 255;
    }

    /** Whether the statement is `exit "$NAME"` (in any of its quotings): the variable it leaves with, or `null`. */
    public static function exitVariable(string $text): ?string
    {
        return preg_match('~^exit\s+"?\$(?:([A-Za-z_]\w*)|\{([A-Za-z_]\w*)\})"?$~', $text, $m) === 1 ? ($m[2] ?? '') . $m[1] : null;
    }

    /**
     * The reason `$text` is not a statement of its own that a script can have without stopping for no reason of the environment: `false`. In a list or a condition
     * it is as plain as any command. A test as a statement is read by the caller: it is the end of the script or nothing. `''` when it is plain.
     */
    public static function standalone(string $text): string
    {
        return self::firstWord($text) === 'false' ? 'failing' : '';
    }

    /** The command word of a statement, or of the statement a `!` negates; `null` when it has none. */
    private static function firstWord(string $text): ?string
    {
        return self::commandWord((string) preg_replace('~^!\s+~', '', $text))[0];
    }

    /** Whether a statement is a `cd` of any kind: it changes the directory of every statement after it. */
    public static function isCd(string $text): bool
    {
        return self::firstWord($text) === 'cd';
    }

    /**
     * The reason `$text` is a `cd` to a place the grammar cannot follow (an absolute path, `~`, `-`, no argument, a path with a glob or an expansion in the middle of it), after
     * which the tool of the check is not where the check looks for it; `''` for any other command, for a `cd` into the checkout ({@see GrammarTests::cdTarget()}) and for a `cd` to a
     * variable or to `..`: the script goes on in a directory that the environment names, and every test of a path or `cd` after it is read in that directory, which
     * {@see GrammarState::$cds} counts and {@see GrammarTests} does not credit.
     */
    public static function cdOut(string $text): string
    {
        return self::isCd($text) && preg_match('#^cd\s+(?:--\s+)?(?:"?\$\{?\w+\}?[\w./-]*"?|(?![/~-])[A-Za-z0-9_.][\w.@%+=:/-]*)$#', $text) !== 1 && GrammarTests::cdTarget($text) === null ? 'cd' : '';
    }

    /** Whether a statement is a test (`[ … ]`, `[[ … ]]`, `test …`) with nothing else: it fails the script when it is false. */
    public static function isTest(string $text): bool
    {
        return in_array(self::firstWord($text), ['[', '[[', 'test'], true);
    }

    /**
     * The reason `$text` is not a plain command, or `''`.
     *
     * @param bool $subshell the command is in a subshell, where only a few words are out of bounds
     */
    public static function simple(string $text, GrammarFacts $facts, bool $subshell = false): string
    {
        // a negated plain command is plain: `!` only turns its status round, and a pipeline that is negated never stops `errexit`
        $text = preg_match('~^!\s+(.*)$~s', $text, $negated) === 1 ? $negated[1] : $text;
        $why = self::prefix($text);
        if ($why !== '') {
            return $why;
        }
        [$word, $why] = self::commandWord($text);
        if ($word === null) {
            return $why;
        }
        if (self::forbidden($word, $text, $subshell)) {
            return 'forbidden';
        }

        return self::plainWord($word, $facts) && self::bracketsClosed($word, $text) ? '' : 'word';
    }

    /**
     * Whether a plain statement of this word ends, skips or rewrites the script: a builtin or a keyword that is not on the allow-list (outside a subshell), or a
     * word that reaches out of a subshell.
     */
    private static function forbidden(string $word, string $text, bool $subshell): bool
    {
        if ($subshell) {
            return self::in(self::SUBSHELL_WORDS, $word) && !self::probe($word, $text);
        }

        return self::in(self::BUILTINS, $word) && !(self::in(self::ALLOWED_BUILTINS, $word) && self::allowedBuiltin($word, $text));
    }

    /** Whether the arguments of an allowed builtin keep it harmless: `printf` without `-v`, `export` and `unset` of ordinary names, `command -v`. */
    private static function allowedBuiltin(string $word, string $text): bool
    {
        return match ($word) {
            'printf' => preg_grep('~^-v~', self::arguments($text)) === [],
            'export' => self::names(self::arguments($text), true),
            'unset' => self::names(self::arguments($text), false),
            'command' => self::probe($word, $text),
            default => true,
        };
    }

    /**
     * Whether every argument is an ordinary variable (`NAME`, and `NAME=value` when `$assign`): not an option, not a special variable of the shell.
     *
     * @param list<string> $args
     */
    private static function names(array $args, bool $assign): bool
    {
        foreach ($args as $arg) {
            if (preg_match($assign ? '~^([A-Za-z_]\w*)(?:=(.*))?$~s' : '~^([A-Za-z_]\w*)$~', $arg, $m) !== 1 || GrammarNames::special($m[1], $m[2] ?? '')) {
                return false;
            }
        }

        return true;
    }

    /**
     * The reason a check statement is not accepted, or what it runs when it is ({@see GrammarRunners::read()}). An assignment in front of it must be of an ordinary variable.
     *
     * @return string|array{programs: list<string>, body: array{0: string, 1: list<string>}|null, files: list<string>, script?: bool}
     */
    public static function checkStatement(string $text, GrammarFacts $facts): string|array
    {
        $why = self::prefix($text);
        [$word, $why2] = $why === '' ? self::commandWord($text, true) : [null, $why];
        if ($word === null) {
            return $why2 === '' ? 'nocommand' : $why2;
        }
        if (self::in(self::BUILTINS, $word) && $word !== 'time') {
            return 'forbidden';
        }
        if (!self::substitutionsFree($text)) {
            return 'substitution';
        }

        $words = self::words($text);

        return GrammarRunners::read($words, self::environmentWord($words[0] ?? '', $facts)) ?? 'runner';
    }

    /** `command -v tool`: the one form of `command` that only asks, and runs nothing. */
    private static function probe(string $word, string $text): bool
    {
        return $word === 'command' && preg_match('~^(?:[A-Za-z_]\w*=\S*\s+)*command\s+-[vV]\s+[\w./+-]+(?:\s|$)~', $text) === 1;
    }

    /** What rules a statement out before its words are read: process substitution, a negation, an `$'…'` string. */
    private static function prefix(string $text): string
    {
        if (str_contains($text, '<(') || str_contains($text, '>(')) {
            return 'procsub';
        }

        return str_starts_with($text, '!') || str_contains($text, "$'") ? 'negation' : '';
    }

    /**
     * The command word of a statement, after its assignments and redirections, and the reason its leading words are not plain.
     *
     * @param bool $strict the statement runs a check: no assignment in front of it may be of a special variable ({@see GrammarNames::special()})
     * @return array{0: string|null, 1: string}
     */
    private static function commandWord(string $text, bool $strict = false): array
    {
        $skip = false;
        $assigns = [];
        foreach (ShellLexer::tokens($text) as $token) {
            $word = $token['text'];
            if ($skip) {
                $skip = false;
            } elseif (preg_match(self::REDIRECT_RE, $word, $m) === 1) {
                $skip = $m[1] === '';
            } elseif (preg_match(self::ASSIGN_RE, $word, $m) === 1) {
                $assigns[] = $m;
            } else {
                return self::badAssignments($assigns, !$strict) ? [null, 'assignment'] : [$word, ''];
            }
        }

        return self::badAssignments($assigns, false) ? [null, 'assignment'] : [null, ''];
    }

    /**
     * Whether an assignment of a statement is one the grammar does not read: a subscript (an array), an array value, or a special variable of the shell. In front of
     * a command only the few variables that change how the shell reads count; a statement of assignments alone sets the variable for the rest of the script.
     *
     * @param list<array<int, string>> $assigns the parts of {@see self::ASSIGN_RE} of each
     */
    private static function badAssignments(array $assigns, bool $prefix): bool
    {
        foreach ($assigns as $m) {
            if ($m[2] !== '' || str_starts_with($m[3], '(') || GrammarNames::prefix($m[1]) || (!$prefix && GrammarNames::special($m[1], $m[3]))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The words of a statement from its command word on, with its redirections left out.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        $words = [];
        $skip = false;
        foreach (ShellLexer::tokens($text) as $token) {
            $word = $token['text'];
            if ($skip) {
                $skip = false;
            } elseif (preg_match(self::REDIRECT_RE, $word, $m) === 1) {
                $skip = $m[1] === '';
            } elseif ($words !== [] || preg_match(self::ASSIGN_RE, $word) !== 1) {
                $words[] = $word;
            }
        }

        return $words;
    }

    /**
     * A statement in its parts, for {@see GrammarPaths}: the values of the assignments in front of the command, the command word and its arguments, and the
     * files its redirections write (`> f`, `>> f`, `&> f`, `>| f`, `<> f`; a copy of a descriptor, `2>&1`, writes none).
     *
     * @return array{0: list<string>, 1: list<string>, 2: list<string>}
     */
    public static function parts(string $text): array
    {
        [$values, $words, $targets, $writes] = [[], [], [], null];
        foreach (ShellLexer::tokens($text) as $token) {
            $word = $token['text'];
            if ($writes !== null) {
                $writes && $targets[] = $word;
                $writes = null;
            } elseif (preg_match(self::REDIRECT_RE, $word, $m) === 1) {
                $out = str_contains(substr($word, 0, strlen($word) - strlen($m[1])), '>');
                $m[1] === '' ? $writes = $out : ($out && preg_match('~^(?:&?\d+|-)$~', $m[1]) !== 1 && $targets[] = ltrim($m[1], '&'));
            } elseif ($words === [] && preg_match(self::ASSIGN_RE, $word, $m) === 1) {
                $values[] = $m[3];
            } else {
                $words[] = $word;
            }
        }

        return [$values, $words, $targets];
    }

    /**
     * The arguments of a statement: its words after the command word.
     *
     * @return list<string>
     */
    private static function arguments(string $text): array
    {
        return array_slice(self::words($text), 1);
    }

    /** Whether the command word is a plain word (a path, a name), or a variable the script never assigns. */
    private static function plainWord(string $word, GrammarFacts $facts): bool
    {
        if ($word === '[' || $word === '[[' || preg_match(self::PLAIN_WORD_RE, $word) === 1) {
            return true;
        }

        return self::environmentWord($word, $facts);
    }

    /** `[ … ]` and `[[ … ]]` need their closing word: the lexer does not know `[[`, and cuts `[[ a || b ]]` in two. */
    private static function bracketsClosed(string $word, string $text): bool
    {
        return match ($word) {
            '[' => str_ends_with($text, ' ]'),
            '[[' => str_ends_with($text, ' ]]'),
            default => true,
        };
    }

    /** `$PHP`, `${PHP}`: a command the environment names, a variable the script never assigns and no CI sets. */
    public static function environmentWord(string $word, GrammarFacts $facts): bool
    {
        return preg_match('~^\$\{?([A-Za-z_]\w*)\}?$~', $word, $m) === 1 && GrammarTests::isEnvironmentName($m[1], $facts);
    }

    /** Whether no substitution of the statement holds a check: the status of `$(check)` is lost, and the check is not credited where it is. */
    private static function substitutionsFree(string $text): bool
    {
        if (!str_contains($text, '$(') && !str_contains($text, '`')) {
            return true;
        }
        preg_match_all(self::SUBSTITUTION_RE, $text, $found);
        foreach (array_merge($found[1], $found[2]) as $inner) {
            if ($inner !== '' && Shell::recognizeChecks($inner) !== []) {
                return false;
            }
        }
        $rest = (string) preg_replace(self::SUBSTITUTION_RE, '', $text);

        return !str_contains($rest, '$(') && !str_contains($rest, '`');
    }
}
