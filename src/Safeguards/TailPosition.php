<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Which segments of a command line are not in its tail position (no upstream file). A shell that does not exit on a failure (errexit
 * off: Travis, a script after `set +e`) gives a line the status of the last statement it ran, so a command is lost when another
 * statement follows it in the same group, and so is everything in a loop (only the last iteration counts):
 *
 * - `a; b`: `a` is lost; `b` is the status of the line;
 * - `{ a; b; }`, `( a; b )`, `if x; then a; b; fi`: `a` is lost, `b` is the status of the group and so of the line;
 * - `{ a; }; b`: the group is followed by `b`, so `a` is lost;
 * - `for i in 1 2; do a; done`: everything in it is lost, and so is a `while` or `until`.
 *
 * The same holds in a shell with errexit on for the member of an `&&` list that is not the last: its failure ends the list, not the
 * script, so it decides the step only when nothing runs after it, in its group and in every group around it ({@see ErrexitContexts}).
 *
 * `a && b || c` is one statement: which of its members decide is {@see ErrexitContexts}'s. One backward pass with a stack of groups:
 * linear. Nothing here reads a command. {@see self::scan()} also gives, for each segment, how deep the innermost group is that has a
 * reason to lose it, so that "lost inside this group" is a comparison and no group is scanned twice.
 */
final class TailPosition
{
    /**
     * @var list<array{seen: bool, after: bool, loop: bool, deepest: int}> the groups the backward scan is in, the innermost last;
     *      `deepest`: one more than the index of the innermost group of the path that has a reason (a statement after it, a loop), 0: none
     */
    private array $frames = [['seen' => false, 'after' => false, 'loop' => false, 'deepest' => 0]];
    /** The number of open reasons to lose what is read now: a statement after it in its group, or a loop around it. */
    private int $count = 0;
    /** The number of those reasons that are a statement after it (a loop does not lose the list that ends its body). */
    private int $followed = 0;
    /** @var array<int, true> */
    private array $lost = [];
    /** @var array<int, true> */
    private array $closers = [];
    /** @var array<int, true> */
    private array $followedSegments = [];
    /** @var array<int, true> */
    private array $followedClosers = [];
    /** @var array<int, int> */
    private array $reach = [];
    /** @var array<int, int> */
    private array $content = [];
    /** @var list<int> the groups the backward scan is in, for the opener that matches each closer */
    private array $openers = [];

    private function __construct() {}

    /**
     * @param list<array{text: string, op: string}> $segments
     * @return array<int, true> the indexes of the segments whose failure the line does not return
     */
    public static function lost(array $segments): array
    {
        return self::scan($segments)['lost'];
    }

    /**
     * @param list<array{text: string, op: string}> $segments
     * @return array{lost: array<int, true>, closers: array<int, true>, followed: array<int, true>, followedClosers: array<int, true>, reach: array<int, int>, content: array<int, int>}
     *         `lost`: as {@see self::lost()}; `closers`: the closers of groups that are followed by a statement or are in a loop (the group is lost
     *         as a whole); `followed` and `followedClosers`: the same for a statement after only, not a loop; `reach[i]`: one more than the index of
     *         the innermost group around segment `i` that has a reason to lose it, 0 for none; `content[o]`: one more than the index of the
     *         group that the opener `o` begins (a segment `i` is lost inside the group `o` when `reach[i] >= content[o]`)
     */
    public static function scan(array $segments): array
    {
        $scan = new self();
        $definitions = self::definitions($segments);
        for ($i = count($segments) - 1; $i >= 0; $i--) {
            $text = $segments[$i]['text'];
            // the definition of a function is not a statement that runs: its body is judged where it is called
            $scan->note($segments[$i]['op'], !isset($definitions[$i]));
            if (ShellLexer::closes($text)) {
                $scan->closer($i, $text);
            } else {
                $scan->segment($i, $text);
            }
        }

        return ['lost' => $scan->lost, 'closers' => $scan->closers, 'followed' => $scan->followedSegments, 'followedClosers' => $scan->followedClosers, 'reach' => $scan->reach, 'content' => $scan->content];
    }

    /** A group closes (read backwards, it is entered): whether the statements around it lose it as a whole. */
    private function closer(int $i, string $text): void
    {
        $this->count > 0 && $this->closers[$i] = true;
        $this->followed > 0 && $this->followedClosers[$i] = true;
        $this->enter(str_starts_with($text, 'done'));
        $this->openers[] = count($this->frames);
    }

    /** A segment that is no closer: what loses it, and the group it opens (read backwards, it is left). */
    private function segment(int $i, string $text): void
    {
        $this->reach[$i] = $this->frames[count($this->frames) - 1]['deepest'];
        if ($this->count > 0 && $text !== '(' && $text !== '{') {
            $this->lost[$i] = true;
            $this->followed > 0 && $this->followedSegments[$i] = true;
        }
        if (ShellLexer::opens($text)) {
            $this->content[$i] = array_pop($this->openers) ?? 1;
            $this->leave();
        }
    }
    /** A statement that another one follows in its group (`a; b`) is lost; `after` remembers that the group already has such a statement. */
    private function note(string $op, bool $statement): void
    {
        $top = count($this->frames) - 1;
        $frame = $this->frames[$top];
        $follows = $statement && in_array($op, [';', "\n", ';;', '&'], true) && $frame['seen'] && !$frame['after'];
        $this->count += $follows ? 1 : 0;
        $this->followed += $follows ? 1 : 0;
        $this->frames[$top] = [
            'seen' => $frame['seen'] || $statement,
            'after' => $frame['after'] || $follows,
            'loop' => $frame['loop'],
            'deepest' => $follows ? $top + 1 : $frame['deepest'],
        ];
    }

    private function enter(bool $loop): void
    {
        $parent = $this->frames[count($this->frames) - 1]['deepest'];
        $this->frames[] = ['seen' => false, 'after' => false, 'loop' => $loop, 'deepest' => $loop ? count($this->frames) + 1 : $parent];
        $this->count += $loop ? 1 : 0;
    }

    private function leave(): void
    {
        if (count($this->frames) > 1) {
            $closed = array_pop($this->frames);
            $this->count -= ($closed['after'] ? 1 : 0) + ($closed['loop'] ? 1 : 0);
            $this->followed -= $closed['after'] ? 1 : 0;
        }
    }

    /**
     * The closers of the function bodies of the line.
     *
     * @param list<array{text: string, op: string, fn?: string}> $segments
     * @return array<int, true>
     */
    private static function definitions(array $segments): array
    {
        $open = [];
        $closers = [];
        foreach ($segments as $i => $segment) {
            if (ShellLexer::opens($segment['text'])) {
                $open[] = isset($segment['fn']);
            } elseif (ShellLexer::closes($segment['text']) && array_pop($open) === true) {
                $closers[$i] = true;
            }
        }

        return $closers;
    }
}
