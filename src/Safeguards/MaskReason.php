<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Why a command that runs cannot gate, in words, for the notes of a result (no upstream file). Every way a failure is lost has its
 * own reason: the command text carries the marks of {@see ShellMarks} (a `set +e` before it, a shell that goes on after a failure,
 * a pipe position), and its own segments say the rest ({@see ShellMasks::of()}).
 */
final class MaskReason
{
    private const PHRASES = [
        'noop' => 'behind a masking `|| true`',
        'echo' => 'behind a `|| echo …` that only prints: the list ends with the status of the `echo`, so a failing check does not fail it',
        'rescued' => 'in a `check && … || echo …` list whose failure branch does not exit: when the check fails the `||` runs and its status is the status of the list',
        'dead' => 'where it never runs: after an `exit`, `return` or `exec`, after a command that always succeeds and `||`, after one that always fails and `&&`, or in a branch a constant test skips',
        'unreachable' => 'where it is not the command it looks like or never runs: after an `exit`, `return` or `exec` or a `trap` that exits, in a branch a constant test skips, or named like a function the script defines or run with aliases on, or the script has a shape whose status is not followed (a check that does not always run, a compound in a list that is not plain, a constant test, a negated group)',
        'outside' => 'in a shell script that is outside the shapes trellis verifies against bash (plain commands, plain guards on the environment, the exits and options it follows): a statement it does not follow, or a copy of this kind of check that is masked, so no copy is credited',
        'findexec' => 'run by `find -exec … \;`, which ignores the status of the command (only `-exec … {} +` passes a failure on), or by a detached container (`docker run -d`)',
        'pipe' => 'in a pipe without `pipefail`, where the pipeline exits with its last command',
        'background' => 'in the background (`&`); a later `wait $!` that would return its status is not followed, so it is read as not gating',
        'negation' => 'negated by `!`, so it passes when the check fails',
        'andor' => 'in a list with `&&` or `||` where it is not the last command: the shell does not exit when it fails',
        'context' => 'inside a compound command that is a member of a list or a pipe (`fi || …`, `) | tee`), where the shell ignores a failure for everything in it',
        'function' => 'in the body of a function, which runs where it is called: a call is not followed, so nothing in a function body is credited',
        'condition' => 'as the condition of an `if`, `while` or `until`, where its failure only chooses a branch',
        'position' => 'in a pipe at a position whose status the script does not read (`PIPESTATUS`)',
        'errexit' => 'after a `set +e` on the same line, where only the last command decides',
        'ignored' => 'after `set +e`, where only the last command decides and no `exit` passes its status on',
        'notlast' => 'before the last command of a step whose shell goes on after a failure, and no `exit` passes its status on',
    ];
    /** The most commands {@see self::phraseAll()} reads. */
    private const MAX_COMMANDS = 64;
    /** The reason each mark of the text gives. */
    private const OF_MARK = [ShellMarks::IGNORED => 'ignored', ShellMarks::NOT_LAST => 'notlast', ShellMarks::CONTEXT => 'context', ShellMarks::FUNCTION => 'function', ShellMarks::DEAD => 'unreachable'];
    private const FALLBACK = 'where its failure is discarded';

    /**
     * The reasons `$command` (with its marks) cannot fail the build, each at most once, in a fixed order.
     *
     * @return list<string>
     */
    public static function reasons(string $command): array
    {
        [$plain, $pipefail, , $only, $flags] = ShellMarks::split($command);
        $marks = substr($command, strlen($plain));
        $found = [];
        foreach (self::OF_MARK as $mark => $key) {
            str_contains($marks, (string) $mark) && $found[$key] = true;
        }
        if (!ShellWords::exceedsCaps($plain)) {
            ShellMasks::of(ShellLexer::segments($plain), $pipefail, $only, $flags, $found);
        }
        if ($found === [] && self::ignoresStatus($plain)) {
            $found['findexec'] = true;
        }
        // the mark of the credit grammar is the reason only when no other reason says why the command does not gate
        if ($found === [] && str_contains($marks, ShellMarks::OUTSIDE)) {
            $found['outside'] = true;
        }

        return array_values(array_filter(array_keys(self::PHRASES), static fn(string $key): bool => isset($found[$key])));
    }

    /**
     * Whether the command runs its check where the status is not passed on, though no mark or segment says so: a `find -exec … \;` (only
     * `{} +` passes a failure on) or a detached container (`docker run -d`). Read with two cheap patterns, for a note only.
     */
    private static function ignoresStatus(string $plain): bool
    {
        return (preg_match('~\bfind\b.*\s-(?:exec|execdir|ok|okdir)\s~s', $plain) === 1 && preg_match('~\{\}\s*\+~', $plain) !== 1)
            || preg_match('~\b(?:docker|podman)\b.*\s(?:-[A-Za-z]*d[A-Za-z]*|--detach)\s~s', $plain) === 1;
    }

    /** What to say after "runs it": the reasons of `$command`, joined, or a general one when none can be told. */
    public static function phrase(string $command): string
    {
        $phrases = array_map(static fn(string $key): string => self::PHRASES[$key], self::reasons($command));

        return $phrases === [] ? self::FALLBACK : implode(' and ', $phrases);
    }

    /**
     * What to say of a group of commands, each reason once.
     *
     * @param list<string> $commands
     */
    public static function phraseAll(array $commands): string
    {
        $keys = [];
        // the first commands tell the reasons: each is lexed again, and a file can hold thousands
        foreach (array_slice($commands, 0, self::MAX_COMMANDS) as $command) {
            foreach (self::reasons($command) as $key) {
                $keys[$key] = true;
            }
        }
        $phrases = array_map(static fn(string $key): string => self::PHRASES[$key], array_values(array_filter(array_keys(self::PHRASES), static fn(string $key): bool => isset($keys[$key]))));

        return $phrases === [] ? self::FALLBACK : implode(' or ', $phrases);
    }
}
