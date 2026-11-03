<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Which commands of a value pass their exit status on to the exit status of the script (no upstream file).
 *
 * After a `set +e`, and in a shell that goes on after a failed command (PowerShell, a POSIX shell without `-e`), the status of a
 * script is the status of its last command, so every other command is masked ({@see ShellMarks::IGNORED}, {@see ShellMarks::NOT_LAST}).
 * Unless the script says explicitly where the status goes. {@see self::propagated()} accepts exactly these forms, for a command
 * that is the only command of its logical command (any `echo`, `exit`, test or assignment may share the line), and refuses the rest:
 *
 * - `check || exit N` (`N` from 1 to 255), `check || exit` and `check || exit $?`: the tail is the whole rule;
 * - `check` and, in the next statement of the same sequence (never after `&&` or `||`, never in another compound):
 *   `exit`, `exit $?` (PowerShell: `exit $LASTEXITCODE`); `[ $? -eq 0 ] || exit …`; `if [ $? -ne 0 ]; then <echo…> exit N; fi`
 *   (PowerShell: `if ($LASTEXITCODE -ne 0) { … exit N }`, or `exit $LASTEXITCODE`; in a shell the exit of the `then` must be a
 *   number, as `$?` there is the test's);
 *   or a capture: `V=$?`, `V=${PIPESTATUS[n]}` (PowerShell: `$V = $LASTEXITCODE`), where `n` is a position of the check's pipe.
 * - a capture is accepted when `V` is then tested and exited on right after (`[ "$V" -eq 0 ] || exit 1`, `if [ $V -ne 0 ]; then
 *   exit $V; fi`), or when the first exit that no condition guards, later in the value, is `exit $V` with no assignment of `V`
 *   between (an exit inside `if [ $V -ne 0 ]` counts as unguarded for `V`; an exit under another condition, such as a waiver for an
 *   experimental job, is not seen).
 *
 * - the last command of a branch of a value that ends in `if … fi`, nothing after it but the `fi` (the status of the compound is
 *   that of the last command of the branch that ran; bash only).
 *
 * Not accepted, and so masked: `exit 0`; a capture that is not the next statement; `V` assigned again; the only unguarded exit
 * has another value; the status read in a conditional (`cmd && V=$?`); `$?` in PowerShell (a boolean); `cmd` and `bat`.
 */
final class ExitStatus
{
    /**
     * The commands whose status is passed on, by index of the logical command, with the one pipe position that is read (`null`: the
     * whole pipeline).
     *
     * @param list<string> $commands the logical commands of one value, without marks
     * @return array<int, array{only: int|null, cond?: bool}>
     */
    public static function propagated(array $commands, bool $powershell, ?CiBudget $budget = null): array
    {
        return self::analyse($commands, $powershell, $budget)['lifted'];
    }

    /**
     * {@see self::propagated()} and the logical commands that hold a check inside a compound command which is a member of a list or a pipe
     * (`done | tee`, `fi || true`, `) && x`), where errexit is ignored for everything in it, unless the check is lifted.
     *
     * @param list<string> $commands the logical commands of one value, without marks
     * @return array{lifted: array<int, array{only: int|null, cond?: bool}>, ignored: array<int, int>, piped: array<int, int>}
     */
    public static function analyse(array $commands, bool $powershell, ?CiBudget $budget = null): array
    {
        $events = StatusEvents::of($commands, $powershell, $budget);
        $reaches = self::reaches($events);
        $counts = array_count_values(array_column(array_filter($events, static fn(array $event): bool => $event['t'] === 'cmd'), 'k'));
        $found = [];
        foreach ($events as $i => $event) {
            $only = $event['t'] === 'cmd' && $counts[$event['k']] === 1 ? self::lifted($events, $i, $reaches, $powershell) : null;
            if ($only !== null) {
                $found[$event['k']] = self::entry($event, $only);
            }
        }

        return ['lifted' => $found, 'ignored' => self::ignoredIn($events, $found, 'ictx'), 'piped' => self::ignoredIn($events, $found, 'ipipe')];
    }

    /**
     * @param array<string, mixed> $event
     * @return array{only: int|null, cond?: bool}
     */
    private static function entry(array $event, int $only): array
    {
        return ['only' => $only >= 0 ? $only : null] + (isset($event['cond']) || isset($event['orCap']) ? ['cond' => true] : []);
    }

    /**
     * The logical commands with a check in a context where errexit is ignored (`$context` is `ictx`) or in a stage of a pipeline
     * (`ipipe`: lost unless the shell has `pipefail`), and that are not lifted.
     *
     * @param list<array<string, mixed>> $events
     * @param array<int, mixed> $found
     * @return array<int, int>
     */
    private static function ignoredIn(array $events, array $found, string $context): array
    {
        $ignored = [];
        foreach ($events as $event) {
            if ($event['t'] === 'cmd' && $event[$context] && !isset($found[$event['k']])) {
                $ignored[$event['k']] = $event['k'];
            }
        }

        return $ignored;
    }

    /**
     * Whether the only command of a logical command passes its status on: `-1` for the whole pipeline, the pipe position that is
     * read, or `null`. The last command of an `if` at the end of the value does too (bash).
     *
     * @param list<array<string, mixed>> $events
     * @param array<int, bool> $reaches
     */
    private static function lifted(array $events, int $i, array $reaches, bool $powershell): ?int
    {
        // inside `( … )`, $( … ) or a function body an exit ends that frame only, not the script
        if ($events[$i]['bg'] || $events[$i]['inner'] || !$events[$i]['plain']) {
            return null;
        }
        // the command is the condition of an `if`: the branch taken when it fails ends the script with a number, or it is masked
        if (isset($events[$i]['cond'])) {
            return $events[$i]['cond']['exits'] ? -1 : null;
        }

        return self::passesOn($events, $i, $reaches) ?? (!$powershell && self::endsTheValue($events, $i) ? -1 : null);
    }

    /**
     * Whether nothing follows the command at `$i` but the `fi` of the `if` compounds it is in (`if c; then a; b; fi` at the end of the
     * value): a shell exits with the status of the compound, which is the status of the last command of the branch that ran. A loop,
     * a `case` and a group close with another event, so they never qualify.
     *
     * @param list<array<string, mixed>> $events
     */
    private static function endsTheValue(array $events, int $i): bool
    {
        for ($j = $i + 1, $count = count($events); $j < $count; $j++) {
            if ($events[$j]['t'] !== 'fi') {
                return false;
            }
        }

        return true;
    }

    /**
     * For each capture (by index of its event), whether the variable it sets reaches an `exit $V` before it is assigned again or
     * the script exits some other way: one pass from the end, with the set of variables that do.
     *
     * @param list<array<string, mixed>> $events
     * @return array<int, bool>
     */
    private static function reaches(array $events): array
    {
        $reaching = [];
        $captures = [];
        for ($i = count($events) - 1; $i >= 0; $i--) {
            $event = $events[$i];
            if ($event['t'] === 'exit' && !$event['bg']) {
                $reaching = self::afterExit($reaching, $event);
            } elseif ($event['t'] === 'assign') {
                $reaching = in_array('*', $event['vars'], true) ? [] : array_diff_key($reaching, array_flip($event['vars']));
            } elseif ($event['t'] === 'cap') {
                $captures[$i] = $reaching[$event['var']] ?? false;
                unset($reaching[$event['var']]);
            }
        }

        return $captures;
    }

    /**
     * The variables that reach an exit, going backwards over `$event`: unguarded, it replaces them by its own variable (or none);
     * guarded by a test of one variable `V`, it only decides `V`.
     *
     * @param array<string, true> $reaching
     * @param array<string, mixed> $event
     * @return array<string, true>
     */
    private static function afterExit(array $reaching, array $event): array
    {
        $own = $event['arg'] === 'var' ? $event['name'] : null;
        if ($event['eff'] === null) {
            return $own !== null ? [$own => true] : [];
        }
        if (is_string($event['eff'])) {
            if ($own === $event['eff']) {
                $reaching[$own] = true;
            } else {
                unset($reaching[$event['eff']]);
            }
        }

        return $reaching;
    }

    /**
     * Whether the command at `$i` passes its status on: `-1` for the whole pipeline, the pipe position that is read, or `null`.
     *
     * @param list<array<string, mixed>> $events
     * @param array<int, bool> $reaches
     */
    private static function passesOn(array $events, int $i, array $reaches): ?int
    {
        $subject = $events[$i];
        if ($subject['tail'] !== null) {
            return -1;
        }
        $next = $events[$i + 1] ?? null;
        if ($next === null || $next['bg'] || $next['frame'] !== $subject['frame']) {
            return null;
        }
        if ($next['t'] === 'exit' && $next['arg'] === 'pipe') {
            return self::position((int) $next['name'], $subject['pipe']);
        }
        if (self::exitsRightAfter($events, $i + 1)) {
            return -1;
        }

        return $next['t'] === 'cap' ? self::captured($events, $i + 1, $subject, $reaches) : null;
    }

    /**
     * Whether the event at `$n`, the one right after a check, passes the status on: an `exit`, a test of `$?` and an exit on a failure,
     * or an `if` on `$?` whose `then` exits with a number.
     *
     * @param list<array<string, mixed>> $events
     */
    private static function exitsRightAfter(array $events, int $n): bool
    {
        $next = $events[$n];

        return match ($next['t']) {
            'exit' => $next['arg'] === 'status',
            'testexit' => $next['var'] === '?' && $next['success'] === true && in_array($next['arg'], ['status', 'nz'], true),
            'if' => $next['guard'] === '?' && self::exitsOnFailure($events, $n, null),
            default => false,
        };
    }

    /**
     * The result of {@see self::passesOn()} for a command whose status is captured by the event at `$c`.
     *
     * @param list<array<string, mixed>> $events
     * @param array<string, mixed> $subject
     * @param array<int, bool> $reaches
     */
    private static function captured(array $events, int $c, array $subject, array $reaches): ?int
    {
        $only = self::position($events[$c]['src'], $subject['pipe']);

        return $only !== null && (($reaches[$c] ?? false) || self::testedRightAfter($events, $c)) ? $only : null;
    }

    /**
     * The pipe position a capture reads: `-1` for `$?` (the whole pipeline), the position for `${PIPESTATUS[n]}`, `null` when the
     * command has no such position.
     *
     * @param '?'|int $source
     */
    private static function position(string|int $source, ?int $pipe): ?int
    {
        if ($source === '?') {
            return -1;
        }

        return $pipe === null || $source >= $pipe || $source > ShellMarks::MAX_POSITION ? null : ($pipe > 1 ? $source : -1);
    }

    /**
     * Whether the statement after the capture at `$c` tests the captured variable and exits on a failure.
     *
     * @param list<array<string, mixed>> $events
     */
    private static function testedRightAfter(array $events, int $c): bool
    {
        $var = $events[$c]['var'];
        $next = $events[$c + 1] ?? null;
        if ($next === null || $next['bg'] || $next['frame'] !== $events[$c]['frame']) {
            return false;
        }
        if ($next['t'] === 'testexit') {
            return self::testsAndExits($next, $var);
        }

        return $next['t'] === 'if' && $next['guard'] === $var && self::exitsOnFailure($events, $c + 1, $var);
    }

    /**
     * Whether `[ "$var" -eq 0 ] || exit …` exits non-zero: with a number, the status of the failed test, or the variable.
     *
     * @param array<string, mixed> $testexit
     */
    private static function testsAndExits(array $testexit, string $var): bool
    {
        return $testexit['var'] === $var && $testexit['success'] === true
            && (in_array($testexit['arg'], ['status', 'nz'], true) || $testexit['name'] === $var);
    }

    /**
     * Whether the `if` at `$i` (a test that passes at a non-zero status) has, as its whole `then`, only `echo`-like commands and an
     * `exit` with a number (or the tested variable `$var`), and no other branch.
     *
     * @param list<array<string, mixed>> $events
     */
    private static function exitsOnFailure(array $events, int $i, ?string $var): bool
    {
        if (($events[$i + 1]['t'] ?? '') !== 'then') {
            return false;
        }
        for ($j = $i + 2, $count = count($events); $j < $count; $j++) {
            if ($events[$j]['t'] === 'exit') {
                return self::exitsWith($events[$j], $var) && ($events[$j + 1]['t'] ?? '') === 'fi';
            }
            if ($events[$j]['t'] !== 'plumb') {
                return false;
            }
        }

        return false;
    }

    /**
     * Whether an `exit` inside the `then` of a failure test exits non-zero: with a number, with the tested variable, or (PowerShell:
     * `$LASTEXITCODE` is still the check's after the test; in a shell `$?` there is the test's, which passed) with the status.
     *
     * @param array<string, mixed> $exit
     */
    private static function exitsWith(array $exit, ?string $var): bool
    {
        return $exit['arg'] === 'nz'
            || ($exit['arg'] === 'status' && $exit['ps'])
            || ($exit['arg'] === 'var' && $var !== null && $exit['name'] === $var);
    }
}
