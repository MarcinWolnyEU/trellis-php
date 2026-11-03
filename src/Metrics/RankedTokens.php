<?php

declare(strict_types=1);

namespace Trellis\Metrics;

/**
 * Port of the `RankedTokens` interface of src/metrics/duplication-index-input.ts:
 * one source set's streams concatenated over a ranked integer alphabet, each
 * file followed by its own unique terminator. Internal detector structure.
 */
final readonly class RankedTokens
{
    /**
     * @param list<int> $tokens ranked kinds; file `f`'s terminator is `f + 1`, token ranks start above every terminator
     * @param list<int> $fileOf owning stream index of every slot (terminators included)
     * @param array<int, int> $fileStart first slot of every stream
     * @param array<int, int> $fileEnd terminator slot of every stream (exclusive token end)
     * @param int $tokenCount source tokens (terminators excluded)
     * @param int $alphabetSize largest rank (distinct kinds + streams)
     */
    public function __construct(
        public array $tokens,
        public array $fileOf,
        public array $fileStart,
        public array $fileEnd,
        public int $tokenCount,
        public int $alphabetSize,
    ) {}
}
