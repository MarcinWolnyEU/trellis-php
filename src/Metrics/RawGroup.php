<?php

declare(strict_types=1);

namespace Trellis\Metrics;

/**
 * Port of src/metrics/duplication-groups.ts — the exact raw clone contract
 * shared by bounded indexing, ordering and finalization (and by the
 * test-only legacy engine).
 *
 * A raw group under construction: members sharing one content-identical run.
 * A raw member is a half-open token range [`start`, `start + length`) in the
 * concatenated stream. Upstream keys members by `"${file}:${start}"`; the
 * concatenated `start` alone determines the file, so PHP keys them by
 * `start` (same dedup, same insertion order) and stores the stream index as
 * the value.
 */
final class RawGroup
{
    /**
     * Ordinal compatibility key ({@see DuplicationOrder}); `null` outside ordering.
     *
     * @var array{0: int, 1: int, 2: int}|null
     */
    public ?array $order = null;

    /**
     * @param int $length tokens per member run
     * @param int $repStart representative member's start (the earliest member)
     * @param int $repFile representative member's stream index
     * @param array<int, int> $members concatenated start => stream index, in insertion order
     */
    public function __construct(
        public readonly int $length,
        public int $repStart,
        public int $repFile,
        public array $members = [],
    ) {}
}
