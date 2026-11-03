<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Which segments of a script never run, because a command with a known status decides before them, or the script has ended (no
 * upstream file). Only `true`, `:`, `echo`, `printf`, `set`, `shopt`, `trap`, `export` and the like, a bare `wait` and an assignment
 * without a substitution (status 0) and `false` (status 1), each with an optional `!`, have a known status, and what they skip is what
 * bash skips:
 *
 * - `true || x` and `: || x` skip `x`; `false && x` skips `x`; the status stays that of the constant, so the next `&&` or `||` of the
 *   same list decides again (`true || a && b` runs `b`);
 * - a group (`{ … }`, `( … )`) that is skipped skips everything in it;
 * - `if false; then x; fi` and `if true; then a; else x; fi` skip `x`, and `elif` and `else` after `if true` are skipped; `while false; do x;
 *   done` and `until true; do x; done` skip `x`. The test is the status of the last command before `then` or `do`, wherever the keyword is
 *   (on the line of the `if`, or on a later one: {@see ScriptFlow} carries the scan from line to line with {@see self::script()});
 * - `exit`, `return`, `logout` and `exec <command>` end the script (or, in a `( … )` or a function body, that part of it) when they run
 *   for sure: not behind an `&&` or `||`, in the background or in a pipeline, and not in an `if`, a loop or a `case` whose branch may not
 *   be taken (a branch a constant test always takes, a `for` over literal words, and a `case` over a literal word are taken). What follows
 *   an exit that runs for sure never runs: in its group, and after a `{ … }` group that always runs, in the group around it;
 * - a `trap` with `exit` or `return` in its action changes the status the script ends with: nothing that follows it is credited,
 *   wherever the trap is.
 *
 * One pass over the segments with a stack of lists and one of blocks: linear. A skipped command is not run, so it never gates
 * ({@see ErrexitContexts}, reason `dead`). Nothing else is known to have a constant status: a test or a function is not.
 *
 * @phpstan-type Frame array{prev: string, status: string, last: string, pskip: bool, dead: bool, skipped: bool, ended: bool, kind: string, entered: bool, opaque: int, name: string|null}
 * @phpstan-type Block array{kind: string, status: string, dead: bool, count: int}
 */
final class ListOutcomes
{
    /** The commands with a status of 0 (`true`, `:`, `echo`, `printf`, the builtins that set options, a variable or a trap, a bare `wait`) and `false`. */
    private const STATUS_RE = '~^(?:(true|:|echo|printf|set|shopt|trap|export|unset|alias|unalias|umask|readonly|declare|typeset|local|wait(?=\s*$))|false)(?:\s|$)~';
    private const ASSIGNMENT_RE = '~^[A-Za-z_]\w*(?:\[[^\]$`]*\])?\+?=(?:"[^"$`\\\\]*"|\'[^\']*\'|[^\s$`()"\'\\\\]*)$~';
    private const BLOCK_RE = '~^(if|while|until|for|select|case|then|elif|else|do|fi|done|esac)(?:\s|$)~';
    private const KEYWORD_RE = '~^(?:(?:if|elif|while|until|then|do|else)\s+)+~';
    private const TERMINATOR_RE = '~^(?:(?:exit|return|logout)(?:\s|$)|exec\s+[^\s<>0-9&{])~';
    private const LITERAL_WORD = '(?:[\w.,:@%+=/-]+|"[^"$`\\\\*?\[]*"|\'[^\']*\')';
    /** `for name in w1 w2`: words with nothing to expand, so that the body runs once at least. */
    private const LITERAL_FOR_RE = '~^for\s+\w+\s+in\s+' . self::LITERAL_WORD . '(?:\s+' . self::LITERAL_WORD . ')*$~';
    /** `case word in`, with the first pattern when the arm is on the same line. */
    private const LITERAL_CASE_RE = '~^case\s+' . self::LITERAL_WORD . '\s+in(?:\s+[^\s)]+)?$~';

    /** @var array<int, true> */
    private array $dead = [];
    /** @var list<Frame> the and-or lists around the segment, the innermost last */
    private array $lists;
    /** @var list<Block> */
    private array $blocks = [];
    /** The number of dead branches (`then` after `if false`) the segment is in. */
    private int $branches = 0;
    /** The number of open blocks whose branch may not be taken. */
    private int $opaque = 0;
    private bool $poisoned = false;
    /** Whether a command of the line fed last is in the body of a function. */
    private bool $inFunction = false;
    private int $functionDepth = 0;
    /** @var list<string> the actions of the traps run since {@see self::traps()} was last read */
    private array $traps = [];
    /** @var array<string, true> the functions with an `exit` or `return` in their body */
    private array $terminating = [];
    /** @var array<string, true> the functions whose body always ends the script with an `exit` (a call of one ends the script too) */
    private array $exiting = [];

    private function __construct(private readonly bool $limited)
    {
        $this->lists = [self::fresh(false, false, 'top', true, 0)];
    }

    /**
     * @param list<array{text: string, op: string}> $segments
     * @return array<int, true> the indexes of the segments that never run
     */
    public static function skipped(array $segments): array
    {
        return (new self(false))->feed($segments);
    }

    /** A scan that goes on from line to line of a script, with the groups and blocks of the lines before it open ({@see ScriptFlow}). */
    public static function script(): self
    {
        return new self(true);
    }

    /**
     * The segments of the next line.
     *
     * @param list<array{text: string, op: string, fn?: string}> $segments
     * @return array<int, true> the indexes (of this line) of the segments that never run
     */
    public function feed(array $segments): array
    {
        $this->dead = [];
        $this->inFunction = false;
        foreach ($segments as $i => $segment) {
            $this->visit($i, $segment);
        }

        return $this->dead;
    }

    /** Whether a command at this point never runs: after an exit, in a skipped group or branch, after a trap that ends the script. */
    public function isDead(): bool
    {
        $frame = $this->lists[count($this->lists) - 1];

        return $frame['dead'] || $frame['ended'] || $this->branches > 0 || $this->poisoned;
    }

    /** Whether a group, a block or the body of a function is open. */
    public function isNested(): bool
    {
        return count($this->lists) > 1 || $this->blocks !== [];
    }

    public function hasOpenBlock(): bool
    {
        return $this->blocks !== [];
    }

    /** Whether the command `$text` (a segment) has a status of 0 for sure: `true`, `:`, `echo`, a builtin that sets options, a plain assignment. */
    public static function succeeds(string $text): bool
    {
        return self::status(self::member($text)) === '0';
    }

    /** Whether the script is inside the body of a function now. */
    public function isInFunction(): bool
    {
        return $this->functionDepth > 0;
    }

    /** Whether the line fed last has a command in the body of a function. */
    public function wasInFunction(): bool
    {
        return $this->inFunction;
    }

    /** @return list<string> the actions of the traps that ran since the last call */
    public function traps(): array
    {
        $traps = $this->traps;
        $this->traps = [];

        return $traps;
    }

    /** @return array<string, true> */
    public function terminating(): array
    {
        return $this->terminating;
    }

    /** @param array{text: string, op: string, fn?: string} $segment */
    private function visit(int $i, array $segment): void
    {
        $text = $segment['text'];
        $op = $segment['op'];
        if (self::closes($text)) {
            $this->close($op);

            return;
        }
        $this->limit();
        $this->branches += preg_match(self::BLOCK_RE, $text, $m) === 1 ? $this->block($m[1], $text) : 0;
        $frame = $this->lists[count($this->lists) - 1];
        $runs = $this->isDead() ? 'no' : self::runs($frame);
        if ($runs === 'no') {
            $this->dead[$i] = true;
        }
        $member = self::member($text);
        if (self::opens($text)) {
            $this->open($segment, $frame, $runs);
            [$member, $runs] = ['', $runs === 'no' ? 'no' : 'yes'];
        } else {
            $this->inFunction = $this->inFunction || $this->functionDepth > 0;
            $runs === 'no' || $this->effects($member, $op, $runs);
        }
        $top = count($this->lists) - 1;
        $this->lists[$top] = self::advance($this->lists[$top], $member, $op, $runs);
    }

    /** A script that nests groups or blocks deeper than the cap of {@see StatusEvents} is not read. */
    private function limit(): void
    {
        if ($this->limited && (count($this->lists) > StatusEvents::MAX_DEPTH || count($this->blocks) > StatusEvents::MAX_DEPTH)) {
            throw new CiLimitError('a script nests compound commands deeper than ' . StatusEvents::MAX_DEPTH . ' levels');
        }
    }

    /**
     * What a command that runs does to the rest of the script: an exit that runs for sure ends the group it is in; a trap with an
     * `exit` or `return` in its action takes the credit from everything after it.
     */
    private function effects(string $member, string $op, string $runs): void
    {
        $text = preg_match('~^!\s+(.*)$~s', $member, $m) === 1 ? $m[1] : $member;
        if (preg_match(self::TERMINATOR_RE, $text) === 1) {
            $this->terminates($op, $runs === 'yes', preg_match('~^return(?:\s|$)~', $text) !== 1);
        } elseif (($callee = ScriptNames::callee($text)) !== null && isset($this->exiting[$callee])) {
            $this->terminates($op, $runs === 'yes', true);
        } elseif (preg_match('~^trap\s+(.*)$~s', $text, $m) === 1) {
            $this->traps[] = $m[1];
            $this->poisoned = $this->poisoned || preg_match('~\b(?:exit|return)\b~', $m[1]) === 1;
        }
    }

    /** An `exit`, `return` or `exec` in the list: the function it is in exits; when it runs for sure, the group it is in ends. */
    private function terminates(string $op, bool $runsForSure, bool $exits): void
    {
        $top = count($this->lists) - 1;
        $frame = $this->lists[$top];
        $frame['name'] === null || $this->terminating[$frame['name']] = true;
        if ($runsForSure && $op !== '|' && $op !== '&' && $frame['prev'] !== '|' && $this->opaque === $frame['opaque']) {
            $this->lists[$top]['ended'] = true;
            // an `exit` that always runs in a function body: a call of the function ends the script (a `return` ends the call only)
            $exits && $frame['name'] !== null && $this->exiting[$frame['name']] = true;
        }
    }

    /**
     * Enter the group a segment opens: a skipped one skips everything in it, one that is a stage of a pipeline or follows `&&` or `||`
     * may not run.
     *
     * @param array{text: string, op: string, fn?: string} $segment
     * @param Frame $frame the list the group is in
     */
    private function open(array $segment, array $frame, string $runs): void
    {
        $kind = isset($segment['fn']) ? 'fn' : ($segment['text'] === '(' ? 'sub' : 'brace');
        $kind === 'fn' && $this->functionDepth++;
        $fresh = self::fresh($frame['dead'] || $runs === 'no', $runs === 'no', $kind, $runs === 'yes' && $frame['prev'] !== '|', $this->opaque);
        $fresh['name'] = $segment['fn'] ?? null;
        $this->lists[] = $fresh;
    }

    /** @return Frame */
    private static function fresh(bool $dead, bool $skipped, string $kind, bool $entered, int $opaque): array
    {
        return ['prev' => '', 'status' => '?', 'last' => '?', 'pskip' => false, 'dead' => $dead, 'skipped' => $skipped, 'ended' => false, 'kind' => $kind, 'entered' => $entered, 'opaque' => $opaque, 'name' => null];
    }

    /**
     * @param Frame $frame
     * @return 'yes'|'maybe'|'no' whether the next member of the list runs
     */
    private static function runs(array $frame): string
    {
        // the stages after a stage that is skipped are skipped with it (`true || a | b`)
        if ($frame['prev'] === '|' && $frame['pskip']) {
            return 'no';
        }
        $skipped = ($frame['prev'] === '&&' && $frame['status'] === 'nz') || ($frame['prev'] === '||' && $frame['status'] === '0');
        if ($skipped) {
            return 'no';
        }

        return $frame['status'] === '?' && ($frame['prev'] === '&&' || $frame['prev'] === '||') ? 'maybe' : 'yes';
    }

    /**
     * The state of a list after one more member: its status when it ran for sure and is no stage of a pipeline, unknown when it may
     * have run, unchanged when it was skipped; and the operator that joins the next member. `last` is the status the list has now, for
     * the test of an `if` that follows.
     *
     * @param Frame $frame
     * @return Frame
     */
    private static function advance(array $frame, string $member, string $op, string $runs): array
    {
        $status = self::statusAfter($frame, $member, $op, $runs);
        $joined = $op === '&&' || $op === '||' || $op === '|';

        return ['prev' => $joined ? $op : '', 'status' => $joined ? $status : '?', 'last' => $status, 'pskip' => $runs === 'no' && $op === '|'] + $frame;
    }

    /** @param Frame $frame */
    private static function statusAfter(array $frame, string $member, string $op, string $runs): string
    {
        if ($runs === 'no') {
            return $frame['status'];
        }
        if ($op === '|' || $frame['prev'] === '|') {
            return '?';
        }
        if ($runs === 'maybe') {
            // `x || true`: the list is 0 whether `true` ran or was skipped by a 0; `x && false` is non-zero likewise
            $status = self::status($member);

            return ($frame['prev'] === '||' && $status === '0') || ($frame['prev'] === '&&' && $status === 'nz') ? $status : '?';
        }

        return $runs === 'yes' ? self::status($member) : $frame['status'];
    }

    /**
     * The group closer: back to the list around it, whose status is now unknown unless the group was skipped. A `{ … }` group that
     * always runs and ended the script in it ended the list around it too.
     */
    private function close(string $op): void
    {
        if (count($this->lists) < 2) {
            return;
        }
        $inner = array_pop($this->lists);
        $inner['kind'] === 'fn' && $this->functionDepth--;
        $top = count($this->lists) - 1;
        $this->lists[$top]['ended'] = $this->lists[$top]['ended'] || self::endsOuter($inner, $op, $this->lists[$top]['opaque']);
        $this->lists[$top] = self::advance($this->lists[$top], '?', $op, $inner['skipped'] ? 'no' : 'maybe');
    }

    /**
     * Whether the group that closes ended the list around it: it is a `{ … }` that always runs, ended the script in it, and is not a stage
     * of a pipeline or in the background.
     *
     * @param Frame $inner
     */
    private static function endsOuter(array $inner, string $op, int $opaque): bool
    {
        return $inner['kind'] === 'brace' && $inner['ended'] && $inner['entered'] && !$inner['skipped'] && $op !== '|' && $op !== '&' && $inner['opaque'] === $opaque;
    }

    /** `0` for `true`, `:`, `echo`, `printf` and an assignment, `nz` for `false`, inverted by a leading `!`; `?` for any other command. */
    private static function status(string $text): string
    {
        $negated = str_starts_with($text, '! ');
        $bare = $negated ? ltrim(substr($text, 2)) : $text;
        if (preg_match(self::STATUS_RE, $bare, $m) === 1) {
            $zero = ($m[1] ?? '') !== '';
        } elseif (preg_match(self::ASSIGNMENT_RE, $bare) === 1) {
            $zero = true;
        } else {
            return '?';
        }

        return $zero !== $negated ? '0' : 'nz';
    }

    /** The command of a segment without the keywords that start it (`if `, `then `, `do `). */
    private static function member(string $text): string
    {
        return preg_replace(self::KEYWORD_RE, '', $text) ?? $text;
    }

    /**
     * Track the `if`, loop and `case` blocks. Returns the change in the number of dead branches the keyword makes: a `then` after
     * `if false`, an `else` or `elif` after `if true`, a `do` after `while false` or `until true` open one, the next keyword that ends it
     * closes it. A branch that a constant test always takes is not one that may not be taken ({@see self::$opaque}).
     */
    private function block(string $word, string $text): int
    {
        if (in_array($word, ['if', 'while', 'until', 'for', 'select', 'case'], true)) {
            $this->start($word, self::member($text));

            return 0;
        }
        $block = array_pop($this->blocks);
        if ($block === null) {
            return 0;
        }
        if (in_array($word, ['fi', 'done', 'esac'], true)) {
            $this->opaque -= $block['count'];

            return -(int) $block['dead'];
        }
        $status = $block['status'];
        if ($status === '?' && (($word === 'then' && $block['kind'] === 'if') || ($word === 'do' && in_array($block['kind'], ['while', 'until'], true)))) {
            $status = $this->testStatus($block['kind']);
        }
        [$dead, $status, $count] = self::branch($word, $status);
        $this->opaque += $count - $block['count'];
        $this->blocks[] = ['kind' => $block['kind'], 'status' => $status, 'dead' => $dead, 'count' => $count];

        return (int) $dead - (int) $block['dead'];
    }

    /** A block starts: a `case` over a literal word takes one of its arms, a `for` over literal words runs its body; any other may not. */
    private function start(string $word, string $text): void
    {
        $status = $word === 'for' && preg_match(self::LITERAL_FOR_RE, $text) === 1 ? 'live-body' : '?';
        $count = $word === 'case' && preg_match(self::LITERAL_CASE_RE, $text) !== 1 ? 1 : 0;
        $this->opaque += $count;
        $this->blocks[] = ['kind' => $word, 'status' => $status, 'dead' => false, 'count' => $count];
    }

    /**
     * What the test of an `if` or a loop says, at its `then` or `do`: the status of the last command before it. A `false` skips the
     * `then`, a `true` skips the `else`; a `while false` and an `until true` skip the body.
     */
    private function testStatus(string $kind): string
    {
        $last = $this->lists[count($this->lists) - 1]['last'];
        // the status that makes the body (or the `then`) run, and the words for running and for being skipped
        $runsAt = $kind === 'until' ? 'nz' : '0';
        if ($kind === 'if') {
            return ['nz' => 'dead-then', '0' => 'live-then'][$last] ?? '?';
        }

        return $last === '?' ? '?' : ($last === $runsAt ? 'live-body' : 'dead-body');
    }

    /**
     * The state a keyword gives its block: whether the branch it starts never runs, the status the block goes on with, and whether the
     * branch may not be taken (1) or is taken for sure (0).
     *
     * @return array{0: bool, 1: string, 2: int}
     */
    private static function branch(string $word, string $status): array
    {
        $skipsRest = $status === 'live-then' || $status === 'dead-rest';

        return match ($word) {
            'then' => [$status === 'dead-then' || $status === 'dead-rest', $status, $status === 'live-then' ? 0 : 1],
            'do' => [$status === 'dead-body', $status, $status === 'live-body' ? 0 : 1],
            'else' => [$skipsRest, $status, $status === 'dead-then' ? 0 : 1],
            // an `elif` after a test that passed is never reached; after one that failed it is tested
            default => [$skipsRest, $skipsRest ? 'dead-rest' : '?', 1],
        };
    }

    private static function opens(string $text): bool
    {
        return $text === '(' || $text === '{';
    }

    private static function closes(string $text): bool
    {
        return $text === ')' || $text === '}';
    }
}
