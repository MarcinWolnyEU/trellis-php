<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The variables whose assignment changes how a script, or a runner of a check, goes on (no upstream file; round 21 in {@see GrammarCommands}, a class of its own
 * in round 22 so that {@see GrammarRunners} reads the same list for `env NAME=value`, `sudo NAME=value` and `docker -e NAME=value`). An assignment of any other
 * name is an ordinary one: it sets a variable, and nothing else.
 */
final class GrammarNames
{
    /** The variables an assignment in front of a command must not set: they change how the shell reads what follows. */
    private const PREFIX_WORDS = ['IFS' => 1, 'SHELLOPTS' => 1, 'BASHOPTS' => 1, 'GLOBIGNORE' => 1, 'BASH_ENV' => 1, 'ENV' => 1, 'PS4' => 1, 'BASH_XTRACEFD' => 1];
    /**
     * The special variables of bash, dash and ash: a statement that assigns one, or exports one, changes how the shell goes on. Round 22 adds the variables that change
     * what a runner of a check runs (`MAKEFLAGS=-n`, `SHELL=/bin/true` for `make`, `COMPOSER=other.json`, `PHPRC`, `LD_PRELOAD`, `NODE_OPTIONS`, `npm_config_*`).
     */
    private const SPECIAL_RE = '~^(?:PATH|CDPATH|IFS|ENV|BASH(?:_\w*|OPTS|PID)?|SHELLOPTS|GLOBIGNORE|PS[0-4]|PROMPT_\w+|POSIXLY_CORRECT|PWD|OLDPWD|OPTIND|OPTERR|FUNCNEST|TMOUT|LINENO|S?RANDOM|SECONDS|PIPESTATUS|GROUPS|UID|EUID|PPID|EXECIGNORE|FIGNORE|COMP_\w+|COMPREPLY|MAPFILE|SHLVL|_|\d+|MAKEFLAGS|MAKEFILES|GNUMAKEFLAGS|MFLAGS|MAKELEVEL|SHELL|COMPOSER|PHPRC|PHP_INI_SCAN_DIR|LD_[A-Z_]+|NODE_OPTIONS|NPM_CONFIG_\w+|npm_config_\w+)$~';

    /** Whether the variable is one that an assignment in front of any command must not set ({@see self::PREFIX_WORDS}). */
    public static function prefix(string $name): bool
    {
        return isset(self::PREFIX_WORDS[$name]);
    }

    /**
     * Whether assigning the variable changes how the shell goes on: a special variable ({@see self::SPECIAL_RE}), but `PATH` set to the old `PATH` with directories added
     * (`export PATH=$HOME/.composer/vendor/bin:$PATH`, `PATH=$PATH:bin`), which only adds places to look for a command in.
     */
    public static function special(string $name, string $value): bool
    {
        if (preg_match(self::SPECIAL_RE, $name) !== 1) {
            return false;
        }
        $part = '(?:[\w./+@%-]|\$\w++|\$\{\w+\})++';

        return !($name === 'PATH' && preg_match('~^"?(?:' . $part . ':)*\$\{?PATH\}?(?::' . $part . ')*"?$~', $value) === 1);
    }

    /**
     * Whether a word is `NAME=value` (or, with `$bare`, `NAME`) of a variable that changes neither how a shell reads a script nor what a runner runs: what `env`,
     * `sudo` and `docker -e` may be given in front of a check.
     */
    public static function ordinaryAssignment(string $word, bool $bare = false): bool
    {
        if (preg_match('~^([A-Za-z_]\w*)(?:=(.*))?$~s', $word, $m) !== 1) {
            return false;
        }

        return (isset($m[2]) || $bare) && !self::prefix($m[1]) && !self::special($m[1], $m[2] ?? '');
    }
}
