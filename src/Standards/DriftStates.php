<?php

declare(strict_types=1);

namespace Trellis\Standards;

/**
 * Port of src/standards/drift-states.ts — the drift-state vocabulary (SPEC
 * §11) and the `--fail-on drift` predicates (SPEC §12). Split from
 * {@see Drift} so the state list and the failing-state helpers — shared by
 * the engine, the renderers, the fleet, and the exit-code assessment — live in
 * one small, dependency-free class.
 *
 * Per-file drift outcome: `drift`/`missing` fail; the rest are clean. States
 * are plain strings equal to their JSON values.
 */
final class DriftStates
{
    /** Per-file drift outcome (SPEC §11). `drift`/`missing` fail; the rest are clean. */
    public const DRIFT_STATES = ['match', 'allowed-delta', 'drift', 'missing', 'extra'];

    /** The drift states that mean the target has fallen out of canonical sync. */
    public const FAILING_DRIFT_STATES = ['drift', 'missing'];

    /**
     * True when a per-state drift summary counts any failing-state file — the
     * `--fail-on drift` predicate (SPEC §12). Takes the summary (not the whole
     * report) so a drift report and a fleet entry's drift counts share one rule.
     *
     * @param array<string, int> $summary state => file count
     */
    public static function hasFailingDrift(array $summary): bool
    {
        foreach (self::FAILING_DRIFT_STATES as $state) {
            if (($summary[$state] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Count of files in a failing drift state (`drift` + `missing`), for messages.
     *
     * @param array<string, int> $summary state => file count
     */
    public static function failingDriftCount(array $summary): int
    {
        $count = 0;
        foreach (self::FAILING_DRIFT_STATES as $state) {
            $count += $summary[$state] ?? 0;
        }

        return $count;
    }
}
