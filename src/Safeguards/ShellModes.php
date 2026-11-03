<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The {@see CiCommands} modes of a shell a CI file names (no upstream file): GitHub's `shell:` (a built-in name or a template with
 * `{0}`) and CircleCI's `shell:` (a command line). A POSIX shell is read for its flags, as written: no `-e` and the shell goes on
 * after a failed command, no `-o pipefail` and a pipeline exits with its last command. PowerShell and `cmd` exit with the status of
 * the last command. Any other interpreter (`python`, `node`, …) does not read the text as commands: the step is not read at all (the
 * reason is returned for the caller to record). An expression (`${{ … }}`) is a shell nothing is known about ({@see self::UNRESOLVED}).
 *
 * Round 23: the words of a POSIX shell are read **by the shell's own rules**, and a line outside the forms that were verified in bash, dash and busybox ash
 * is one the reading does not credit ({@see CiCommands::UNVERIFIED}). Round 22 lowered the case of the line and took every word with one dash for a set of
 * flag letters: `bash -noprofile -norc {0}` read `e` as errexit (bash reads a long option, and has no errexit), `bash -E {0}` too (`-E` is errtrace), and
 * `bash -n {0}`, `bash -e -o noexec {0}` and `bash -s {0}` ran nothing and read wired. The verified forms (bash 5.2, dash 0.5.12, busybox ash 1.37): the long
 * options `--noprofile`, `--norc` and `--login` of bash (with one dash as well, which bash takes for the same options) in front of every other option, for
 * bash alone (`Fixtures/real-tools/shell-templates.tsv`: dash fails at every spelling of them without running the script; busybox ash fails at `--noprofile`
 * and `--norc`, runs the script after `--login`, and leaves with 0 without running it at the one-dash spellings `-noprofile`, `-norc` and `-login`); then
 * words of the letters `e`, `u`, `x`, `l` and `E`, a last `o` taking the next word, which is `errexit`, `pipefail`, `nounset` or `xtrace`; then `{0}` as the
 * last word of a GitHub template. `env` in front of the shell may have no option, and only assignments of ordinary variables ({@see GrammarNames}).
 */
final class ShellModes
{
    /** The modes of a shell nothing is known about: the last command only, no `pipefail`, and only the exit forms that bash and PowerShell share. */
    public const UNRESOLVED = CiCommands::LAST_ONLY | CiCommands::NO_PIPEFAIL | CiCommands::UNKNOWN_SHELL | CiCommands::POSIX_SH;
    /** The longest `shell:` read (the real ones are under 60 bytes); the rest of a longer one is not looked at. */
    private const MAX_SHELL_BYTES = 1024;
    private const POSIX_SHELL_RE = '~^(?:wsl-)?(?:bash|sh|dash|zsh|ksh|ash)(?:\.exe)?$~';
    private const BASH_RE = '~^(?:wsl-)?bash(?:\.exe)?$~';
    /** The long options of bash that only decide which startup files it reads; bash takes them with one dash too. Each form ends in the blank after its word. */
    private const LONG = '(?:--?(?:noprofile|norc|login) )*';
    /** A word of flag letters that are verified; a last `o` takes the next word, which is the name of an option. */
    private const FLAGS = '(?:-[euxlE]+ |-[euxlE]*o (?:errexit|pipefail|nounset|xtrace) )*';

    /**
     * @param bool $github the names `bash` and `sh` alone are GitHub's built-ins, `-eo pipefail` and `-e`; any other line is a template that ends in `{0}`
     * @return array{0: int, 1: string|null} the modes, and why the step is not read when the interpreter is not a shell
     */
    public static function of(string $shell, bool $github): array
    {
        [$words, $plain] = self::words($shell);
        $base = strtolower(basename(str_replace(chr(92), '/', $words[0])));
        if (preg_match(self::POSIX_SHELL_RE, $base) === 1) {
            return [self::posix($words, $base, $github) | ($plain ? 0 : CiCommands::UNVERIFIED), null];
        }
        if (preg_match('~^(?:pwsh|powershell)(?:\.exe)?$~', $base) === 1) {
            return [CiCommands::LAST_ONLY | CiCommands::POWERSHELL, null];
        }
        if (preg_match('~^cmd(?:\.exe)?$~', $base) === 1) {
            return [CiCommands::LAST_ONLY, null];
        }

        return str_contains($shell, '${{') ? [self::UNRESOLVED, null] : [0, 'a step with `shell: ' . strtolower($words[0]) . '`, which is not a shell, was not read as commands'];
    }

    /**
     * The modes the first line of a script adds when it is a `#!` line and the CI runs the script by it (a Jenkins `sh` step, a CircleCI `command`): the
     * interpreter it names is started with the one argument of that line and with none of the options the CI gives its own shell, so `#!/bin/bash` alone
     * goes on after a failed command (round 23: such a script was read as one of the CI's shell, with `-e`). A line with more than one argument, an
     * interpreter that is no shell, and a form outside the verified ones is {@see CiCommands::UNVERIFIED}; 0 for a script without such a line.
     */
    public static function ofShebang(string $script): int
    {
        if (preg_match('~\A#![ \t]*([^\n]*)~', $script, $m) !== 1) {
            return 0;
        }
        $line = trim($m[1]);
        [$modes, $notShell] = self::of($line, false);

        // (the kernel gives the interpreter everything after its name as one argument: `#!/usr/bin/env bash -e` asks `env` for a program `bash -e`)
        return $notShell !== null || count((array) preg_split('~\s+~', $line)) > 2 ? CiCommands::UNVERIFIED : $modes;
    }

    /**
     * The words of a shell line, split the way a shell does: on blanks outside quotes, the quotes removed (`'bash' -e {0}` is `bash`, `-e`,
     * `{0}`; `"/bin/my shell" -e {0}` has a first word with a blank in it); and whether an `env` in front of the program is plain: no option, and
     * no assignment of a variable that changes how the shell goes on (`env SHELLOPTS=noexec bash {0}`, `env -i bash {0}`).
     *
     * @return array{0: non-empty-list<string>, 1: bool}
     */
    private static function words(string $shell): array
    {
        $shell = substr($shell, 0, self::MAX_SHELL_BYTES);
        preg_match_all('~(?:[^\s"\']+|"[^"]*"|\'[^\']*\')+~', $shell, $found);

        $words = array_map(static fn(string $word): string => str_replace(['"', "'"], '', $word), $found[0]);
        $plain = true;
        // `env bash -e {0}`, `/usr/bin/env FOO=1 bash {0}`: the program is the first word after `env` and its assignments
        if (strtolower(basename(str_replace(chr(92), '/', $words[0] ?? ''))) === 'env') {
            $words = array_slice($words, 1);
            while ($words !== [] && preg_match('~^(?:\w+=.*|-i|--ignore-environment)$~i', $words[0]) === 1) {
                $plain = $plain && GrammarNames::ordinaryAssignment(array_shift($words));
            }
        }

        return [$words ?: [''], $plain];
    }

    /**
     * The modes of a POSIX shell: `-e` and `-o pipefail` among the words before `{0}` (or after the name, when there is no template); the names alone of
     * GitHub's built-ins have their own flags. A line outside the verified forms is {@see CiCommands::UNVERIFIED}.
     *
     * @param non-empty-list<string> $words
     */
    private static function posix(array $words, string $base, bool $github): int
    {
        $bash = preg_match(self::BASH_RE, $base) === 1;
        $builtin = $github && in_array($words, [['bash'], ['sh']], true);
        $flags = $builtin ? [] : self::flags(array_slice($words, 1), $bash, $github);
        $line = $builtin ? ($base === 'bash' ? '-eo pipefail' : '-e') : implode(' ', $flags ?? []);

        return (ShellMasks::option('set ' . $line, 'errexit') === true ? 0 : CiCommands::NO_ERREXIT)
            | (ShellMasks::option('set ' . $line, 'pipefail') === true ? 0 : CiCommands::NO_PIPEFAIL)
            | ($bash ? 0 : CiCommands::POSIX_SH)
            | ($flags === null ? CiCommands::UNVERIFIED : 0);
    }

    /**
     * The words of flags of a shell line in one of the verified forms, or `null` for any other line: the long options first (bash only), then the words of
     * flag letters with the option names they take, then `{0}` (a GitHub template) and nothing after it.
     *
     * @param list<string> $words the words after the name of the shell
     * @return list<string>|null
     */
    private static function flags(array $words, bool $bash, bool $template): ?array
    {
        $line = $words === [] ? '' : implode(' ', $words) . ' ';
        if (preg_match('~^' . ($bash ? self::LONG : '') . '(' . self::FLAGS . ')' . ($template ? '\{0\} ' : '') . '$~', $line, $m) !== 1) {
            return null;
        }

        return $m[1] === '' ? [] : explode(' ', rtrim($m[1]));
    }
}
