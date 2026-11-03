<?php

declare(strict_types=1);

namespace Trellis\Metrics;

/**
 * Port of src/metrics/types.ts (SPEC §5.1–5.2, trellis-fbc5): complexity &
 * erosion measurement types.
 *
 * This module family measures raw structural facts over the shared syntax
 * inventory ({@see \Trellis\Syntax\Inventory}): per-function cyclomatic
 * complexity, maximum nesting depth, and source size, plus structural erosion
 * (complexity weighted by size). It emits contract `MetricValue`s and
 * `Finding`s — **no scoring**: size and nesting are explanatory signals unless
 * the scoring formula explicitly includes them.
 *
 * Scope rules (binding, SPEC §3.1/§5.2):
 *
 * - Only `production` and `test` source sets are measured, and always
 *   **separately** — every metric id ends in the source set, and no number
 *   ever mixes the two.
 * - Aggregation functions → packages → repo scope uses **summed masses**,
 *   never averages of package percentages: a scope's eroded-mass share is
 *   `Σ eroded mass / Σ mass` over its functions, so a big package's erosion
 *   is never diluted by averaging it against tiny packages.
 * - Empty or function-free scopes produce documented finite values (counts,
 *   total mass: `0`) or `not-applicable` states (distributions, the
 *   eroded-mass share — a 0/0 ratio is meaningless), never crashes or silent
 *   zeros. A scope with parse diagnostics is `incomplete` with partial values
 *   instead — `not-applicable` never hides an analysis failure (SPEC §3.3).
 *
 * Shapes (plain arrays, upstream key order; the TS interfaces of types.ts):
 *
 * - FunctionMeasurement — one measured function: raw facts plus derived
 *   erosion mass.
 *   `['identity' => HotspotIdentity, 'path' => string, 'packagePath' => string,
 *     'sourceSet' => string, 'name' => string, 'kind' => string, 'range' => Range,
 *     'cc' => int, 'maxNesting' => int, 'sloc' => int, 'mass' => float|int, 'eroded' => bool]`
 *   - `path`: repo-relative POSIX path of the owning file;
 *   - `packagePath`: owning package root from discovery (`.` for the repo root);
 *   - `name`: display name from the syntax inventory (`(anonymous)` when unnamed);
 *   - `range`: whole-node range (signature through closing brace), 1-based;
 *   - `cc`: cyclomatic complexity per the decision table in {@see Complexity} (minimum 1);
 *   - `maxNesting`: maximum control-structure nesting per the rule in {@see Complexity}
 *     (0 for a flat body);
 *   - `sloc`: code-classified lines within `range` (whole node, nested function
 *     bodies included — the documented size rule). Comment-only and blank lines
 *     never count; multiline literals count on every line they occupy (the
 *     syntax layer's token classification);
 *   - `mass`: `CC × sqrt(SLOC)` (SPEC §5.2), unrounded — round only at emission;
 *   - `eroded`: true when `cc > EROSION_CC_THRESHOLD`.
 * - CcDistribution — p50/p90/max of a non-empty CC sample (nearest-rank; see
 *   {@see Erosion}): `['p50' => int, 'p90' => int, 'max' => int]`.
 * - MassAggregate — summed-mass aggregate over a set of functions in one
 *   package or one whole source-set scope. `erodedShare` is `null` exactly
 *   when `mass === 0` (no functions) — the ratio is then not-applicable, not 0:
 *   `['files' => int, 'sloc' => int, 'functionCount' => int, 'mass' => float|int,
 *     'erodedMass' => float|int, 'erodedCount' => int, 'erodedShare' => float|int|null]`
 *   (`files`: files contributing; `sloc`: sum of file code-line counts —
 *   file-level SLOC, not function ranges).
 * - PackageAggregate — `['packagePath' => string] + MassAggregate`.
 * - ScopeAggregate — one source set's aggregate: repo-level sums plus the
 *   per-package breakdown:
 *   `MassAggregate + ['sourceSet' => string, 'diagnosticFiles' => list<string>,
 *     'cc' => CcDistribution|null, 'maxNesting' => int|null, 'packages' => list<PackageAggregate>]`
 *   (`diagnosticFiles`: files in this scope that produced parse diagnostics —
 *   partial measurement; `packages` sorted by `packagePath`).
 * - ComplexityAnalysis — the full complexity & erosion measurement of one
 *   audit: `['functions' => list<FunctionMeasurement>, 'scopes' => ['production' =>
 *   ScopeAggregate, 'test' => ScopeAggregate], 'metrics' => list<MetricValue>,
 *   'findings' => list<Finding>]`:
 *   - `functions`: every measured function, in inventory (sorted path, then
 *     source) order;
 *   - `metrics`: contract metric values (SPEC §6.1), sorted by id; ids end in
 *     the source set;
 *   - `findings`: `complexity.hotspot` findings (SPEC §6.2) for every eroded
 *     function, ranked by mass (descending; ties by path, line, name) —
 *     production and test functions ranked in one deterministic order, with
 *     the source set carried in `facts`.
 */
final class Types
{
    /**
     * Functions with CC **strictly greater** than this threshold carry eroded
     * mass and surface as `complexity.hotspot` findings (SPEC §5.2 "CC > 10").
     */
    public const EROSION_CC_THRESHOLD = 10;
}
