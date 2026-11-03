<?php

declare(strict_types=1);

namespace Trellis\Analysis;

/**
 * Port of the `NativeScope` / `NativeScopeOutcome` interfaces of
 * src/analysis/provenance.ts — one analyzer's measured scope: its selection
 * plus what a native run over exactly that selection observes.
 *
 * Both members are plain contract-shaped arrays (they cross the JSON boundary
 * inside the analysis result); only the pairing is a value object.
 */
final readonly class NativeScope
{
    /**
     * @param array{sourceSets: list<string>, files: list<array{path: string, fingerprint: string}>} $selection
     *        the input snapshot: intended source sets and the files they resolved to (`SourceSelection`)
     * @param array{state: 'complete'|'incomplete', reason?: string, observedCoverage: array<string, mixed>} $outcome
     *        the state + observed coverage of a run over that selection; `reason` only when `incomplete`
     */
    public function __construct(
        public array $selection,
        public array $outcome,
    ) {}
}
