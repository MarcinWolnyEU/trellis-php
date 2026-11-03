<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Where a failing command does not fail the script, within one command line (no upstream file). Bash's `set -e` (manual, "The Set
 * Builtin") does not exit when the failing command is
 *
 * - part of the list after `while` or `until`, or of the test of an `if` or `elif` (`condition`);
 * - any command of an `&&` or `||` list except the one after the final `&&` or `||` (`andor`), the list is the status of the last
 *   command it ran, so a failing member is lost unless it is the last list of the last command of the step and no `||` can rescue it;
 * - any command of a pipeline but the last, unless `pipefail` is set (`pipe`);
 * - a command whose status is inverted with `!` (`negation`);
 *
 * and a compound command or function run in such a context ignores `-e` for everything inside it. A command or process
 * substitution is never a command of the line (the lexer reads it as a word). `exec` replaces the shell: the status of the step is
 * the command's, and the lines after it do not run.
 *
 * An explicit exit is not errexit: `check || exit 1` (or `|| { …; exit 1; }`) ends the script when the check fails, in any context but
 * those where the exit does not end the script or the check does not decide: inside a subshell, or a `{ … }` group that is a stage of a
 * pipeline or is run in the background (every stage of a pipeline is a subshell); when the exit is itself a stage of a pipeline or the
 * list is run in the background; when the check is negated (`! check || exit 1` exits when it passes) or never runs ({@see ListOutcomes}).
 * A condition is propagated when the branch taken on failure exits with a number ({@see ExitStatus}, the mark {@see ShellMarks::COND_OK}).
 *
 * {@see self::reasons()} gives the index of each segment that is in such a context with the reason. One pass over the segments, with
 * the parts of the line (closers, rescues) computed once: linear in the segments whatever their nesting.
 */
final class ErrexitContexts
{
    /** What a `|| …` right side that discards the failure is (`|| true`): another rule masks the list, with its own reason. */
    public const NOOP_RE = '~^(?:true|:|exit 0|wait|(?:echo|printf|set|shopt|trap|export|unset|alias|unalias|umask|readonly|declare|typeset|local)\b.*)$~s';
    /** A status from 1 to 255, plain or quoted: 256 is a status of 0. */
    private const CODE = '(?:[1-9]\d?|1\d\d|2[0-4]\d|25[0-5]|"(?:[1-9]\d?|1\d\d|2[0-4]\d|25[0-5])"|\'(?:[1-9]\d?|1\d\d|2[0-4]\d|25[0-5])\')';
    /** `exit`, `exit N`, or `exit $?` */
    private const EXIT_RE = '~^exit(?:\s+(?:' . self::CODE . '|"?\$\?"?))?$~';
    /** An `exit` with a number: a bare `exit` or `exit $?` is the status of the command before it. */
    private const SUBSHELL_EXIT_RE = '~^exit\s+' . self::CODE . '$~';
    /** The first `exit` of a group is the one that runs: what follows it never does. */
    private const ANY_EXIT_RE = '~^exit(?:\s|$)~';
    private const CAPTURE_RE = '~^[A-Za-z_]\w*="?\$(?:\?|\{\?\})"?$~';
    private const KEYWORD_RE = '~^(?:(?:if|elif|while|until|then|do|else)\s+)+~';

    /** @var array<int, int> the closer of each group opener */
    private array $closer;
    /** @var array<int, int|null> the `||` a failure of each segment falls to */
    private array $rescue;
    /** @var array<int, int|null>|null the `||` a failure of each segment falls to through the pipelines between (`a && b | c || d`) */
    private ?array $orThrough = null;
    /** @var array<int, int>|null the last segment of the pipeline each segment is a stage of */
    private ?array $pipeEnd = null;
    /** @var array<int, bool>|null whether `pipefail` is on at each segment */
    private ?array $pipefails = null;
    /** Whether the pipeline the segment before is a stage of is negated and goes on. */
    private bool $carry = false;
    /** @var list<bool> whether each group open is negated */
    private array $inverts = [];
    /** @var array{lost: array<int, true>, closers: array<int, true>, followed: array<int, true>, followedClosers: array<int, true>, reach: array<int, int>, content: array<int, int>}|null */
    private ?array $tail = null;
    /** @var array<int, true> the segments that never run */
    private array $dead;
    /** @var array<int, true>|null the segments an explicit exit on their failure ends the script for */
    private ?array $lifted = null;
    /** @var list<string|null> the context the group around the segment gives, the innermost last */
    private array $stack = [null];
    /** @var list<int|null> the opener of the innermost group around the segment whose closer an `|| exit` follows, the innermost last */
    private array $guards = [null];

    /**
     * @param list<array{text: string, op: string}> $segments
     */
    private function __construct(
        private readonly array $segments,
        private readonly bool $pipefail,
        private readonly int $mode,
        private readonly bool $propagated,
        private readonly bool $nested = false,
    ) {
        $this->closer = self::closers($segments);
        $this->rescue = self::rescues($segments);
        $this->dead = ListOutcomes::skipped($segments);
    }

    /**
     * @param list<array{text: string, op: string}> $segments
     * @param int $flags {@see ShellMarks::FLAG_MID}: the line is not the last command of its value, every `&&` list of it is lost;
     *        {@see ShellMarks::FLAG_LAST}: it is the last, its last list is the status of the step and the lists before it are lost; neither
     *        (a command read alone): `&&` and `||` lists are not judged, only their `|| exit`; {@see ShellMarks::FLAG_COND_OK}: the conditions
     *        of the line are propagated
     * @return array<int, string> segment index => `condition`, `andor`, `negation` or `pipe`
     */
    public static function reasons(array $segments, bool $pipefail, int $flags): array
    {
        $mode = ($flags & ShellMarks::FLAG_MID) !== 0 ? 1 : (($flags & ShellMarks::FLAG_LAST) !== 0 ? 2 : 0);

        return (new self($segments, $pipefail, $mode, ($flags & ShellMarks::FLAG_COND_OK) !== 0, ($flags & ShellMarks::FLAG_NESTED) !== 0))->run();
    }

    /**
     * The segments whose failure ends the script because an `|| exit N` (or an `|| { …; exit N; }`) follows them: an explicit exit is not
     * errexit, so no context takes it away, unless the exit does not end the script or the check does not decide (see the class).
     *
     * @param list<array{text: string, op: string}> $segments
     * @return list<int>
     */
    public static function explicit(array $segments, bool $capture = false): array
    {
        return array_keys((new self($segments, true, 0, $capture))->lifted());
    }

    /** @return array<int, true> */
    private function lifted(): array
    {
        return $this->lifted ??= $this->lifts();
    }

    /**
     * One pass with the isolated groups around the segment counted: an exit in one ends only that subshell.
     *
     * @return array<int, true>
     */
    private function lifts(): array
    {
        $found = [];
        $background = $this->background();
        $isolated = [];
        $inside = 0;
        foreach ($this->segments as $i => $segment) {
            if (self::closes($segment['text'])) {
                $inside -= (int) (array_pop($isolated) === true);
                continue;
            }
            if (self::opens($segment['text'])) {
                $isolated[] = $this->isolates($i);
                $inside += (int) $isolated[count($isolated) - 1];
            }
            if ($inside === 0 && $this->liftsAt($i, $background[$i])) {
                $found[$i] = true;
            }
        }

        return $found;
    }

    /** Whether an explicit exit after segment `$i` decides its failure: it runs, it is not in the background, not negated, and an `|| exit` follows. */
    private function liftsAt(int $i, bool $background): bool
    {
        return !isset($this->dead[$i]) && !$background && $this->exits($this->rescue[$i] ?? null) !== null && !$this->negated($i);
    }
    /** Whether the group opened at `$open` is a subshell: `( … )`, a stage of a pipeline or run in the background. */
    private function isolates(int $open): bool
    {
        $close = $this->closer[$open] ?? null;

        return $this->segments[$open]['text'] === '('
            || ($close !== null && in_array($this->segments[$close]['op'], ['|', '&'], true))
            || ($open > 0 && $this->segments[$open - 1]['op'] === '|');
    }

    /**
     * For each segment, whether its and-or list is run in the background (it ends with `&`): the status of the list is never seen.
     * One backward pass; a group in the list continues it after its closer.
     *
     * @return array<int, bool>
     */
    private function background(): array
    {
        $background = [];
        for ($i = count($this->segments) - 1; $i >= 0; $i--) {
            $op = $this->segments[$i]['op'];
            $next = isset($this->closer[$i + 1]) ? $this->closer[$i + 1] : $i + 1;
            $background[$i] = $op === '&' || (($op === '&&' || $op === '||' || $op === '|') && ($background[$next] ?? false));
        }

        return $background;
    }

    /** Whether the segment `$i` is negated: the first stage of its pipeline starts with `!`, which inverts the status of the pipeline. */
    private function negated(int $i): bool
    {
        $head = $i;
        while ($head > 0 && $this->segments[$head - 1]['op'] === '|') {
            $head--;
        }
        $text = preg_replace(self::KEYWORD_RE, '', $this->segments[$head]['text']) ?? '';

        return $text === '!' || str_starts_with($text, '! ');
    }

    /** @return array<int, string> */
    private function run(): array
    {
        $reasons = [];
        $region = false;
        $negated = false;
        foreach ($this->segments as $i => $segment) {
            $text = $segment['text'];
            $region = self::inCondition($region, $text);
            if (self::closes($text)) {
                // `! { a; } | check`: the pipeline goes on after the `}` and is negated as a whole
                $this->carry = (array_pop($this->inverts) ?? false) && $segment['op'] === '|';
                $this->leaveGroup();
                continue;
            }
            $bare = preg_replace(self::KEYWORD_RE, '', $text) ?? $text;
            if ($bare === '!') {
                $negated = true;
                continue;
            }
            $reason = $this->judgeNegated($i, $segment, $bare, $region, $negated);
            $negated = false;
            if ($reason !== null && !in_array($bare, ['(', '{'], true)) {
                $reasons[$i] = $reason;
            }
        }

        return $reasons;
    }

    /**
     * {@see self::judge()} with the negation of the pipeline: a leading `!` inverts the status of the whole pipeline (`! a | check` passes
     * when `check` fails), and of the group it is in front of.
     *
     * @param array{text: string, op: string} $segment
     */
    private function judgeNegated(int $i, array $segment, string $bare, bool $region, bool $negated): ?string
    {
        $inverted = $negated || $this->carry || preg_match('~^!\s~', $bare) === 1;
        $reason = $this->judge($i, $bare, $region, $inverted);
        self::opens($segment['text']) && $this->inverts[] = $inverted;
        $this->carry = $inverted && $segment['op'] === '|';

        return $reason;
    }

    private function leaveGroup(): void
    {
        count($this->stack) > 1 && array_pop($this->stack);
        count($this->guards) > 1 && array_pop($this->guards);
    }

    /** Why segment `$i` is lost: by the context of the group around it, or of its own; in a group an `|| exit` follows, by not being the one that ends it. */
    private function judge(int $i, string $bare, bool $region, bool $negated): ?string
    {
        $lift = isset($this->lifted()[$i]);
        $reason = $this->reasonAt($i, $bare, $this->contextOf($i, $bare, $region, $negated), $lift);

        return $reason ?? (!$lift && $this->unreadByGuard($i) ? 'andor' : null);
    }

    /** Whether the segment `$text` is in the condition of an `if`, `elif`, `while` or `until` (from its keyword to `then` or `do`). */
    private static function inCondition(bool $region, string $text): bool
    {
        return preg_match('~^(?:then|do)\b~', $text) !== 1 && ($region || preg_match('~^(?:if|elif|while|until)\b~', $text) === 1);
    }

    /** What the item itself is in: a place that never runs, the condition of an `if` or a `while` (unless propagated), a negation. */
    private function contextOf(int $i, string $bare, bool $region, bool $negated): ?string
    {
        if (isset($this->dead[$i])) {
            return 'dead';
        }
        if ($region) {
            return $this->propagated ? null : 'condition';
        }

        return $negated || preg_match('~^!\s~', $bare) === 1 ? 'negation' : null;
    }

    /**
     * Why segment `$i` is lost, and (when it opens a group) the context the group gives what is inside it. `$lift`: an explicit exit on
     * its failure ends the script, whatever the group around it is in.
     */
    private function reasonAt(int $i, string $bare, ?string $item, bool $lift): ?string
    {
        $outer = $lift ? null : $this->stack[count($this->stack) - 1];
        $around = $outer ?? $item;
        // what the head of a block is in (the condition of an `if`) is not what its body is in
        $group = self::opens($this->segments[$i]['text']) ? $this->openGroup($i, ShellLexer::opensBlock($this->segments[$i]['text']) ? $outer ?? $this->negation($bare) : $around) : null;

        return $around ?? ($lift ? null : ($group ?? $this->own($i, false)));
    }

    /** `negation` for the head of a block under `!` (`! for …`, `! if …`): the status of the whole compound is inverted, and so is what is in it. */
    private function negation(string $bare): ?string
    {
        return preg_match('~^!\s~', $bare) === 1 ? 'negation' : null;
    }

    /**
     * Enter the group opened at segment `$i`: what is inside it is in the context around it, or in the one its own closer gives it
     * (`{ …; } || x`, `( … ) | x`). Returns the closer's reason.
     */
    private function openGroup(int $i, ?string $around): ?string
    {
        $group = isset($this->closer[$i]) ? $this->own($this->closer[$i], true) : null;
        $this->stack[] = $around ?? $group;
        $or = isset($this->closer[$i]) ? ($this->rescue[$this->closer[$i]] ?? null) : null;
        $guarded = $or !== null && ($this->exits($or) !== null || $this->subshellClose($or) !== null);
        // the outermost group an `|| exit` follows decides: a statement after the inner group inside it loses the inner one's failure too
        $this->guards[] = $this->guards[count($this->guards) - 1] ?? ($guarded ? $i : null);

        return $group;
    }

    /**
     * Whether segment `$i` is in a group that an `|| exit N` or `|| ( … exit N )` follows (`( check; true ) || exit 1`) but is not one of the commands whose
     * status the group returns: the group is a member of a list, so errexit is ignored in it, and a command followed by another one
     * (or in a loop) is lost ({@see TailPosition}). The exit reads the group's status, not the check's.
     */
    private function unreadByGuard(int $i): bool
    {
        $guard = $this->guards[count($this->guards) - 1];
        if ($guard === null || $this->segments[$i]['text'] === '(' || $this->segments[$i]['text'] === '{') {
            return false;
        }
        $tail = $this->tail();

        // lost inside the group = some group from it down to the segment has a reason to lose it (a statement after, a loop)
        return ($tail['reach'][$i] ?? 0) >= ($tail['content'][$guard] ?? 1);
    }

    /** @return array{lost: array<int, true>, closers: array<int, true>, followed: array<int, true>, followedClosers: array<int, true>, reach: array<int, int>, content: array<int, int>} */
    private function tail(): array
    {
        return $this->tail ??= TailPosition::scan($this->segments);
    }

    /**
     * Whether the failure of the item that ends at segment `$i` (an `&&` list member with nothing to rescue it) is lost: a shell reads the
     * statements after it, so it decides the step only when none follows it, in its group and in every group around it (a loop does not
     * lose the list that ends its body: when every iteration fails, the loop does). A line that is not
     * the last of its value ({@see ShellMarks::FLAG_MID}) always loses it.
     */
    private function endsList(int $i): bool
    {
        if ($this->mode === 1) {
            return true;
        }
        $tail = $this->tail();

        return isset($tail['followed'][$i]) || isset($tail['followedClosers'][$i]);
    }
    /**
     * Why the item that ends at segment `$i` (a command, or the closer of a group) is lost, from the operator after it. A plain
     * command's pipe is judged per segment ({@see ShellMasks}, which follows `set -o pipefail` along the line); a group's here.
     */
    private function own(int $i, bool $group): ?string
    {
        $op = $this->segments[$i]['op'];
        if ($op === '|') {
            return $group ? $this->pipeReason($i) : $this->stageReason($i);
        }

        return ($op === '&&' || $op === '||') && $this->mode !== 0 ? $this->listReason($i) : null;
    }

    /**
     * Why a plain command that is a stage of a pipeline is lost: with `pipefail` the pipeline fails when the stage does, and it is one
     * member of its list, so what loses the failure of the pipeline (`a | b || true | c`, a statement after it) loses the stage's.
     * Without `pipefail` the stages before the last are lost by {@see ShellMasks}.
     */
    private function stageReason(int $i): ?string
    {
        if (!$this->pipefailAt($i) || $this->mode === 0) {
            return null;
        }
        $end = $this->pipeEnd()[$i];
        $op = $this->segments[$end]['op'];

        return $op === '&&' || $op === '||' ? $this->listReason($end) : null;
    }

    /**
     * For each segment, the last segment of the pipeline it is in (itself when it ends one).
     *
     * @return array<int, int>
     */
    private function pipeEnd(): array
    {
        if ($this->pipeEnd === null) {
            $end = [];
            for ($i = count($this->segments) - 1; $i >= 0; $i--) {
                $end[$i] = $this->segments[$i]['op'] === '|' ? ($end[$i + 1] ?? $i) : $i;
            }
            $this->pipeEnd = $end;
        }

        return $this->pipeEnd;
    }

    /**
     * For each segment with `&&` after it, the `||` its failure falls to even through pipelines (`a && b | c || d`: `d`); `rescues()` stops
     * at a pipe, which it must for the exit it lifts.
     *
     * @return array<int, int|null>
     */
    private function orThrough(): array
    {
        if ($this->orThrough === null) {
            $found = [];
            $next = null;
            for ($i = count($this->segments) - 1; $i >= 0; $i--) {
                $op = $this->segments[$i]['op'];
                $next = match (true) {
                    $op === '||' => $i,
                    $op === '&&' || $op === '|' => $next,
                    default => null,
                };
                $found[$i] = $next;
            }
            $this->orThrough = $found;
        }

        return $this->orThrough;
    }

    /**
     * `andor` for an item of a list whose failure the list loses: no `|| exit` after it, and not in the last list of the last command. A
     * subshell that always ends with a number on the right of the `||` makes the list fail with the item, and what follows its `)` decides
     * what the list does next (`( exit 1 ) && x`, `( exit 1 ) | tee`).
     */
    private function listReason(int $i): ?string
    {
        $or = $this->rescue[$i] ?? $this->orThrough()[$i] ?? null;
        if ($or === null) {
            return $this->endsList($i) ? 'andor' : null;
        }
        if ($this->exits($or) !== null || $this->discards($or)) {
            return null;
        }
        $close = $this->subshellClose($or);
        if ($close === null && !$this->fails($or + 1)) {
            return 'andor';
        }

        return $this->own($close ?? $or + 1, $close !== null);
    }

    /**
     * Whether the segment `$i` is `false` and no stage of a pipeline: it ends the list with 1, and errexit exits on it as on the check. (`! true`
     * also has a status of 1, but a negated command never triggers errexit.)
     */
    private function fails(int $i): bool
    {
        $segment = $this->segments[$i] ?? null;

        return $segment !== null && $segment['op'] !== '|' && preg_match('~^(?:(?:/usr)?/bin/false|false)$~', $segment['text']) === 1;
    }

    /** `pipe` for a group piped into something (without `pipefail`) whose status is lost; a `cs2pr` reporter after it is not a check. */
    private function pipeReason(int $i): ?string
    {
        return !$this->pipefailAt($i) && preg_match('~^(?:\S*/)?cs2pr(?:\s|$)~', $this->segments[$i + 1]['text'] ?? '') !== 1 ? 'pipe' : null;
    }

    /**
     * Whether `pipefail` is on at segment `$i`: on from the start, or turned on by a `set` of the line before it ({@see SetOptions}).
     */
    private function pipefailAt(int $i): bool
    {
        if ($this->pipefails === null) {
            $this->pipefails = [];
            $state = $this->pipefail;
            $sets = SetOptions::effects($this->segments, $this->nested);
            foreach ($this->segments as $j => $segment) {
                $state = $sets[$j]['pipefail'] ?? $state;
                $this->pipefails[$j] = $state;
            }
        }

        return $this->pipefails[$i];
    }

    /**
     * The closer of the subshell on the right of the `||` at `$or` when it always ends with a number (`( echo bad && exit 1 )`,
     * `( echo bad; exit 1 )`), else `null`: the list fails when the check does, so it is judged as one command (errexit decides, and the
     * last command of the step), not lost as a member of a list. An exit in a subshell ends only the subshell, so it is no explicit exit.
     */
    private function subshellClose(int $or): ?int
    {
        $open = $or + 1;
        $close = $this->closer[$open] ?? null;

        return $close !== null && ($this->segments[$open]['text'] ?? '') === '(' && $this->reachedExit($open, false) !== null ? $close : null;
    }

    /** Whether the right side of the `||` at `$or` discards the failure (`|| true`). */
    private function discards(int $or): bool
    {
        $next = $this->segments[$or + 1] ?? null;

        return $next !== null && preg_match(self::NOOP_RE, $next['text']) === 1 && $next['op'] !== '|';
    }

    /**
     * The index of the segment that exits non-zero as the right side of the `||` at `$or` (`|| exit 1`, `|| exit $?`, `|| { …; exit 1; }`,
     * and `|| rc=$?` when the line is propagated), or `null`. A subshell does not count: its exit ends only itself; nor does an exit that is a
     * stage of a pipeline, or a group that is.
     */
    private function exits(?int $or): ?int
    {
        $next = $or === null ? null : ($this->segments[$or + 1] ?? null);
        if ($next === null || $this->segments[$or]['op'] !== '||') {
            return null;
        }
        $bare = preg_replace(self::KEYWORD_RE, '', $next['text']) ?? $next['text'];
        if ($this->isExit($bare)) {
            return $next['op'] === '|' ? null : $or + 1;
        }

        return self::opens($bare) && $bare !== '(' ? $this->reachedExit($or + 1, true) : null;
    }

    private function isExit(string $bare): bool
    {
        return preg_match(self::EXIT_RE, $bare) === 1 || ($this->propagated && preg_match(self::CAPTURE_RE, $bare) === 1);
    }

    /**
     * The segment of the group or subshell opened at `$open` that exits with a number directly in it, reached through `;`, `&&` and
     * newlines only (`{ echo bad; exit 1; }`), or `null`. `$explicit`: it is the exit of a group that must end the script, so a bare `exit` or
     * `exit $?` counts only as the first command of the group (it is the status of the check; after another command it is that command's)
     * and a group that is a stage of a pipeline has no exit that counts; a subshell (`false`) only has to end with a number.
     */
    private function reachedExit(int $open, bool $explicit): ?int
    {
        $close = $this->closer[$open] ?? null;
        if ($explicit && $close !== null && $this->segments[$close]['op'] === '|') {
            return null;
        }
        foreach ($this->directly($open, $close ?? count($this->segments)) as $j) {
            if (preg_match(self::ANY_EXIT_RE, $this->segments[$j]['text']) === 1) {
                // the first exit ends the group (`{ exit 0; exit 1; }` ends with 0), and an exit that is a stage of a pipeline ends nothing
                return $this->exitAt($j, $explicit && $j === $open + 1);
            }
            if (!$this->carriesOn($j)) {
                return null;
            }
        }

        return null;
    }

    /** Whether the statement after segment `$j` runs for sure: after `;` or a newline, or after `&&` when `$j` has a status of 0. */
    private function carriesOn(int $j): bool
    {
        $op = $this->segments[$j]['op'];

        return $op === ';' || $op === "\n" || ($op === '&&' && ListOutcomes::succeeds($this->segments[$j]['text']));
    }

    /** `$j` when the `exit` there ends the script with a status ($first: a bare `exit` or `exit $?` counts too), else `null`. */
    private function exitAt(int $j, bool $first): ?int
    {
        $ends = preg_match($first ? self::EXIT_RE : self::SUBSHELL_EXIT_RE, $this->segments[$j]['text']) === 1;

        return $ends && $this->segments[$j]['op'] !== '|' ? $j : null;
    }

    /**
     * The segments directly in the group opened at `$open` (not in a group inside it), up to `$to`.
     *
     * @return list<int>
     */
    private function directly(int $open, int $to): array
    {
        $found = [];
        $depth = 0;
        for ($j = $open; $j < $to; $j++) {
            $depth += self::opens($this->segments[$j]['text']) ? 1 : (int) (self::closes($this->segments[$j]['text']) ? -1 : 0);
            if ($depth === 1 && $j !== $open) {
                $found[] = $j;
            }
        }

        return $found;
    }
    /**
     * For each segment, the index of the `||` that a failure of it falls to: its own operator, or the next one through `&&` operators;
     * `null` when the list ends first.
     *
     * @param list<array{text: string, op: string}> $segments
     * @return array<int, int|null>
     */
    private static function rescues(array $segments): array
    {
        $rescue = [];
        $next = null;
        for ($i = count($segments) - 1; $i >= 0; $i--) {
            $op = $segments[$i]['op'];
            $next = match (true) {
                $op === '||' => $i,
                $op === '&&' => $next,
                default => null,
            };
            $rescue[$i] = $next;
        }

        return $rescue;
    }

    /**
     * The closer of each group opener, by index.
     *
     * @param list<array{text: string, op: string}> $segments
     * @return array<int, int>
     */
    private static function closers(array $segments): array
    {
        $found = [];
        $open = [];
        foreach ($segments as $i => $segment) {
            if (self::opens($segment['text'])) {
                $open[] = $i;
            } elseif (self::closes($segment['text']) && $open !== []) {
                $found[array_pop($open)] = $i;
            }
        }

        return $found;
    }

    private static function opens(string $text): bool
    {
        return ShellLexer::opens($text);
    }

    private static function closes(string $text): bool
    {
        return ShellLexer::closes($text);
    }
}
