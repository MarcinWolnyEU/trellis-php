<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The statements of a value as a flat list of events, for {@see ExitStatus} (no upstream file). Nothing is evaluated: each
 * logical command of a run block is read the way a shell (or PowerShell) reads its lines, and what is not recognised is a plain
 * command (`cmd`), which breaks every "right after" that the analysis asks for.
 *
 * An event is an array with `k` (index of the logical command), `t` (type), `frame` (the id of the innermost compound it is in, -1:
 * none; the table of compounds is private and computes each flag once, when the compound opens), `inner` (that compound is, or is
 * inside, a subshell or a function body), `eff` (the one variable that guards every compound it is inside, with `then`: `null` when
 * it is inside none, `false` when it is inside a compound that guards nothing), `bg` (it is run in the background), and the fields of its type:
 *
 * - `cmd`: a command; `plain` (only `&&` and `|` join its parts), `tail` (it ends in `|| exit <non-zero>` or `|| exit $?`),
 *   `pipe` (the number of commands of its one pipeline, `null` when it has not exactly one);
 * - `plumb`: `echo`, `printf`, `:`, `true`, a `[ … ]` test: runs no check and keeps no status;
 * - `cap`: `V=$?` or `V=${PIPESTATUS[n]}` (`src`: `?` or `n`), or `$V = $LASTEXITCODE`; `var`;
 * - `assign`: anything that may change variables (`vars`, `['*']` for any);
 * - `exit`: `arg` is `status` (`exit`, `exit $?`, `exit $LASTEXITCODE`), `nz` (1 to 255), `zero`, `var` (with `name`) or `other`; `ps`: PowerShell;
 * - `testexit`: `[ $x -eq 0 ] || exit …`; `var` (`?` for the status), `success` (true when it passes at 0), `arg` as for `exit`;
 * - `if`, `then`, `else`, `fi`, `open`, `close`: the compounds; `if` has `guard` (`?` or a variable name, `null` when it is not
 *   a test that passes at a non-zero value) and a frame is opened by it and by `open`.
 */
final class StatusEvents
{
    private const DECLARE_RE = '~^(?:local|declare|typeset|export|readonly|unset|read|let|shift|getopts|mapfile|readarray|eval|source|\.|\(\()(?:\s|$)|^printf\s+-v\b~';
    private const CAPTURE_RE = '~^([A-Za-z_]\w*)=(?:"?\$\?"?|"?\$\{\?\}"?)$~';
    private const PLUMB_RE = '~^(?:echo|printf|:|true)(?:\s|$)|^(?:\[\[?|test)\s~';
    private const ASSIGN_ONLY_RE = '~^([A-Za-z_]\w*)(?:\[[^\]]*\])?\+?=(?:"[^"]*"|\'[^\']*\'|\S*)$~';
    private const PWSH_PLUMB_RE = '~^(?:Write-Output|Write-Host|echo)\b~i';

    /** The most compounds open at once in one value; past it the value is not read (a {@see CiLimitError}). */
    public const MAX_DEPTH = 256;
    /** The most events one value yields (an event is about 0.7 KB of PHP array: 20,000 are 14 MB). */
    public const MAX_EVENTS = 20_000;
    /** The work the last {@see self::of()} did: one unit per event, per frame opened or closed and per branch change. */
    public static int $work = 0;

    /** @var list<array<string, mixed>> */
    private array $events = [];
    /**
     * The compounds, by id (the order they were opened in, so a parent has the lower id): `p` parent (-1: none), `kind`, `guard`, `then`
     * (in the `then` branch), `inner` (a subshell or function body, or inside one), `eff` (see {@see self::effOf()}), `bg` (run in the
     * background), `exitThen` and `exitElse` (an `exit` with a number right in that branch of an `if`), `member` (it ends with `&&` or `||`
     * after it: a member of a list, where errexit is ignored for everything inside) and `piped` (it ends with `|`: a stage of a pipeline,
     * a subshell of its own).
     *
     * @var list<StatusFrame>
     */
    private array $table = [];
    /** @var list<int> the ids of the compounds open now, the innermost last */
    private array $open = [];
    /** Whether the next `{` opens the body of a function (`f()` on a line of its own). */
    private bool $functionNext = false;
    /** The event of the check that may be the whole condition of the `if` just opened (a statement before the `then` takes its place). */
    private ?int $condEvent = null;
    /** @var array<string, true> the functions the value defines: a call of one may assign any variable */
    private array $functions = [];

    private function __construct(private readonly bool $powershell, private readonly ?CiBudget $budget) {}

    /**
     * Each event stores the id of its innermost compound and nothing else about the nesting, so the work and the memory of a value are
     * linear in its events whatever their depth: {@see self::MAX_DEPTH} compounds open at once and {@see self::MAX_EVENTS} events, past which
     * the value is not read (the file is `unknown`).
     *
     * @param list<string> $commands the logical commands of one value, without marks
     * @return list<array<string, mixed>>
     */
    public static function of(array $commands, bool $powershell, ?CiBudget $budget = null): array
    {
        self::$work = 0;
        $parser = new self($powershell, $budget);
        $parser->functions = $powershell ? [] : ScriptNames::functions($commands);
        foreach ($commands as $k => $text) {
            if (ShellWords::exceedsCaps($text)) {
                $parser->emit($k, 'cmd', ['plain' => false, 'tail' => null, 'pipe' => null]);
            } elseif ($powershell) {
                $parser->pwsh($k, trim($text));
            } else {
                $parser->bash($k, $text);
            }
        }

        return $parser->resolved();
    }

    /**
     * The events with `bg` settled: an event is in the background when its own statement is or when a compound around it is
     * (one pass over the table, parents first).
     *
     * @return list<array<string, mixed>>
     */
    private function resolved(): array
    {
        [$background, $member, $pipe] = StatusFrame::contexts($this->table);
        foreach ($this->events as $i => $event) {
            $in = $event['frame'] >= 0;
            $event['bg'] = $event['bg'] || ($in && $background[$event['frame']]);
            $event['ictx'] = $in && $event['k'] < $member[$event['frame']];
            $event['ipipe'] = $in && $event['k'] < $pipe[$event['frame']];
            $event['inner'] = $event['inner'] || $event['ipipe'];
            $this->events[$i] = $this->settled($event);
        }

        return $this->events;
    }

    /**
     * The facts of an event that a frame settles when it closes: the `nz` tail of a group an `||` goes to, the exit of a condition.
     *
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    private function settled(array $event): array
    {
        if (isset($event['orGroup']) && isset($this->table[$event['orGroup']]) && $this->table[$event['orGroup']]->exitNz) {
            $event['tail'] = 'nz';
        }
        if (isset($event['cond']) && $event['frame'] >= 0) {
            $frame = $this->table[$event['frame']];
            $event['cond']['exits'] = $event['cond']['neg'] ? $frame->exitThen : $frame->exitElse;
        }

        return $event;
    }

    /** A check is the condition of its `if` only when the `then` comes next. */
    private function settleCondition(string $next): void
    {
        $this->condEvent !== null && $next !== 'then' && $this->events[$this->condEvent]['cond'] = null;
        $this->condEvent = null;
    }

    /** @param array<string, mixed> $extra */
    private function emit(int $k, string $type, array $extra = []): void
    {
        self::$work++;
        $this->budget?->node();
        $this->settleCondition($type);
        if (count($this->events) >= self::MAX_EVENTS) {
            throw new CiLimitError('a script has more than ' . self::MAX_EVENTS . ' statements');
        }
        $top = $this->open === [] ? -1 : $this->open[count($this->open) - 1];
        $this->events[] = ['k' => $k, 't' => $type, 'bg' => false, 'frame' => $top, 'inner' => $top >= 0 && $this->table[$top]->inner,
            'eff' => $top >= 0 ? $this->table[$top]->eff : null] + $extra;
        if ($type === 'exit' && ($extra['arg'] ?? '') === 'nz' && $top >= 0) {
            $this->table[$top]->noteExit();
        }
    }

    /**
     * The one variable that guards an event in compound `$id`, `null` when it is in none, `false` when it is in one that guards nothing:
     * a `{ … }` group is the same shell and runs unconditionally (it is transparent), a subshell or function body ends only itself
     * (`false`), and any other compound guards its events by its own test while they are in its `then`.
     */
    private function effOf(int $id): string|false|null
    {
        $frame = $this->table[$id];
        $parent = $frame->parent >= 0 ? $this->table[$frame->parent]->eff : null;
        if ($frame->kind === 'group') {
            return $parent;
        }
        $own = $frame->inner ? false : ($frame->then ? $frame->guard : false);

        return $parent === null ? $own : ($parent === $own && is_string($own) ? $own : false);
    }

    /** A compound: `$kind` is `if`, `loop`, `group` (`{ … }`, the same shell), `sub` (`( … )`, a subshell) or `fn` (a function body). */
    private function push(string|false $guard, string $kind = 'group'): void
    {
        self::$work++;
        if (count($this->open) >= self::MAX_DEPTH) {
            throw new CiLimitError('a script nests compound commands deeper than ' . self::MAX_DEPTH . ' levels');
        }
        $parent = $this->open === [] ? -1 : $this->open[count($this->open) - 1];
        $id = count($this->table);
        $this->table[] = new StatusFrame($parent, $kind, $guard, $kind === 'sub' || $kind === 'fn' || ($parent >= 0 && $this->table[$parent]->inner));
        $this->table[$id]->eff = $this->effOf($id);
        $this->open[] = $id;
    }

    /**
     * Leave the top compound; when the one that ends is run in the background (`fi &`, `) &`), nothing in it is waited for.
     */
    private function pop(bool $background = false, bool $member = false, int $line = -1, bool $piped = false): void
    {
        self::$work++;
        $id = array_pop($this->open);
        if ($id !== null) {
            $this->table[$id]->bg = $background;
            $this->table[$id]->member = $member;
            $this->table[$id]->piped = $piped;
            $this->table[$id]->closedAt = $line;
        }
    }

    private function branch(bool $then, bool $keepGuard): void
    {
        self::$work++;
        $top = $this->open === [] ? null : $this->open[count($this->open) - 1];
        if ($top !== null) {
            $this->table[$top]->guard = $keepGuard ? $this->table[$top]->guard : false;
            $this->table[$top]->then = $then;
            $this->table[$top]->eff = $this->effOf($top);
        }
    }

    // ---- bash ----------------------------------------------------------------------------------------------------

    private function bash(int $k, string $text): void
    {
        $text = $this->functionHeader($k, $text);
        $statement = [];
        foreach (ShellLexer::segments($text) as $segment) {
            // `a && { b || exit 1; }`: the group is the same shell, its exits are the script's; it is read as a statement of its own
            if ($statement !== [] && in_array($statement[count($statement) - 1]['op'], ['&&', '||'], true) && ($segment['text'] === '{' || str_starts_with($segment['text'], '{ '))) {
                $this->splitBeforeGroup($k, $statement);
                $statement = [];
            }
            $statement[] = $segment;
            if (!in_array($segment['op'], ['&&', '||', '|'], true)) {
                $this->statement($k, $statement);
                $statement = [];
            }
        }
        if ($statement !== []) {
            $this->statement($k, $statement);
        }
    }

    /**
     * Read the statement before a group that follows `&&` or `||` as a statement of its own. After `||` the check is followed by the
     * group: when the group exits with a number the check is followed by an exit (`check || { …; exit 1; }`, settled when it is read).
     *
     * @param list<array{text: string, op: string}> $statement
     */
    private function splitBeforeGroup(int $k, array $statement): void
    {
        $end = $statement[count($statement) - 1];
        $orGroup = $end['op'] === '||';
        $statement = array_slice($statement, 0, -1);
        $statement[] = ['text' => $end['text'], 'op' => ';'];
        $this->statement($k, $statement);
        $last = count($this->events) - 1;
        if ($orGroup && $last >= 0 && $this->events[$last]['t'] === 'cmd') {
            $this->events[$last]['orGroup'] = count($this->table);
        }
    }

    /**
     * A function definition (`f() {`, `function f {`, `f()` with its `{` on the next line): its body is a frame of its own, run only when
     * the function is called, and an `exit` in it ends only the call. Returns the text after the header.
     */
    private function functionHeader(int $k, string $text): string
    {
        if (preg_match('~^\s*(?:function\s+[\w:.-]+(?:\s*\(\s*\))?|[\w:.-]+\s*\(\s*\))\s*(\{)?~', $text, $m) !== 1) {
            return $text;
        }
        if (isset($m[1])) {
            $this->emit($k, 'open');
            $this->push(false, 'fn');
        } else {
            $this->functionNext = true;
        }

        return substr($text, strlen($m[0]));
    }

    /** @param list<array{text: string, op: string}> $statement */
    private function statement(int $k, array $statement): void
    {
        $background = $statement[count($statement) - 1]['op'] === '&';
        $text = $statement[0]['text'];
        while (preg_match('~^(then|do|else)(?:\s+(.*))?$~s', $text, $m) === 1) {
            $this->emit($k, $m[1] === 'else' ? 'else' : 'then');
            $this->branch($m[1] !== 'else', $m[1] === 'then');
            $text = trim($m[2] ?? '');
        }
        $statement[0] = ['text' => $text, 'op' => $statement[0]['op']];
        if ($text === '' && count($statement) === 1) {
            return;
        }
        if (!$this->compound($k, $statement, $text)) {
            $this->classify($k, $statement, $background);
        }
    }

    /**
     * Whether the statement is a compound keyword (`if`, `fi`, `{`, …), with its events emitted.
     *
     * @param list<array{text: string, op: string}> $statement
     */
    private function compound(int $k, array $statement, string $text): bool
    {
        return $this->conditional($k, $statement, $text) || $this->opening($k, $statement, $text) || $this->closing($k, $statement, $text);
    }

    /** @param list<array{text: string, op: string}> $statement */
    private function conditional(int $k, array $statement, string $text): bool
    {
        if (preg_match('~^(if|elif)\s+(.*)$~s', $text, $m) !== 1) {
            return false;
        }
        if ($m[1] === 'elif') {
            $this->emit($k, 'else');
            $this->branch(false, false);
        } else {
            $this->openIf($k, count($statement) === 1 ? StatusTests::failureGuard($m[2]) : null, false);
            if (count($statement) === 1) {
                $this->conditionEvent($k, $m[2]);
            }
        }

        return true;
    }

    /**
     * The command that is the whole condition of an `if` (`if check`, `if ! check`): an event of its own, with the negation, and (settled
     * once the `if` is read) whether the branch taken when it fails exits with a number. A test, an assignment or an exit is no check.
     */
    private function conditionEvent(int $k, string $condition): void
    {
        $text = trim($condition);
        $negated = preg_match('~^!\s+(.+)$~s', $text, $m) === 1;
        $text = $negated ? trim($m[1]) : $text;
        if ($text === '' || preg_match(self::PLUMB_RE, $text) === 1 || preg_match(self::DECLARE_RE, $text) === 1 || preg_match(self::ASSIGN_ONLY_RE, $text) === 1 || preg_match('~^exit(?:\s|$)~', $text) === 1) {
            return;
        }
        $this->emit($k, 'cmd', ['plain' => true, 'tail' => null, 'pipe' => 1, 'cond' => ['neg' => $negated, 'exits' => false]]);
        $this->condEvent = count($this->events) - 1;
    }

    /** An `if` with the test `$guard` passes at a non-zero value for (`null`: no such test); `$then` also enters its `then`. */
    private function openIf(int $k, ?string $guard, bool $then): void
    {
        $this->emit($k, 'if', ['guard' => $guard]);
        $this->push($guard ?? false, 'if');
        if ($then) {
            $this->emit($k, 'then');
            $this->branch(true, true);
        }
    }

    /** @param list<array{text: string, op: string}> $statement */
    private function opening(int $k, array $statement, string $text): bool
    {
        if (preg_match('~^(while|until|for|case|select)\b~', $text) !== 1 && !in_array($text, ['(', '{'], true) && !str_starts_with($text, '{ ')) {
            return false;
        }
        $this->emit($k, 'open');
        $this->push(false, $this->kindOfOpening($text));
        $this->noteWrites($k, [['text' => $text, 'op' => '']]);
        if (str_starts_with($text, '{ ')) {
            $statement[0] = ['text' => trim(substr($text, 2)), 'op' => $statement[0]['op']];
            $this->classify($k, $statement, false);
        }

        return true;
    }

    /** The kind of frame an opening statement starts: a subshell `(`, the body of a function whose header came before, a loop, a group. */
    private function kindOfOpening(string $text): string
    {
        $function = $this->functionNext && ($text === '{' || str_starts_with($text, '{ '));
        $this->functionNext = false;

        return match (true) {
            $text === '(' => 'sub',
            $function => 'fn',
            $text === '{' || str_starts_with($text, '{ ') => 'group',
            default => 'loop',
        };
    }

    /** @param list<array{text: string, op: string}> $statement */
    private function closing(int $k, array $statement, string $text): bool
    {
        if (preg_match('~^(?:fi|done|esac)\b~', $text) !== 1 && !in_array($text, [')', '}'], true) && !str_starts_with($text, '} ')) {
            return false;
        }
        $this->emit($k, str_starts_with($text, 'fi') ? 'fi' : 'close');
        $this->pop($statement[count($statement) - 1]['op'] === '&', array_intersect(array_column($statement, 'op'), ['&&', '||']) !== [], $k, $statement[0]['op'] === '|');
        if (count($statement) > 1) {
            // what follows the closer in the same list (`} && echo ok`): a command, or only commands that run no check
            $rest = array_filter(array_slice($statement, 1), static fn(array $segment): bool => preg_match(self::PLUMB_RE, $segment['text']) !== 1);
            $rest === [] ? $this->emit($k, 'plumb') : $this->emit($k, 'cmd', ['plain' => false, 'tail' => null, 'pipe' => null]);
        }

        return true;
    }

    /**
     * @param list<array{text: string, op: string}> $statement
     */
    private function classify(int $k, array $statement, bool $background): void
    {
        $count = count($statement);
        if ($count === 1) {
            $this->simple($k, $statement[0]['text'], $background);
        } elseif ($count === 2 && $statement[0]['op'] === '||' && preg_match(self::CAPTURE_RE, $statement[1]['text'], $m) === 1) {
            $this->orCapture($k, $statement[0], $m[1]);
        } else {
            $this->noteWrites($k, $statement);
            $this->withTail($k, $statement, $background);
        }
    }

    /** @param list<array{text: string, op: string}> $statement a write the analysis does not read may change any variable: no capture before it is trusted */
    private function noteWrites(int $k, array $statement): void
    {
        foreach ($statement as $segment) {
            if (StatusTests::writes($segment['text']) || ($this->functions !== [] && ScriptNames::calls($segment['text'], $this->functions))) {
                $this->emit($k, 'assign', ['vars' => ['*']]);
                break;
            }
        }
    }

    /**
     * A statement that may end in `|| exit N`: a test of a status with the exit (`[ $rc -ne 0 ] || exit 1`) is one event, any other
     * statement is a command whose tail is the exit.
     *
     * @param list<array{text: string, op: string}> $statement
     */
    private function withTail(int $k, array $statement, bool $background): void
    {
        $count = count($statement);
        $tail = $this->exitTail($statement);
        $test = $count === 2 && $tail !== null ? StatusTests::read($statement[0]['text']) : null;
        if ($test !== null && $tail !== null) {
            $this->emit($k, 'testexit', ['var' => $test['var'], 'success' => $test['success'], 'arg' => $tail['arg'], 'name' => $tail['var']]);
        } else {
            $this->emitCommand($k, array_slice($statement, 0, $tail !== null ? $count - 1 : $count), $tail['arg'] ?? '', $background);
        }
    }

    /**
     * `check || rc=$?`: the status is captured when the check fails (the exit that reads it is judged by {@see ExitStatus}).
     *
     * @param array{text: string, op: string} $check
     */
    private function orCapture(int $k, array $check, string $variable): void
    {
        $this->emitCommand($k, [$check], '', false);
        $this->events[count($this->events) - 1]['orCap'] = true;
        $this->emit($k, 'cap', ['var' => $variable, 'src' => '?']);
    }

    /**
     * The `cmd` event of the parts of a statement before its `|| exit` (`$tailArg`: the argument of that exit, or `''`).
     *
     * @param list<array{text: string, op: string}> $head
     */
    private function emitCommand(int $k, array $head, string $tailArg, bool $background): void
    {
        $ops = array_map(static fn(array $segment): string => $segment['op'], array_slice($head, 0, -1));
        $nested = array_filter(array_slice($head, 1), static fn(array $segment): bool => preg_match('~^[{(]~', $segment['text']) === 1) !== [];
        $plain = array_diff($ops, ['&&', '|']) === [] && !$background && !$nested;
        $this->emit($k, 'cmd', [
            'plain' => $plain,
            'tail' => in_array($tailArg, ['nz', 'status'], true) ? $tailArg : null,
            'pipe' => $plain && array_diff($ops, ['|']) === [] ? count($head) : null,
        ]);
        $this->events[count($this->events) - 1]['bg'] = $background;
    }

    /**
     * The argument of the `exit` that ends the statement after a `||` (`a || exit 1`), or `null`.
     *
     * @param list<array{text: string, op: string}> $statement
     * @return array{arg: string, var: string|null}|null
     */
    private function exitTail(array $statement): ?array
    {
        $last = array_pop($statement);
        $before = array_pop($statement);

        return $last !== null && $before !== null && $before['op'] === '||' && preg_match('~^exit(?:\s|$)~', $last['text']) === 1 ? $this->exitArg(substr($last['text'], 4)) : null;
    }

    private function simple(int $k, string $text, bool $background): void
    {
        if ($background) {
            $this->emit($k, 'cmd', ['plain' => false, 'tail' => null, 'pipe' => null]);
            $this->events[count($this->events) - 1]['bg'] = true;

            return;
        }
        if (preg_match('~^exit(?:\s|$)~', $text) === 1) {
            $this->emitExit($k, $text);
        } elseif (preg_match('~^exec\s+[^\s<>0-9&]~', $text) === 1) {
            // exec replaces the shell: the status of the script is the command's, and the lines after it never run
            $this->emit($k, 'cmd', ['plain' => true, 'tail' => 'status', 'pipe' => 1]);
        } elseif (!$this->variable($k, $text)) {
            $this->noteWrites($k, [['text' => $text, 'op' => '']]);
            preg_match(self::PLUMB_RE, $text) === 1 ? $this->emit($k, 'plumb') : $this->emit($k, 'cmd', ['plain' => true, 'tail' => null, 'pipe' => 1]);
        }
    }

    /** Whether `$text` sets variables (a capture of a status, an assignment, `declare`), with its event emitted. */
    private function variable(int $k, string $text): bool
    {
        $event = match (true) {
            preg_match(self::CAPTURE_RE, $text, $m) === 1 => ['cap', ['var' => $m[1], 'src' => '?']],
            preg_match('~^([A-Za-z_]\w*)="?\$\{PIPESTATUS\[(\d+)\]\}"?$~', $text, $m) === 1 => ['cap', ['var' => $m[1], 'src' => (int) $m[2]]],
            preg_match(self::DECLARE_RE, $text) === 1 => ['assign', ['vars' => ['*']]],
            preg_match(self::ASSIGN_ONLY_RE, $text, $m) === 1 => ['assign', ['vars' => [$m[1]]]],
            default => null,
        };
        if ($event !== null) {
            $this->emit($k, $event[0], $event[1]);
        }

        return $event !== null;
    }

    /** The `exit` event of the statement `$text` (it starts with `exit`). */
    private function emitExit(int $k, string $text): void
    {
        $arg = $this->exitArg(substr($text, 4));
        $this->emit($k, 'exit', ['arg' => $arg['arg'], 'name' => $arg['var'], 'ps' => $this->powershell]);
    }

    /**
     * What the argument of an `exit` is, `$rest` being the text after `exit`.
     *
     * @return array{arg: string, var: string|null}
     */
    private function exitArg(string $rest): array
    {
        $arg = trim($rest);
        if ($arg === '') {
            return self::kind($this->powershell ? 'zero' : 'status');
        }
        if (preg_match('~^(["\']?)(\d+)\1$~', $arg, $number) === 1) {
            return self::kind((int) $number[2] >= 1 && (int) $number[2] <= 255 ? 'nz' : 'zero');
        }

        return $this->variableArg($arg);
    }

    /** @return array{arg: string, var: string|null} */
    private function variableArg(string $arg): array
    {
        if (!$this->powershell && preg_match('~^"?\$\{PIPESTATUS\[(\d+)\]\}"?$~', $arg, $m) === 1) {
            return ['arg' => 'pipe', 'var' => $m[1]];
        }
        if (!$this->powershell && preg_match('~^"?\$(?:\?|\{\?\})"?$~', $arg) === 1) {
            return self::kind('status');
        }
        if (preg_match($this->powershell ? '~^\$(\w+)$~' : '~^"?\$\{?([A-Za-z_]\w*)\}?"?$~', $arg, $m) !== 1) {
            return self::kind('other');
        }

        return $this->powershell && strcasecmp($m[1], 'LASTEXITCODE') === 0 ? self::kind('status') : ['arg' => 'var', 'var' => $m[1]];
    }

    /** @return array{arg: string, var: string|null} */
    private static function kind(string $arg): array
    {
        return ['arg' => $arg, 'var' => null];
    }

    // ---- PowerShell ----------------------------------------------------------------------------------------------

    private function pwsh(int $k, string $line): void
    {
        if (preg_match('~^if\s*\((.*)\)\s*\{(.*)\}$~s', $line, $m) === 1) {
            $this->openIf($k, StatusTests::pwshGuard($m[1]), true);
            foreach (explode(';', $m[2]) as $inner) {
                $this->pwshStatement($k, trim($inner));
            }
            $this->emit($k, 'fi');
            $this->pop();
        } elseif (preg_match('~^if\s*\((.*)\)\s*\{$~s', $line, $m) === 1) {
            $this->openIf($k, StatusTests::pwshGuard($m[1]), true);
        } elseif (preg_match('~^\}\s*else\s*\{$~', $line) === 1) {
            $this->emit($k, 'else');
            $this->branch(false, false);
        } elseif ($line === '}') {
            $this->emit($k, 'fi');
            $this->pop();
        } elseif (str_contains($line, ';')) {
            $this->emit($k, 'cmd', ['plain' => false, 'tail' => null, 'pipe' => null]);
        } else {
            $this->pwshStatement($k, $line);
        }
    }

    /** Whether `$text` sets a variable (`$rc = $LASTEXITCODE` captures a status), with its event emitted. */
    private function pwshVariable(int $k, string $text): bool
    {
        if (preg_match('~^(?:\[\w+\])?\$(\w+)\s*=\s*\$LASTEXITCODE$~i', $text, $m) === 1) {
            $this->emit($k, 'cap', ['var' => $m[1], 'src' => '?']);
        } elseif (preg_match('~^(?:\[\w+\])?\$(\w+)\s*[-+*/]?=~', $text, $m) === 1) {
            $this->emit($k, 'assign', ['vars' => [$m[1]]]);
        } else {
            return false;
        }

        return true;
    }

    private function pwshStatement(int $k, string $text): void
    {
        $braces = substr_count($text, '{') - substr_count($text, '}');
        if ($text === '') {
            return;
        }
        if (preg_match('~^(?:function\s+\S+\s*|\$\w+\s*=\s*)\{.*\}$~is', $text) === 1) {
            // a function or a script block defined on one line: it runs when it is called, which is not followed
            $this->emit($k, 'cmd', ['plain' => false, 'tail' => null, 'pipe' => null]);
        } elseif ($braces !== 0) {
            $this->emit($k, $braces > 0 ? 'open' : 'close');
            $braces > 0 ? $this->push(false, StatusTests::pwshKind($text)) : $this->pop();
        } elseif (preg_match('~^exit(?:\s|$)~', $text) === 1) {
            $this->emitExit($k, $text);
        } elseif ($this->pwshVariable($k, $text)) {
            return;
        } elseif (preg_match(self::PWSH_PLUMB_RE, $text) === 1) {
            $this->emit($k, 'plumb');
        } elseif (preg_match('~^(.*\S)\s*\|\|\s*exit\s+([1-9]\d{0,2})\s*$~', $text, $m) === 1) {
            $this->emitCommand($k, [['text' => $m[1], 'op' => '']], 'nz', false);
        } else {
            $this->emit($k, 'cmd', ['plain' => true, 'tail' => null, 'pipe' => 1]);
        }
    }
}
