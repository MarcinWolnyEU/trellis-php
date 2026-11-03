<?php

declare(strict_types=1);

namespace Trellis\Analysis;

/**
 * Port of the `NativeAnalysisRun<TProduct>` interface of
 * src/analysis/native.ts — one wrapped analyzer run: the unchanged native
 * product plus its measured contract result.
 *
 * `$result` is a `MeasuredAnalysisResult` — an `InternalAnalysisResult`
 * ({@see Result}) whose provenance and coverage are always present:
 * `{provider, state: 'complete'|'incomplete', observedCoverage, reason?,
 * analysis, metrics, findings, cloneEvidence?, products?}`.
 *
 * @template-covariant TProduct of array<string, mixed>
 */
final readonly class NativeAnalysisRun
{
    /**
     * @param TProduct $product the complete native analysis product — equal to the unwrapped analyzer's output (AC1)
     * @param array<string, mixed> $result the measured contract result, with internal products attached (AC2)
     */
    public function __construct(
        public array $product,
        public array $result,
    ) {}
}
