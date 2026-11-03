# Corpus validation record (SPEC §14)

[Back to the README](../README.md)

The fixed PHP corpus that validates the deterministic audit's score
behavior and performance. It is the peer of upstream trellis's corpus
(trellis-e924): every upstream fixture has one PHP peer with the same id,
role and controlled change. The corpus lives in [`corpus/`](../corpus/README.md)
(definition: `corpus/manifest.json`); the harness is
`scripts/validate-corpus.php` (report rendering in
`scripts/corpus-report.php`); the paired expectations are also asserted by
`tests/Scripts/ValidateCorpusTest.php`.

## Method

Every entry is audited through the same `Audit::auditWorkspace()` core the
CLI and SDK fold. **No model judgments, no network access and no project
commands occur during an audit**; the corpus is the committed fixtures under
`corpus/fixtures/` plus the trellis-php checkout itself. No `composer
install` runs in any fixture. Timing and peak memory are record metadata
only and never enter a measurement payload (SPEC §3.5).

Each entry was measured three times (`--runs 3`), each run in a fresh child
process (`php -d memory_limit=1G scripts/validate-corpus.php --measure …`).
Runtime is the median wall time of the audit call in milliseconds. Memory
is the maximum of the child's `memory_get_peak_usage(true)` — the Zend
allocator peak, the same measure on every OS. Upstream recorded Linux peak
RSS (VmHWM), which includes the runtime's own resident image, so the two
memory columns are not comparable.

## Environment

| fact | value |
|---|---|
| recorded | 2026-10-27 |
| corpus revision | no commit yet (the harness records `unknown`); fixtures as committed in the working tree |
| analyzer / scoring / schema versions | 0.3.0 / 0.2.0-provisional / 1.2.0 |
| runtime | PHP 8.3.13 ZTS CLI (opcache not loaded), nikic/php-parser 5.9.0, win32 x64 |
| machine | Intel Core i7-8700K @ 3.70 GHz, 32 GiB |

## Corpus entries, observations, and budgets

Source sizes are the audited production coverage (test-set sizes in
parentheses where present). Budgets are upstream's explicit targets,
carried over unchanged in `corpus/manifest.json`; every entry is within its
budget.

| entry | prod files | prod sloc | index | median ms | peak MiB | budget (ms / MiB) |
|---|---|---|---|---|---|---|
| clean-small | 2 (+1 test) | 22 (+11) | 0 | 91 | 8 | 2000 / 512 |
| clone-base | 3 | 61 | 16 | 96 | 8 | 2000 / 512 |
| clone-removed | 3 | 44 | 0 | 92 | 8 | 2000 / 512 |
| branch-base | 3 | 33 | 0 | 89 | 8 | 2000 / 512 |
| branch-grown | 3 | 60 | 26 | 95 | 8 | 2000 / 512 |
| acyclic | 4 | 36 | 0 | 105 | 8 | 2000 / 512 |
| cyclic | 4 | 36 | 12 | 96 | 8 | 2000 / 512 |
| dilution-base | 4 | 104 | 42 | 106 | 8 | 2000 / 512 |
| dilution-grown | 6 | 211 | 42 | 127 | 10 | 2000 / 512 |
| test-separation | 2 (+3 test) | 22 (+107) | 0 | 110 | 8 | 2000 / 512 |
| incomplete-parse | 2 | 12 | 100 (partial) | 87 | 8 | 2000 / 512 |
| trellis-php-self | 214 (+170 test) | 18,280 (+22,675) | 50 | 8,908 | 326 | 10,000 / 1024 |

PHP SLOC is higher than upstream's for the same fixtures: one class per
file, `namespace` lines and method signatures add code lines (upstream's
clean-small is 10 production SLOC, the PHP peer 22).

Budget review: the fixture budgets keep about 15× headroom on runtime and
50× on memory, so they are confirmed unchanged. The self-audit budget is
**tight on this machine**: the three runs took 8,557–9,481 ms against
10,000 ms. Parsing and the shared inventory dominate the self-audit
(phase split in [audit parity](parity/audit.md)). The
budget is kept as upstream's target; recalibrating it needs a CI (Linux)
measurement first. (Superseded for the self entry on 2026-11-27, below.)

### Budget re-baseline (2026-11-27)

`composer check:perf` (`php scripts/validate-corpus.php`, the manifest's 3
runs) became a conditional gate of `check:all`. By then the checkout had
grown to 339 production files (+281 test files), 37,008 production SLOC
(+39,305 test), and the self-audit failed its 10,000 ms budget: median
17,976 ms. The fixtures and every memory budget still passed.

Method: the same harness and machine as above (PHP 8.3.13 ZTS, nikic/php-parser
5.9.0, win32 x64, i7-8700K, 32 GiB; revision `e0a3d94` plus the uncommitted
gate changes), measured after another job's heavy audits had stopped. The
machine's CPU load (all processes, `Win32_Processor.LoadPercentage`, sampled
every 2 s) was 7–20 % at rest before the runs and 7–39 % (median 23 %)
during them; one audit child takes about 8 % of the 12 hardware threads, and
the sampler itself adds load. Two measurements, 5 and 3 runs:

| entry | median ms (5 runs) | runs ms | median ms (3 runs) | peak MiB |
|---|---|---|---|---|
| fixtures (11 entries) | 111–151 | 107–162 | 111–159 | 8–10 |
| trellis-php-self | 17,976 | 17,357 / 17,949 / 17,976 / 18,546 / 18,091 | 18,277 (17,925 / 19,105 / 18,277) | 630 |

Re-baselined budget: **only the failing one**, `trellis-php-self`
`maxMedianMs` 10,000 → **36,000 ms**, twice the 5-run median rounded up to
the next 1,000 ms. The margin covers the noise seen here (−4 % to +6 % around
that median), a slower or faster CI runner (no Linux measurement exists yet) and
growth of the checkout, and still fails a doubling. The memory budget stays
at 1,024 MiB (peak 630 MiB, 1.6× headroom); the fixture budgets stay at
2,000 ms / 512 MiB (13× and 51× headroom). After the change `composer
check:perf` exits 0 in 70 s (self median 18,680 ms).

The self-audit uses the repository's `trellis.yaml`, which excludes
`corpus/**`: the fixtures deliberately declare the same class names in
several workspaces, intentional clones, a cycle and a broken file. The
production score splits into complexity-erosion 39, duplication 3 and
import-cycle 8 points (eroded share 0.2528 across 58 eroded functions,
duplication density 0.0062 in 3 groups, 5 runtime cycle groups over 13
modules). Upstream's own self-audit (index 59 at `9ffe015`, scoring
0.1.0-provisional) measured a different codebase under an older formula and
is not comparable.

## Paired refactors

Each pair's fixtures are identical except for the one controlled change
(and the composer package name). Intended metrics move predictably; every
unrelated metric is exactly unchanged (the harness asserts both directions
and the equality claims, so "explainable" here means "zero delta"). Every
index move equals upstream's.

### clone-removal (index 16 → 0)

| metric | before | after | delta |
|---|---|---|---|
| duplication.density.production | 0.8525 | 0 | −0.8525 |
| duplication.groups.production | 1 | 0 | −1 |
| duplication.duplicated-lines.production | 52 | 0 | −52 |
| complexity.cc.max.production / erosion.eroded-count.production / import-cycle.groups | 5 / 0 / 0 | 5 / 0 / 0 | 0 |

The clone is the whole file after `<?php` in both members (126 normalized
tokens, `src/Invoice.php:3-30` ↔ `src/Shipping.php:3-30`). Upstream:
density 0.8837, 38 lines.

### branch-growth (index 0 → 26)

| metric | before | after | delta |
|---|---|---|---|
| complexity.cc.max.production | 3 | 14 | +11 |
| erosion.eroded-count.production | 0 | 1 | +1 |
| erosion.eroded-share.production | 0 | 0.9551 | +0.9551 |
| duplication.groups / duplicated-lines / import-cycle.groups | 0 | 0 | 0 |

The engine's CC 3 → 14 matches the hand count in
[`corpus/README.md`](../corpus/README.md). Upstream: eroded share 0.9604.

### cycle-introduction (index 0 → 12)

| metric | before | after | delta |
|---|---|---|---|
| import-cycle.density | 0 | 1 | +1 |
| import-cycle.groups | 0 | 1 | +1 |
| import-cycle.modules | 0 | 4 | +4 |
| complexity.cc.max / erosion.eroded-count / duplication.groups | 1 / 0 / 0 | 1 / 0 / 0 | 0 |

The cycle is closed by one static call (`Store::read` → `Handler::handle()`),
a runtime edge; the graph has no unresolved edge.

### dilution (index 42 → 42)

A large clean addition (107 production SLOC of varied low-complexity
helpers, CC ≤ 2, against a 104-SLOC sloppy core) dilutes both densities while every absolute
count holds, and the index does not move. Both densities remain above
their saturation thresholds (0.15 duplication, 0.25 erosion), so their
normalized contributions also remain constant:

| metric | before | after | delta |
|---|---|---|---|
| duplication.density.production | 0.5 | 0.2464 | −0.2536 |
| erosion.eroded-share.production | 0.5841 | 0.3907 | −0.1934 |
| erosion.eroded-count.production | 1 | 1 | 0 |
| duplication.groups.production | 1 | 1 | 0 |
| duplication.duplicated-lines.production | 52 | 52 | 0 |
| complexity.cc.max.production | 12 | 12 | 0 |

Upstream: 0.475 → 0.2171 and 0.5943 → 0.4103.

## Explicit reviews (acceptance criteria)

- **Score dilution.** The dilution pair stays at 42 while both densities
  fall by about a third to a half. Both densities remain saturated, so this
  example alone does not prove that count terms prevent all score dilution;
  count terms preserve their contribution as clean code is added, while
  unsaturated density contributions can still decrease (see
  [count calibration](count-calibration.md)).
- **Small-repo behavior.** `clean-small` (22 production SLOC) scores 0 with
  `complete` completeness. Empty scopes produce `not-applicable` ratios with
  complete zero counts rather than fake zeros or errors, and no metric is
  absent.
- **Test separation.** `test-separation` has clean production code and
  heavily cloned and eroded tests under `tests/*Test.php`: the index is
  exactly 0 while the test-set metrics are reported raw
  (`duplication.density.test = 0.5794`, `erosion.eroded-count.test = 1`,
  `duplication.groups.production = 0`). Upstream: test density 0.535. Test
  debt is visible and never offsets or inflates production debt (SPEC §3.1).
- **Incomplete-analysis handling.** `incomplete-parse` (one file with a
  genuine syntax error, `const NOPE = ;`) yields `completeness: incomplete`,
  a `partial` headline, `complexity.functions.production` `incomplete`, and
  the index published flagged at 100 (incomplete dimensions score at full
  weight, never as zero debt, SPEC §7). The remaining analyzers' findings
  stay usable.

Every manifest check and pair expectation held (`overall: ok`).

## Calibration decision (upstream evidence)

The minimum clone size of **100 normalized tokens and 3 lines** is
upstream's calibration (trellis-e924, 50 → 100 tokens on the upstream
TypeScript self-audit; upstream analyzer 0.1.0 → 0.2.0). That calibration is
upstream evidence and was not re-run on PHP. trellis-php keeps the
thresholds unchanged (conventions §6.4). Two PHP corpus facts are
consistent with it: fixture bodies are kept structurally heterogeneous
because templated repetition would itself clone under normalization (as
upstream found), and the corpus clone bodies needed one extra line to clear
100 normalized tokens because PHP has no `const`/`let` tokens
([corpus parity](parity/corpus.md)). The scoring constants are likewise
upstream's.

## Reproduce

```bash
php scripts/validate-corpus.php                          # exit 0 = corpus validates
php scripts/validate-corpus.php --runs 3 --out record.json   # this record
php scripts/validate-corpus.php --no-self                # fixtures only
```
