<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * One compound command of the table {@see StatusEvents} keeps (no upstream file): its parent (-1: none), its kind (`if`, `loop`, `group`,
 * `sub`, `fn`), the flags computed once when it opens or closes, and what was found directly in it. See the table's description there.
 */
final class StatusFrame
{
    /** Whether the frame is in its `then` branch (an `if`), or in a body at all. */
    public bool $then = false;
    /** Run in the background (`fi &`). */
    public bool $bg = false;
    /** An `exit` with a number is right in its `then`, in its `else`, or anywhere directly in it. */
    public bool $exitThen = false;
    public bool $exitElse = false;
    public bool $exitNz = false;
    /** It ends with `&&` or `||` after it: a member of a list; `closedAt` is the logical command its closer is on. */
    public bool $member = false;
    /** It ends with `|` after it: a stage of a pipeline, a subshell of its own. */
    public bool $piped = false;
    public int $closedAt = -1;

    /** An `exit` with a number is directly in the frame, in the branch it is in now. */
    public function noteExit(): void
    {
        $this->exitNz = true;
        if ($this->kind === 'if') {
            $this->then ? $this->exitThen = true : $this->exitElse = true;
        }
    }

    /**
     * For each frame of the table (parents first): whether it is run in the background, the last logical command whose lines are in the
     * context of a list member around it (errexit is ignored for them), and the same for a compound closed with `|` (a subshell).
     *
     * @param list<StatusFrame> $table
     * @return array{0: array<int, bool>, 1: array<int, int>, 2: array<int, int>}
     */
    public static function contexts(array $table): array
    {
        [$background, $member, $pipe] = [[], [], []];
        foreach ($table as $id => $frame) {
            $background[$id] = $frame->bg || ($frame->parent >= 0 && $background[$frame->parent]);
            $member[$id] = max($frame->member ? $frame->closedAt : -1, $frame->parent >= 0 ? $member[$frame->parent] : -1);
            $pipe[$id] = max($frame->piped ? $frame->closedAt : -1, $frame->parent >= 0 ? $pipe[$frame->parent] : -1);
        }

        return [$background, $member, $pipe];
    }

    public function __construct(
        public readonly int $parent,
        public readonly string $kind,
        public string|false $guard,
        public readonly bool $inner,
        public string|false|null $eff = null,
    ) {}
}
