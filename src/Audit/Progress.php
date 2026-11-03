<?php

declare(strict_types=1);

namespace Trellis\Audit;

use LogicException;

/**
 * Port of src/audit/progress.ts — deterministic-audit progress events (SPEC
 * §4, trellis-ef85): the structured, **bounded** signal the audit core emits
 * while it walks the one-directional pipeline:
 *
 *   configure → discover → parse → measure → safeguards → score → assemble
 *
 * "Bounded" is the contract: the number of events is a function of the
 * pipeline shape (7 phases, the selected measured analyzers), never of
 * repository size — a 10-file repo and a 10,000-file repo emit the same number
 * of events, so renderers can never be flooded by a large workspace.
 *
 * Since the registry routing (trellis-1e66), the `measure` phase executes the
 * native capability registry's measured selection ({@see \Trellis\Analysis\Native}),
 * so analyzer events derive from that selected execution list: one event per
 * selected analyzer, in execution order, with `index`/`total` from the list
 * itself. {@see self::ANALYZER_IDS} is the explicit progress-id mirror of that
 * selection, and {@see self::analyzerProgressId()} maps registry ids onto it —
 * the orchestration tests pin the mirror against the registry so the two can
 * never drift apart.
 *
 * Events never alter control flow or the resulting report — a run with no sink
 * wired produces a byte-identical measurement payload (SPEC §3.5).
 *
 * Event shapes (`AuditEvent`, plain arrays keyed like upstream's union):
 *
 * - `{type: 'phase', phase: AuditPhase}`
 * - `{type: 'source-discovered', files, packages, excluded, unsupported}`
 * - `{type: 'syntax-built', files, functions, diagnostics}`
 * - `{type: 'analyzer', id: AnalyzerId, index, total}`
 * - `{type: 'measured', metrics, findings}`
 * - `{type: 'safeguards-inspected', results, findings}`
 * - `{type: 'scored', index, partial}`
 *
 * A sink (`AuditProgress`) is any `callable(array $event): void`.
 */
final class Progress
{
    /** The ordered pipeline stages {@see Audit::auditWorkspace()} walks (`AuditPhase`). */
    public const PHASES = ['configure', 'discover', 'parse', 'measure', 'safeguards', 'score', 'assemble'];

    /**
     * The measured analyzers the `measure` phase runs, in execution order — the
     * progress-id mirror of the native capability registry's measured
     * selection (every registered analyzer that declares metrics, ordered
     * prerequisites first; the safeguard inspection declares none and runs in
     * its own phase).
     */
    public const ANALYZER_IDS = ['complexity', 'dependency-graph', 'duplication', 'import-cycles'];

    /** The `trellis.` namespace every native registry analyzer id carries. */
    private const NATIVE_ID_NAMESPACE = 'trellis.';

    /**
     * The progress id of a native registry analyzer id (its id without the
     * `trellis.` namespace). Throws deterministically when the registry's
     * measured selection gains an analyzer this progress surface does not
     * mirror — the event contract stays explicit instead of silently widening.
     */
    public static function analyzerProgressId(string $registryId): string
    {
        $id = substr($registryId, strlen(self::NATIVE_ID_NAMESPACE));
        if (in_array($id, self::ANALYZER_IDS, true)) {
            return $id;
        }

        throw new LogicException("native analyzer \"{$registryId}\" has no progress id in ANALYZER_IDS");
    }
}
