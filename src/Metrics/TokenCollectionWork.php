<?php

declare(strict_types=1);

namespace Trellis\Metrics;

use Trellis\Syntax\SyntaxWork;

/**
 * Port of the `TokenCollectionWork` interface of src/metrics/duplication.ts.
 *
 * Operation/storage accounting for the duplication token collector
 * ({@see Duplication::collectControlledTokens()}): the shared syntax work seam
 * plus the per-token ceiling check.
 */
interface TokenCollectionWork extends SyntaxWork
{
    /** Check the shared token ceiling and reserve the three location/kind slots before append. */
    public function token(): void;

    /**
     * PHP batch form of {@see self::token()} for `$count` tokens collected in
     * one block: the same ceiling check (on excess the observed count stops at
     * the first token beyond the limit) and three reserved slots per token.
     */
    public function tokens(int $count): void;
}
