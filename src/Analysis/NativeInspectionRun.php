<?php

declare(strict_types=1);

namespace Trellis\Analysis;

/**
 * Port of the `NativeInspectionRun<TProduct>` interface of
 * src/analysis/native.ts — one wrapped non-scoring inspection run: the
 * product, no measured analysis (AC3).
 *
 * @template-covariant TProduct of array<string, mixed>
 */
final readonly class NativeInspectionRun
{
    /**
     * @param TProduct $product the complete inspection product (the safeguard inspection's `{results, findings}`)
     */
    public function __construct(
        public array $product,
    ) {}
}
