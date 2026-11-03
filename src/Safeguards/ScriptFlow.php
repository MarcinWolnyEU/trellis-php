<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Which logical commands of one value ({@see CiCommands::logical()}) are not credited for where they stand in the script as a whole (no
 * upstream file). A shell reads the commands of a run block one after the other, and what a line is in depends on the lines before it,
 * so the lines are fed to one {@see ListOutcomes} scan, in order, and each gets flags:
 *
 * - {@see self::FUNCTION}: it has a command in the body of a function. A function body runs when the function is called, not where it
 *   is defined, and its failure is judged where it is called; no call is followed, so **nothing in a function body is credited**
 *   (a call is a plain command that no recognizer reads). Detecting it is a depth counter, never a list of enclosing names;
 * - {@see self::DEAD}: it never runs, or its command is not the one it looks like: it follows an exit that always runs, is in a branch a
 *   constant test skips, follows a `trap` with an exit in it, runs a word the value defines as a function (`phpstan() { :; }`), or the
 *   value turns alias expansion on (`shopt -s expand_aliases`: nothing in it is credited);
 * - {@see self::NESTED}: it starts inside a group, block or function body, so the options a `set` in it gives are not the shell's.
 *
 * A line that starts in an `if` or a loop and has a command the scan skips is DEAD as a whole (the line is read alone later, without the
 * `if`). The bodies of functions are found across lines (`f() {` on one line, `}` on a later one): the opener that follows a header
 * carries the function's name. One lexing of each line, and a constant amount of work per segment: linear.
 */
final class ScriptFlow
{
    public const FUNCTION = 1;
    public const DEAD = 2;
    public const NESTED = 4;
    /** The command is in a script outside the credit grammar, or is a copy of a kind of check that has one outside it ({@see CreditGrammar}). */
    public const OUTSIDE = 8;

    private const NAME = '[\w:.-]+';
    /** `function f` or `f()` with nothing after it: the `{` is on the next line. */
    private const HEADER_RE = '~^(?:function\s+(' . self::NAME . ')(?:\s*\(\s*\))?|(' . self::NAME . ')\s*\(\s*\))$~';

    private readonly ListOutcomes $flow;
    private readonly ScriptDoubts $doubts;
    /** @var array<int, int> */
    private array $flags = [];
    /** The name of a function whose header was read and whose body has not opened yet. */
    private ?string $pending = null;
    /** @var list<array{0: int, 1: string}> the line and the action of each trap */
    private array $traps = [];

    /**
     * @param array<string, true> $names the functions the value defines
     */
    private function __construct(private readonly array $names, private readonly bool $aliases)
    {
        $this->flow = ListOutcomes::script();
        $this->doubts = new ScriptDoubts($names);
    }

    /**
     * @param list<string> $commands the logical commands of one value, without marks
     * @return array<int, int> the flags of the commands that have any, by index
     */
    public static function scan(array $commands, ?CiBudget $budget): array
    {
        $aliases = false;
        foreach ($commands as $text) {
            $aliases = $aliases || str_contains($text, 'expand_aliases');
        }
        $scan = new self(ScriptNames::functions($commands), $aliases);
        foreach ($commands as $k => $text) {
            $budget?->node();
            ShellWords::exceedsCaps($text) || $scan->line($k, $text);
        }

        return $scan->result(count($commands));
    }

    private function line(int $k, string $text): void
    {
        $segments = ShellLexer::segments($text);
        if ($segments === []) {
            // a header alone on its line (`f()`, `function f`): its `{` is on the next line
            $this->pending = preg_match(self::HEADER_RE, trim($text), $m) === 1 ? ($m[1] !== '' ? $m[1] : $m[2]) : null;
            $this->flow->isInFunction() && $this->flags[$k] = self::FUNCTION | self::NESTED;

            return;
        }
        $this->doubts->feed($segments);
        $started = [$this->flow->isDead(), $this->flow->hasOpenBlock(), $this->flow->isNested()];
        $shadowed = false;
        foreach ($segments as $j => $segment) {
            [$segments[$j], $this->pending] = self::named($segment, $this->pending);
            $shadowed = $shadowed || ($this->names !== [] && ScriptNames::calls($segment['text'], $this->names));
        }
        $skipped = $this->flow->feed($segments);
        $flag = $this->flagsOf($started, $skipped !== [], $shadowed);
        $flag === 0 || $this->flags[$k] = $flag;
        foreach ($this->flow->traps() as $action) {
            $this->traps[] = [$k, $action];
        }
    }

    /**
     * @param array{0: bool, 1: bool, 2: bool} $started whether the line started dead, in an open block, and nested
     */
    private function flagsOf(array $started, bool $skipped, bool $shadowed): int
    {
        [$dead, $inBlock, $nested] = $started;

        return ($this->flow->wasInFunction() ? self::FUNCTION : 0)
            | ($this->aliases || $shadowed || $dead || ($inBlock && $skipped) ? self::DEAD : 0)
            | ($nested ? self::NESTED : 0);
    }

    /**
     * The flags, with the commands from a trap on that calls a function that exits or returns (`trap die ERR`) not credited.
     *
     * @return array<int, int>
     */
    private function result(int $count): array
    {
        if ($this->doubts->doubtful()) {
            // a shape whose status is not followed ({@see ScriptDoubts}): nothing in the script is credited
            for ($k = 0; $k < $count; $k++) {
                $this->flags[$k] = ($this->flags[$k] ?? 0) | self::DEAD;
            }

            return $this->flags;
        }
        $terminating = $this->flow->terminating();
        foreach ($this->traps as [$line, $action]) {
            if ($terminating !== [] && preg_match_all('~[\w:.-]+~', $action, $words) !== false && array_intersect_key(array_flip($words[0]), $terminating) !== []) {
                for ($k = $line; $k < $count; $k++) {
                    $this->flags[$k] = ($this->flags[$k] ?? 0) | self::DEAD;
                }

                break;
            }
        }

        return $this->flags;
    }

    /**
     * The segment with the name of the function it opens the body of, when a header came before it; and the header still waiting for its body.
     *
     * @param array{text: string, op: string, fn?: string} $segment
     * @return array{0: array{text: string, op: string, fn?: string}, 1: string|null}
     */
    private static function named(array $segment, ?string $pending): array
    {
        $text = $segment['text'];
        if (isset($segment['fn'])) {
            return [$segment, null];
        }
        if ($pending !== null && ($text === '(' || str_starts_with($text, '{'))) {
            return [$segment + ['fn' => $pending], null];
        }
        if (preg_match(self::HEADER_RE, $text, $m) === 1) {
            return [$segment, $m[1] !== '' ? $m[1] : $m[2]];
        }

        return [$segment, null];
    }
}
