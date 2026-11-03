<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The positions in which a script is credited, as an allow-list; any other shape of the script makes nothing in it credited (no upstream
 * file; round 19). Rounds 16 to 18 modelled bash construct by construct, and every fresh seed of the fuzz found one more combination whose
 * model was wrong. This class reads the stream of segments ({@see ShellLexer}) once and answers whether every check of the script is where
 * its failure is the status of a plain statement; a script with one that is not reads `configured` (the commands get the
 * {@see ShellMarks::DEAD} mark, {@see ScriptFlow}), never `structurally-wired`. A check is credited only
 *
 * - where it always runs: not after `&&` or `||` unless the left side cannot decide (`cd`, `echo`, a constant of status 0), not in a loop,
 *   a `case` arm or an `if` branch (unless every branch of an `if` that has an `else` runs the same checks), not after a conditional `exit`
 *   or `return` that may leave with 0; the right of an `&&` that ends the script is the status of the script and is credited;
 * - in a group or subshell that is a member of a list or a pipe only when its status is that of its last command: `&&`- and `|`-joined
 *   statements, or no check before the last (`( cd x && check ) || exit 1`, `{ true; check; } || exit 1`); a block never is; a group that
 *   spans lines and ends a pipe is not read;
 * - as the right of `||` only as a retry of a check the group or simple statement on the left ran (`( a | b ) || a`);
 * - in a script without a constant test (`if false`, `while true`, `if echo x`), a negated compound, a literal `case`, an exit the model
 *   does not read (`x=1 exit 0`, `builtin exit`, `eval`, `exec >log true`, `set -n`), `$'…'`, an array that holds words, a function named
 *   like a builtin, or `sh -c` bodies that break these rules.
 *
 * One pass over the segments with a stack of {@see DoubtFrame}s: linear. The first doubt ends the reading.
 */
final class ScriptDoubts
{
    /** The deepest group read; a script that nests deeper is in doubt. */
    private const MAX_DEPTH = 256;
    /** How many `sh -c` bodies inside one another are read. */
    private const MAX_NESTING = 8;
    /** The commands with a status the analysis knows ({@see ListOutcomes}), and the ones that end a test. */
    private const KNOWN = ['true' => 1, 'false' => 1, ':' => 1, 'echo' => 1, 'printf' => 1, 'set' => 1, 'shopt' => 1, 'trap' => 1, 'export' => 1, 'unset' => 1,
        'alias' => 1, 'unalias' => 1, 'umask' => 1, 'readonly' => 1, 'declare' => 1, 'typeset' => 1, 'local' => 1, 'wait' => 1];
    /** The frame an opener opens, by its word; any other opener is a block. */
    private const KINDS = ['(' => 'sub', '{' => 'brace', 'case' => 'case'];
    /** The operators that continue a list. */
    private const LIST_JOINS = ['&&' => 1, '||' => 1, '|' => 1];
    /** The commands that end the script or a function. */
    private const LEAVES = ['exit' => 1, 'return' => 1, 'logout' => 1, 'exec' => 1];
    private const BODY_KEYWORDS_RE = '~^(?:(?:then|do|else)\s+)+~';
    private const BLOCK_RE = '~^(if|for|while|until|select|case)(?:\s|$)~';
    private const NEGATED_COMPOUND_RE = '~^(?:(?:if|elif|while|until)\s+)?!\s*(?:[({]|(?:if|for|while|until|select|case)(?:\s|$))~';
    /** `case word in` over a literal word: the arm taken is known, but not by this reading. */
    private const LITERAL_CASE_RE = '~^case\s+(?:[\w.,:@%+=/-]+|"[^"$`\\\\*?\[]*"|\'[^\']*\')\s+in(?:\s|$)~';
    /** A command substitution that holds a `case` or a line break: the lexer splits it at the `;`, the `;;` and the arm `)`, and what is inside is read as statements of the script. */
    private const SPLIT_SUBSTITUTION_RE = '~(?:\$\(|`)[^)`]*(?:
|\bcase\s|;;)~';
    /** An array assignment that opens with a space or a newline (`arr=( check )`): the words in it are data, and the word reader sees a command. */
    private const ARRAY_RE = '~^[A-Za-z_]\w*(?:\[[^\]]*\])?\+?=\(\s~';
    /** The assignments in front of a command (`x=1 exit 0`). */
    private const ASSIGNMENTS_RE = '~^(?:[A-Za-z_]\w*(?:\[[^\]]*\])?\+?=(?:"[^"]*"|\'[^\']*\'|\S*)\s+)+~';
    /** `exec` with a redirect and then a command (`exec >log true`), `set -n` and `set -o noexec`: nothing after them runs as it reads. */
    private const REDIRECTED_EXEC_RE = '~^exec\s+(?:[0-9]*[<>]&?\s*\S+\s+)+(?![0-9]*[<>&])\S|^set\s+(?:\S+\s+)*?(?:-[A-Za-z]*n[A-Za-z]*|-o\s+noexec)(?:\s|$)~';
    /** The builtins the analysis reads by name: a function of that name is not the builtin. */
    private const SHADOWABLE = ['exit' => 1, 'return' => 1, 'logout' => 1, 'exec' => 1, 'eval' => 1, 'command' => 1, 'builtin' => 1, 'test' => 1, '[' => 1, 'cd' => 1, 'source' => 1, '.' => 1];

    /** @var array<int, DoubtFrame> the open frames, the script first */
    private array $stack;
    /** Whether a conditional `exit` or `return` that may leave with status 0 has been read: a check read after it may never run. */
    private bool $mayLeave = false;
    /** @var array<string, true> the kinds of the checks of the group or subshell that the last `||` follows */
    private array $retry = [];
    private string $lastMember = '';
    /** The last closer was a stage of a pipeline: the pipeline must not end in an `&&` or `||` list. */
    private bool $pipeStage = false;
    private bool $doubt = false;
    /** Whether the segment being read opens the body of a function. */
    private bool $fn = false;
    private OpaqueGuards $guards;
    /** The line being read. */
    private int $line = 0;
    /** Whether the statement last read is conditional only because of an `&&` at the top of the script. */
    private bool $andOnly = false;
    /** Whether the statement last read is skipped by the status of the one before it (`false && x`, `true || x`). */
    private bool $skipped = false;
    /** A check that runs only after an `&&` was read at the top of the script: nothing may follow its list, or its failure is lost to the next statement. */
    private bool $pending = false;

    /**
     * @param array<string, true> $names the functions the script defines
     * @param bool $conditional the script is the body of a `sh -c` that may not run
     * @param int $depth how many `sh -c` bodies the script is in
     */
    public function __construct(private readonly array $names = [], bool $conditional = false, private readonly int $depth = 0)
    {
        $this->stack = [new DoubtFrame('top')];
        $this->guards = new OpaqueGuards();
        $this->stack[0]->ctx = $conditional;
        foreach ($this->names as $name => $_) {
            $this->doubt = $this->doubt || isset(self::KNOWN[(string) $name]) || isset(self::SHADOWABLE[(string) $name]);
        }
    }

    /** Whether a shape that is not plain has been read. */
    public function doubtful(): bool
    {
        return $this->doubt;
    }

    /**
     * Read the segments of the next line of the script.
     *
     * @param list<array{text: string, op: string, fn?: string}> $segments
     */
    public function feed(array $segments): void
    {
        $this->line++;
        foreach ($segments as $segment) {
            if ($this->doubt) {
                return;
            }
            $this->fn = isset($segment['fn']);
            $this->segment($segment['text'], $segment['op']);
        }
    }

    private function segment(string $text, string $op): void
    {
        // the lexer leaves `{ {` and `{ cmd` after another `{` in one segment: the group opens, and the rest is read as a segment
        if (preg_match('~^\{\s+(\S.*)$~s', $text, $m) === 1) {
            $this->open('{');
            $this->segment($m[1], $op);

            return;
        }
        $bare = preg_replace(self::BODY_KEYWORDS_RE, '', $text) ?? $text;
        $this->afterPipeStage($bare, $op);
        $this->branch($text);
        if ($this->suspect($text, $bare)) {
            $this->doubt = true;

            return;
        }
        if ($bare === ')' && $this->stack[array_key_last($this->stack) ?? 0]->kind === 'case') {
            return;
        }
        $this->dispatch($bare, $op);
        $this->lastMember = $bare === '' ? $this->lastMember : (preg_replace('~^(?:(?:if|elif|while|until)\s+)+~', '', $bare) ?? $bare);
        $this->join($op);
    }

    /** An `else` or `elif` starts a new branch of the `if` that is open. */
    private function branch(string $text): void
    {
        $frame = $this->stack[array_key_last($this->stack) ?? 0];
        if ($frame->branching && preg_match('~^(else|elif)(?:\s|$)~', $text, $m) === 1) {
            $frame->branches[] = [];
            $frame->hasElse = $frame->hasElse || $m[1] === 'else';
        }
    }

    /** The pipeline a compound is a stage of ends in `&&` or `||`, or goes on in a compound: its status is not followed. */
    private function afterPipeStage(string $bare, string $op): void
    {
        if ($this->pipeStage) {
            $this->pipeStage = $op === '|';
            $this->doubt = $this->doubt || $op === '&&' || $op === '||' || ShellLexer::opens($bare) || ShellLexer::closes($bare);
        }
    }

    /** Whether a segment is a shape that is not followed: a `then` or `do` after a constant test, a negated compound, `$'…'`, an opaque exit. */
    private function suspect(string $text, string $bare): bool
    {
        return (preg_match('~^(?:then|do)(?:\s|$)~', $text) === 1 && self::known($this->lastMember))
            || $bare === '!' || preg_match(self::NEGATED_COMPOUND_RE, $bare) === 1 || preg_match(self::SPLIT_SUBSTITUTION_RE, $bare) === 1 || preg_match('~(?:^|\s)!\s*!~', $bare) === 1 || str_contains($bare, "$'") || self::opaque($bare);
    }

    /** A closer, an opener, an `elif` or a statement. */
    private function dispatch(string $bare, string $op): void
    {
        if (ShellLexer::closes($bare) || preg_match('~^esac(?:\s|$)~', $bare) === 1) {
            $this->close($bare, $op);
        } elseif ($bare === '(' || $bare === '{' || preg_match(self::BLOCK_RE, $bare, $m) === 1 || ShellLexer::opens($bare)) {
            $this->open($m[1] ?? $bare, $bare);
        } elseif (str_starts_with($bare, 'elif')) {
            $this->lastMember = trim(substr($bare, 4));
            $this->instance($this->lastMember, true);
        } else {
            $this->simple($bare, $op);
        }
    }

    /** The operator that follows a segment joins it to the next one in the frame it is in. */
    private function join(string $op): void
    {
        $top = array_key_last($this->stack) ?? 0;
        $this->stack[$top]->join = $op;
    }

    /** A segment that is no opener and no closer: a statement of the frame. */
    private function simple(string $text, string $op): void
    {
        $top = array_key_last($this->stack) ?? 0;
        $this->joinStatement($top);
        $this->stack[$top]->texts[] = $text;
        $conditional = $this->classify($top, $text, $op);
        $frame = $this->stack[$top];
        if ($this->skipped) {
            return;
        }
        $judged = $conditional && !$this->inBranch($frame, $text);
        $this->instance($text, $judged, $judged && $this->andOnly);
        $this->retry = $op === '||' && $frame->join !== '|' ? $this->retryOf($text) : [];
        $this->shellBody($text, $judged);
        // a conditional `exit` or `return` that may leave with 0 (`check || exit 0`, `exit $?`, a bare `exit`), or one in a group that no guard
        // decides (`{ { exit 0; }; check; }`: the nested group is not followed): what follows may never run
        $this->mayLeave = $this->mayLeave || (($conditional || self::unguardedGroup($frame)) && self::mayLeave($text));
    }

    /**
     * The kinds a statement on the left of a `||` ran, for the retry on its right; none when it is negated.
     *
     * @return array<string, true>
     */
    private function retryOf(string $text): array
    {
        return str_starts_with($text, '!') ? [] : array_fill_keys($this->checksIn($text), true);
    }

    /** Whether the statement runs only if something else decided so, and what it leaves behind for the next one: whether it is harmless, its known status. */
    private function classify(int $top, string $text, string $op): bool
    {
        $conditional = $this->conditional($top);
        $status = $conditional ? '' : self::statusOf($text);
        // a statement of its own that stops the script under `errexit`: `false`, or a test that is no guard (it is false, whatever it tests)
        $this->doubt = $this->doubt || (!$conditional && !isset(self::LIST_JOINS[$op]) && ($status === 'nz' || $this->guards->isDeterministicTest($text)));
        $guard = !$conditional && $this->guards->isTest($text);
        $this->stack[$top]->guard = $guard;
        $this->stack[$top]->safe = $guard || (!$conditional && self::harmless($text));
        $this->stack[$top]->status = $status;
        $this->guards->track($text, $this->stack[$top]->afterGuard || $this->stack[$top]->guarded);

        return $conditional;
    }

    /**
     * Whether the statement is one of a branch of an `if` that runs when its statement does, and not otherwise conditional: its checks are
     * kept for the branch, and the branches are judged together when the `if` closes ({@see self::branchesAgree()}).
     */
    private function inBranch(DoubtFrame $frame, string $text): bool
    {
        if (!$frame->branching || $frame->cond || $this->mayLeave) {
            return false;
        }
        foreach ($this->checksIn($text) as $kind) {
            $frame->branches[array_key_last($frame->branches) ?? 0][$kind] = true;
        }

        return true;
    }

    /**
     * The script a `sh -c '…'` (or `bash -ec`, `dash`, `zsh`, `ksh`) starts is read like the script around it, as a part that runs only when
     * the statement does; a body that cannot be taken out of its quotes, or that nests too deep, is in doubt when it holds a check.
     */
    private function shellBody(string $text, bool $conditional): void
    {
        if (preg_match('~(?:^|\s|/)(?:sh|bash|dash|zsh|ksh)\s~', $text) !== 1 || preg_match('~\s-[A-Za-z]*c~', $text) !== 1) {
            return;
        }
        if (preg_match('~\s-[A-Za-z]*c[A-Za-z]*\s+(?:[-+]\S+\s+)*(["\'])(.*)\1~s', $text, $m) !== 1) {
            $this->doubt = $this->doubt || Shell::recognizeChecks($text) !== [];

            return;
        }
        if ($this->depth >= self::MAX_NESTING) {
            $this->doubt = true;

            return;
        }
        $body = $m[1] === '"' ? str_replace(['\\"', '\\\\'], ['"', '\\'], $m[2]) : $m[2];
        $inner = new self($this->names, $conditional, $this->depth + 1);
        $inner->feed(ShellLexer::segments($body));
        $this->doubt = $this->doubt || $inner->doubtful();
    }

    /**
     * Whether the statement being read runs only if something else decided so: it follows an `&&` or `||` (or a pipeline stage of such a
     * statement), or its group, block or arm does. Only a statement that always runs is credited: the one after `check || exit 0`, the
     * body of an `if`, a loop or a `case`, and the right of `a && check` are not.
     */
    private function conditional(int $top): bool
    {
        $frame = $this->stack[$top];
        $join = $frame->join;
        // `false && x` and `true || x` skip `x` ({@see ListOutcomes} reads that); `false || x` always runs it
        $this->skipped = ($join === '&&' && $frame->status === 'nz') || ($join === '||' && $frame->status === '0');
        $joined = !$this->skipped && self::joins($frame);
        $this->andOnly = $top === 0 && self::onlyAnd($frame);
        self::leave($frame, $join, $joined);

        return $joined || $frame->ctx;
    }

    /** What the statement leaves behind in its frame for the next one: its list, its condition, and whether it follows an opaque guard. */
    private static function leave(DoubtFrame $frame, string $join, bool $joined): void
    {
        $frame->or = isset(self::LIST_JOINS[$join]) && ($frame->or || $join === '||');
        $frame->cond = $joined;
        $frame->safe = false;
        $frame->afterGuard = ($join === '&&' || $join === '||') && $frame->guard;
        $frame->guard = false;
    }

    /** Whether the operator before the statement makes it depend on the statement before it: `||` (unless that is `false`), `&&` after a left that can fail, a stage of such a pipeline. */
    private static function joins(DoubtFrame $frame): bool
    {
        return match ($frame->join) {
            '||' => $frame->status !== 'nz' && !$frame->guard,
            '&&' => !$frame->safe,
            '|' => $frame->cond,
            default => false,
        };
    }

    /**
     * Whether the statement is conditional only because of an `&&` after a left side that can fail, in a list of `&&` and `|` (no `||`) at the
     * top of a script that does not itself run conditionally: what follows its list decides ({@see self::$pending}).
     *
     * @param DoubtFrame $frame the frame before the statement
     */
    private static function onlyAnd(DoubtFrame $frame): bool
    {
        return $frame->join === '&&' && !$frame->safe && !$frame->ctx && !$frame->or;
    }

    /**
     * Record the checks of a segment: a check that does not always run, or that follows an exit that may leave the script with 0, is a shape
     * whose status is not followed (the generator's `check && check`, `! check || check`, `if check; then check; fi`, `x || check`).
     */
    private function instance(string $text, bool $conditional, bool $tail = false): void
    {
        if (!$conditional && !$this->mayLeave) {
            return;
        }
        $kinds = $this->checksIn($text);
        if ($kinds === []) {
            return;
        }
        if ($tail && !$this->mayLeave) {
            // `a && check` ends the script (or the body) if nothing follows it: the status of the list is the status of the script
            $this->pending = true;

            return;
        }
        // the check a group or subshell on the left of the `||` ran: a retry (`(a | b) || a`) is not a second, lost one
        $this->doubt = $this->doubt || $this->mayLeave || array_diff($kinds, array_keys($this->retry)) !== [] || $this->retry === [];
    }

    /**
     * The kinds of the checks of a segment (a negated one included); a segment over the caps is in doubt.
     *
     * @return list<string>
     */
    private function checksIn(string $text): array
    {
        if (ShellWords::exceedsCaps($text)) {
            $this->doubt = true;

            return [];
        }

        return Shell::recognizeChecks(str_starts_with($text, '!') ? ltrim(substr($text, 1)) : $text);
    }

    private function open(string $word, string $head = ''): void
    {
        $top = array_key_last($this->stack) ?? 0;
        $this->joinStatement($top);
        $this->stack[$top]->nested = true;
        $conditional = $this->conditional($top);
        // the status after the group is the group's, not the statement before it
        $this->stack[$top]->status = '';
        if (in_array($word, ['if', 'while', 'until'], true)) {
            $this->instance(trim(substr($head, strlen($word))), $conditional);
        }
        if (count($this->stack) >= self::MAX_DEPTH) {
            $this->doubt = true;

            return;
        }
        $this->stack[] = $this->frameFor($word, $head, $conditional);
    }

    /** The frame an opener opens: the body of a block or an arm may not run, unless the test is an opaque guard; a group runs when the statement it is does. */
    private function frameFor(string $word, string $head, bool $conditional): DoubtFrame
    {
        $kind = self::KINDS[$word] ?? 'block';
        $frame = new DoubtFrame($kind);
        $this->guards->track($head);
        $opaque = $this->guardedBlock($word, $head);
        $frame->ctx = $conditional || ($kind === 'block' && !$opaque) || $kind === 'case';
        $frame->branching = !$conditional && $word === 'if' && !$opaque;
        $frame->safe = $opaque;
        $frame->guard = $opaque;
        $frame->line = $this->line;

        return $this->inherit($frame, $opaque);
    }

    /** What a frame takes from the one around it: a guard that decides it, and the body of a function. */
    private function inherit(DoubtFrame $frame, bool $opaque): DoubtFrame
    {
        $parent = $this->stack[array_key_last($this->stack) ?? 0];
        $frame->guarded = $opaque || $parent->guarded || $parent->afterGuard;
        $frame->function = $this->fn || $parent->function;

        return $frame;
    }

    /** Whether an `if`, `while` or `until` has a test that depends on the environment: its body keeps the credit of the statement around it. */
    private function guardedBlock(string $word, string $head): bool
    {
        return ($word === 'if' || $word === 'while' || $word === 'until') && $this->guards->isTest(trim(substr($head, strlen($word))));
    }

    /** A statement of the frame at `$top`: it is not clean when the one before it was not joined by `&&` or `|`. */
    private function joinStatement(int $top): void
    {
        if ($top === 0 && $this->pending && !isset(self::LIST_JOINS[$this->stack[0]->join])) {
            $this->doubt = true;
        }
        if ($this->stack[$top]->stmts > 0 && $this->stack[$top]->join !== '&&' && $this->stack[$top]->join !== '|') {
            $this->stack[$top]->clean = false;
        }
        $this->stack[$top]->stmts++;
    }

    private function close(string $text, string $op): void
    {
        $top = array_key_last($this->stack) ?? 0;
        if ($top === 0) {
            return;
        }
        if (!self::closes($this->stack[$top]->kind, $text)) {
            // not the closer of the open frame (a malformed script): read nothing further
            $this->doubt = true;

            return;
        }
        $frame = array_pop($this->stack);
        $this->doubt = $this->doubt || $this->unfollowed($frame, $op);
        $this->pipeStage = $op === '|';
        $this->retry = $op === '||' ? self::checksOf($frame) : [];
    }

    /**
     * Whether the status of a closed frame is not followed: a member of a list that is not plain, branches that run different checks, or a
     * group that spans lines and ends a pipe (the analysis of single lines does not pair it with the pipe).
     */
    private function unfollowed(DoubtFrame $frame, string $op): bool
    {
        return (($op === '&&' || $op === '||') && !self::plain($frame)) || !self::branchesAgree($frame) || ($op === '|' && $frame->line !== $this->line);
    }

    /**
     * Whether the branches of an `if` that runs when its statement does all run the same checks, and there is an `else` when any does:
     * then one of them runs whatever the test says (`if x; then check --coverage; else check; fi`).
     */
    private static function branchesAgree(DoubtFrame $frame): bool
    {
        $all = array_merge([], ...$frame->branches);
        if (!$frame->branching || $all === []) {
            return true;
        }
        foreach ($frame->branches as $kinds) {
            if (!$frame->hasElse || array_diff_key($all, $kinds) !== []) {
                return false;
            }
        }

        return true;
    }

    /** Whether `$text` closes a frame of this kind: `)` a subshell, `}` a group, `fi`, `done` or `esac` a block or a `case`. */
    private static function closes(string $kind, string $text): bool
    {
        return match ($text === ')' ? ')' : (str_starts_with($text, '}') ? '}' : '*')) {
            ')' => $kind === 'sub',
            '}' => $kind === 'brace',
            default => $kind === 'block' || $kind === 'case',
        };
    }

    /**
     * The kinds of the checks in a group or subshell that a `||` follows: `( check | report ) || check` runs the check again when the first
     * failed, and gates.
     *
     * @return array<string, true>
     */
    private static function checksOf(DoubtFrame $frame): array
    {
        $kinds = [];
        // only a group whose statements all run (`&&` and `|` between them) ran its checks before the `||` is reached
        foreach (($frame->kind === 'sub' || $frame->kind === 'brace') && $frame->clean ? $frame->texts : [] as $text) {
            // a negated check passes when it fails: the `||` after it is not a retry
            foreach (ShellWords::exceedsCaps($text) || str_starts_with($text, '!') ? [] : Shell::recognizeChecks($text) as $kind) {
                $kinds[$kind] = true;
            }
        }

        return $kinds;
    }

    /** The status `$text` is known to have: `0` for `true` and `:` and the like, `nz` for `false`, `` for any other. */
    private static function statusOf(string $text): string
    {
        if (ListOutcomes::succeeds($text)) {
            return '0';
        }

        return preg_match('~^(?:false|! true)(?:\s|$)~', $text) === 1 ? 'nz' : '';
    }

    /** Whether the frame is a group or a subshell that no opaque guard decides. */
    private static function unguardedGroup(DoubtFrame $frame): bool
    {
        return ($frame->kind === 'brace' || $frame->kind === 'sub') && !$frame->guarded && !$frame->function;
    }

    /** Whether an `exit`, `return` or `logout` may leave the script with a status of 0 (`exit 0`, `exit $?`, a bare `exit`; not `exit 1`). */
    private static function mayLeave(string $text): bool
    {
        $text = ltrim(str_starts_with($text, '!') ? substr($text, 1) : $text);

        return preg_match('~^(?:exit|return|logout)(?:\s|$)~', $text) === 1 && preg_match('~^\S+\s+[1-9]\d{0,2}\s*$~', $text) !== 1;
    }

    /** Whether the segment is one of the commands that end or skip the script in a way the exit model does not read. */
    private static function opaque(string $bare): bool
    {
        $rest = preg_replace(self::ASSIGNMENTS_RE, '', $bare, 1, $assigned) ?? $bare;
        $word = substr($rest, 0, strcspn($rest, " \t"));
        if ($word === 'eval' || ($assigned > 0 && isset(self::LEAVES[$word]))) {
            return true;
        }
        if (($word === 'builtin' || $word === 'command') && preg_match('~^\S+\s+-[vV](?:\s|$)~', $rest) !== 1) {
            return strlen($rest) > strlen($word);
        }

        return self::oddForm($bare, $rest, $word);
    }

    /** `exec` with a redirect and a command, `set -n`, a `case` over a literal word, an array assignment that holds words. */
    private static function oddForm(string $bare, string $rest, string $word): bool
    {
        return (($word === 'exec' || $word === 'set') && preg_match(self::REDIRECTED_EXEC_RE, $rest) === 1)
            || (str_starts_with($bare, 'case') && preg_match(self::LITERAL_CASE_RE, $bare) === 1)
            || preg_match(self::ARRAY_RE, $bare) === 1;
    }

    /**
     * Whether a group or subshell that is a member of a list has the status of its last command, whatever else it runs: no block or group
     * in it, and either `&&` and `|` between its statements or no check before its last statement (`{ true; check; } || exit 1`).
     */
    private static function plain(DoubtFrame $frame): bool
    {
        if (($frame->kind !== 'brace' && $frame->kind !== 'sub') || $frame->nested || $frame->stmts === 0 || count($frame->texts) > 64) {
            return false;
        }
        if ($frame->clean) {
            return true;
        }
        $texts = $frame->texts;
        array_pop($texts);
        foreach ($texts as $text) {
            if (ShellWords::exceedsCaps($text) || Shell::recognizeChecks($text) !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the statement cannot decide whether a check after its `&&` runs: it has a status of 0 (`echo`, `export`, `true`, an assignment) or
     * changes directory (`cd src && check`; a `cd` that fails is a broken path, and the list fails with it where it is not ignored).
     */
    private static function harmless(string $text): bool
    {
        $word = substr($text, 0, strcspn($text, " \t"));

        return (isset(self::KNOWN[$word]) && $word !== 'false' && ($word !== 'wait' || $text === 'wait')) || $word === 'cd' || $word === 'pushd' || $word === 'popd' || preg_match('~^[A-Za-z_]\w*(?:\[[^\]$`]*\])?\+?=[^\s$`()]*$~', $text) === 1;
    }

    /** Whether a test whose last command is `$member` has a constant status. */
    private static function known(string $member): bool
    {
        $member = ltrim($member, "! \t");
        $word = substr($member, 0, strcspn($member, " \t"));

        return isset(self::KNOWN[$word]) || preg_match('~^[A-Za-z_]\w*(?:\[[^\]$`]*\])?\+?=~', $member) === 1;
    }
}
