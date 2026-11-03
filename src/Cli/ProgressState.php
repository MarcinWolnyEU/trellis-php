<?php

declare(strict_types=1);

namespace Trellis\Cli;

/**
 * Port of the `StatusState` interface of src/cli/progress.ts — the mutable
 * status the single-line progress renderer derives its one line from.
 *
 * @internal used by {@see Progress} only
 */
final class ProgressState
{
    /** Spinner position, advanced on every event. */
    public int $frame = 0;

    /** The current pipeline phase (`Trellis\Audit\Progress::PHASES`). */
    public string $phase = 'configure';

    /** @var array{index: int, total: int}|null Analyzer pass position (0-based) once the measure phase begins. */
    public ?array $analyzer = null;

    /** Whether a status line has been written (and needs clearing). */
    public bool $dirty = false;
}
