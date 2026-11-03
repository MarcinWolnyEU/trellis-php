<?php

declare(strict_types=1);

namespace Trellis\Cli;

use Closure;

/**
 * Port of the `ProgressReporter` interface of src/cli/progress.ts — the CLI's
 * progress handle: an audit event sink wired into the audit service's
 * `onProgress` plus a {@see self::finish()} the command calls once the run
 * resolves (it clears the in-place status line so the report prints on a
 * clean line; a no-op for the verbose line-per-event log).
 */
final readonly class ProgressReporter
{
    /**
     * @param Closure(array<string, mixed>): void $onProgress
     * @param Closure(): void $finish
     */
    public function __construct(private Closure $onProgress, private Closure $finish) {}

    /** @param array<string, mixed> $event an audit progress event (`Trellis\Audit\Progress`) */
    public function onProgress(array $event): void
    {
        ($this->onProgress)($event);
    }

    public function finish(): void
    {
        ($this->finish)();
    }
}
