<?php

declare(strict_types=1);

namespace Trellis\Syntax;

/**
 * Port of src/syntax/work.ts.
 *
 * Optional operation/storage accounting for consumers of shared syntax
 * helpers (e.g. the duplication engine's budgets passed into
 * {@see Sloc::classifyLines()}). The syntax layer owns no budgets and depends
 * on no analyzer implementation: it only reports work through this seam.
 */
interface SyntaxWork
{
    /** Charge `$units` operations (default one). */
    public function charge(int $units = 1): void;

    /** Reserve `$cells` working-storage cells. */
    public function reserve(int $cells): void;

    /** Release `$cells` previously reserved working-storage cells. */
    public function release(int $cells): void;
}
