# Count calibration

[Back to the README](../README.md)

trellis-php uses upstream trellis's scoring formula unchanged: scoring
version **0.2.0-provisional**, the same weights, density saturations and
count scales. The formula was calibrated upstream (trellis-831b) on
TypeScript repositories. That record is kept below as **upstream evidence**.
trellis-php has not recalibrated it on PHP repositories.

## Status for PHP

- **Formula parity.** `Trellis\Scoring\Sloppiness::scoreSloppiness()`
  produced identical output to upstream's `scoreSloppiness`, explanation
  strings included, on 400 random complete-metric and 300 random
  mixed-state fixtures ([standards-guides-scoring parity](parity/standards-guides-scoring.md)).
- **Controlled checks.** `tests/Scoring/CountCalibrationTest.php` ports
  upstream's four calibration tests: the historical sensitivity case,
  strict count gradients through 100,000 counts, unchanged count
  contributions when densities drop by 1,000 times, and the synthetic
  equal-size profiles below.
- **PHP corpus.** The fixed PHP corpus confirms every paired-refactor
  direction and reproduces upstream's index moves exactly: clone removal
  16 → 0, branch growth 0 → 26, cycle introduction 0 → 12, dilution 42 → 42,
  clean-small and test-separation 0, incomplete-parse 100 and partial
  ([corpus validation](corpus-validation.md)).
- **Not done.** No PHP repositories were measured to test whether the
  weights, saturations and scales discriminate PHP codebases as intended.
  PHP code differs structurally (one class per file, methods instead of
  free functions, `elseif` and `match` decisions), so the constants remain
  provisional for PHP. A recalibration would be a scoring-version bump with
  its own corpus validation (SPEC §7).

## Decision and invariants (upstream, unchanged)

Upstream replaced the three hard-capped count terms with a bounded
logarithmic curve: `b = ln(1 + count / scale)`; normalized count burden is
`100 * b / (1 + b)`. Scales retain the former thresholds (20 eroded
functions, 15 clone groups, 5 cycle groups), preserving approximately the
old slope near zero. Density thresholds, dimension weights and 50/50 term
shares are unchanged.

No finite count saturates mathematically. In floating-point arithmetic and
the rounded integer headline, sufficiently small changes can still
disappear. There is no intended 50-point floor for large repositories. Size
alone never contributes; persistent counts do, with diminishing marginal
weight.

Each term is non-decreasing in its own raw metric. The count derivative is
`100 / ((scale + count) * (1 + b)^2)`, positive for nonnegative counts.
Positive weights and monotone rounding preserve this property in the index
when other metrics are held fixed. Adding clean code never changes a count
contribution. Unsaturated densities can decrease: SPEC §7 preserves count
weight, not a constant total score under arbitrary clean additions.

Upstream's rationale for this curve: higher linear caps merely relocate the
flat region; a smaller count share retains the cutoff and weakens
non-dilution; per-kloc counts dilute with clean additions; a simple
`count/(count+scale)` curve approaches its ceiling too quickly for the
observed 92-times-cutoff clone count. The bounded log retains headroom
without fitting arbitrary new cutoffs to three repositories. It remains
provisional, not an empirically validated maintenance-cost model.

## Measured repository evidence (upstream, TypeScript)

Recorded 2026-09-17 with upstream analyzer 0.2.1, scoring
0.2.0-provisional, Bun 1.3.14, TypeScript 6.0.3, macOS arm64. These are
local workspace audits of TypeScript repositories, not controlled
equal-size experiments. Old/new apply both formulas to the same complete
metrics, isolating scoring from analyzer changes.

| workspace | production files / sloc | eroded / clone / cycle counts | old saturated count terms | old index | new index |
|---|---|---|---|---|---|
| trellis | 165 / 15,873 | 25 / 18 / 0 | erosion, duplication | 58 | 36 |
| burrow | 126 / 18,416 | 55 / 24 / 0 | erosion, duplication | 70 | 51 |
| warren | 895 / 121,585 | 263 / 230 / 10 | all three | 85 | 70 |

| workspace | erosion share / duplication density / cycle density | new normalized count terms |
|---|---|---|
| trellis | 0.143032 / 0.040761 / 0 | 44.78 / 44.09 / 0 |
| burrow | 0.401066 / 0.047513 / 0 | 56.93 / 48.86 / 0 |
| warren | 0.304330 / 0.075059 / 0.027760 | 72.60 / 73.64 / 52.35 |

Upstream's historical warren inputs (263 / 1,381 / 10 counts and
0.3041 / 0.2059 / 0.0278 densities) score 93 under the former complete
formula and 78 under the new one; reducing only clone groups to 81 scores
76, versus an unchanged 93 previously.

## Controlled checks (ported)

The synthetic equal-size profiles in `tests/Scoring/CountCalibrationTest.php`
are arithmetic controls, **not measured source repositories**. They hold in
trellis-php exactly as upstream:

| nominal kloc | cleaner counts (erosion / clones / cycles) | worse counts | cleaner / worse indices |
|---|---|---|---|
| 1 | 1 / 1 / 0 | 20 / 15 / 5 | 4 / 70 |
| 10 | 10 / 10 / 0 | 200 / 150 / 50 | 14 / 85 |
| 100 | 100 / 100 / 0 | 2,000 / 1,500 / 500 | 28 / 91 |

Cleaner densities are 0.01 / 0.01 / 0; worse densities are 0.3 / 0.2 / 0.1.
Every worse profile saturated all old count terms, irrespective of size. No
new count term saturates. These tests prevent reintroducing a hidden cap.

## Duplication settings

Detection requires **100 normalized tokens and 3 lines per member**
(upstream's calibration, kept unchanged). In trellis-php, identifiers,
variables and qualified names normalize to one placeholder and literals to
another; `true`, `false` and `null` stay distinct; other PHP tokens keep
their token id. Comments, whitespace, open/close tags and inline HTML are
excluded. `use` import blocks and type declarations are **included** if
they meet the same minima. Type-1 and type-2 clones count; type-3 near
clones do not. Overlapping line coverage is unioned for density; group
counts follow normalized maximal runs with contained groups removed.
Production and tests are separate. A density from a jscpd gate is not
directly comparable without matching normalization, source exclusions,
minimum lines/tokens and grouping settings.

## Reproduction

```bash
vendor/bin/pest tests/Scoring
php scripts/validate-corpus.php --runs 1 --out /tmp/corpus.json
php bin/trellis audit /path/to/php-project --json --out /tmp/project.json
```
