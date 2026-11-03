<?php

declare(strict_types=1);

namespace Trellis\Metrics;

use Trellis\Syntax\SyntaxWork;

/**
 * PHP-only adapter (no upstream file): the {@see SyntaxWork} handed to shared
 * syntax helpers ({@see \Trellis\Syntax\Sloc::classifyLines()}) on behalf of a
 * {@see DuplicationWork} guard.
 *
 * The helpers charge once per token, line and line-map search step; one
 * guarded PHP method call per unit would cost more than the classification
 * itself. Units accumulate here and are settled into the guard in blocks of at
 * most 1,024 (the cancellation granularity); a reservation first settles the
 * pending units, so storage is still reserved before it is allocated.
 * Totals are exactly the helper's charges once {@see self::settle()} runs.
 */
final class DuplicationSyntaxWork implements SyntaxWork
{
    private int $owed = 0;

    public function __construct(private readonly DuplicationWork $work) {}

    public function charge(int $units = 1): void
    {
        $this->owed += $units;
        if ($this->owed >= 1024) {
            $owed = $this->owed;
            $this->owed = 0;
            $this->work->charge($owed);
        }
    }

    public function reserve(int $cells): void
    {
        $this->settle();
        $this->work->reserve($cells);
    }

    public function release(int $cells): void
    {
        $this->work->release($cells);
    }

    /** Charge every pending unit into the guard. */
    public function settle(): void
    {
        if ($this->owed > 0) {
            $owed = $this->owed;
            $this->owed = 0;
            $this->work->charge($owed);
        }
    }
}
