# corpus/ — the fixed PHP validation corpus

The fixed corpus of SPEC §14 stage 10 (upstream trellis-e924), ported to PHP:
a small, reproducible set of representative PHP workspaces that validates the
deterministic audit's score behavior and performance. It is the peer of
upstream `corpus/` (trellis @ `5dc9442`); every upstream fixture has exactly
one PHP peer with the same id, role and controlled change. The measured
record (environment, revisions, sizes, runtime/memory observations, budgets,
paired-refactor results) lives in
[`docs/corpus-validation.md`](../docs/corpus-validation.md); the summary is in
"Recorded numbers" below.

## Layout

- `manifest.json` — the corpus definition: entries, per-entry runtime and
  peak-memory budgets, single-entry review checks, and the paired-refactor
  expectations. Same schema and content as upstream's manifest; only the
  self entry differs (`trellis-php-self`).
- `fixtures/<id>/` — committed mini composer workspaces: a `composer.json`
  with a PSR-4 `autoload` block (plus `autoload-dev` and `tests/` where the
  upstream fixture has test files), and `src/`. Each fixture family has its
  own namespace under `Corpus\`. Each pair's `before`/`after` fixtures are
  identical except for the one controlled change (and the composer package
  name, as upstream's `package.json` names differ):
  - `clone-base` / `clone-removed` (`Corpus\CloneRemoval`) — a cross-file
    type-2 clone pair (`Invoice::total` / `Shipping::cost`), deduplicated in
    `after` by delegating `Invoice::total` to `Shipping::cost` (clone
    removal).
  - `branch-base` / `branch-grown` (`Corpus\BranchGrowth`) — one method,
    `Grade::letter`, grown past the erosion threshold (CC 3 → 14),
    everything else identical (branch growth).
  - `acyclic` / `cyclic` (`Corpus\CycleIntroduction`) — a four-class layer
    `Handler → Service → Repository → Store` (static calls); `after` flips
    `Store::read` from `return 0;` to a static call `Handler::handle()`,
    closing the cycle (cycle introduction).
  - `dilution-base` / `dilution-grown` (`Corpus\Dilution`) — a sloppy core
    (one hotspot `Legacy::classify`, one clone pair `Invoice`/`Shipping`);
    `after` adds a large clean module `src/Clean/` (score-dilution review).
  - `clean-small` (`Corpus\CleanSmall`) — a tiny clean repo with one
    PHPUnit test (small-repo behavior).
  - `test-separation` (`Corpus\TestSeparation`) — clean production, heavily
    cloned and eroded tests under `tests/*Test.php` (test separation).
  - `incomplete-parse` (`Corpus\IncompleteParse`) — one file with a genuine
    syntax error (`src/Broken.php`: `const NOPE = ;`) plus one valid file
    (incomplete-analysis handling).
- `trellis-php-self` — the enclosing trellis-php checkout at the recorded
  revision (the real-repo anchor, path `..`). `corpus/**` is excluded
  from its discovery by the repo's own `trellis.yaml` — the fixtures deliberately declare the same class names in
  several workspaces, intentional clones, a cycle and a broken file.

Fixture clone bodies are deliberately **structurally heterogeneous**: after
identifier/literal normalization (conventions §6.4), any templated
repetition (repeated branch blocks, generated method families) is itself a
clone and would pollute the controlled change. Corpus fixtures are audit
*inputs* — they are excluded from the repo's own lint, static analysis,
duplication and coverage gates on purpose, and trellis-php's own test suite
(`phpunit.xml` → `./tests`) never runs the fixture tests. The fixture tests
are nevertheless real, passing PHPUnit tests.

## Hand-verified design facts

Counted under conventions §6.3–§6.5 by hand and confirmed with throwaway
scripts (nikic/php-parser visitor for CC, `PhpToken::tokenize` with the §6.4
normalization for clone runs, a NameResolver reference walk for edges).
These are the controlled quantities; they are not engine output.

**CC per function (§6.3).** Every function not listed has CC 1.

| fixture | function | CC | decisions counted |
|---|---|---|---|
| clone-base, dilution-* | `Invoice::total`, `Shipping::cost` | 5 | 4 × `if` |
| clone-removed | `Invoice::total` | 1 | — |
| clone-removed | `Shipping::cost` | 5 | 4 × `if` |
| branch-base | `Grade::letter` | 3 | 2 × `if` |
| branch-grown | `Grade::letter` | 14 | 13 decisions, listed below |

The `branch-grown` count in full: `if ($score < 0)`, `if ($score >= 10)`,
`elseif ($score < 5)`, `case 1`, `case 2`, `while`, the `&&` in the `while`
condition, `for`, the `if` inside the `for`, `if ($score > 92 …)`, the `&&`
in that condition, `if ($score > 96)`, the final `?:` ternary — 13
decisions, CC 14 (`default` and `break` are not counted).

| fixture | function | CC | decisions |
|---|---|---|---|
| dilution-*, test-separation (`tests/ErodedHelperTest.php`) | `Legacy::classify` / `ErodedHelperTest::classify` | 12 | `if ($n < 0)`, `if ($n === 0)`, `elseif`, `case 0`, `case 1`, `while`, `for`, `if` in `for`, `if ($n > 50 …)`, its `&&`, the final ternary |
| dilution-grown | `Helpers::pad2`, `pluralize`, `lastOf`, `average`, `truncate` | 2 | one ternary each |
| test-separation | `InvoiceFixtureTest::invoiceTotal`, `ShippingFixtureTest::shippingCost` | 5 | 4 × `if` |

So production CC max is 5 → 5 (clone pair), 3 → 14 (branch pair), 1 → 1
(cycle pair), 12 → 12 (dilution pair); exactly one function exceeds CC 10
in `branch-grown`, in both dilution fixtures, and in the test set of
`test-separation` (none in its production set).

**Clone regions (§6.4, ≥ 100 normalized tokens and ≥ 3 lines).**

| fixture (set) | members | maximal shared normalized run | method body alone |
|---|---|---|---|
| clone-base, dilution-base, dilution-grown (production) | `src/Invoice.php` ↔ `src/Shipping.php`, lines 3–30 each | 126 tokens (whole file after `<?php`) | 111 tokens, lines 9–29 |
| test-separation (test) | `tests/InvoiceFixtureTest.php` ↔ `tests/ShippingFixtureTest.php`, lines 3–37 each | 158 tokens (whole file after `<?php`) | 111 tokens, lines 16–36 |

Every other shared normalized run, within or across files of the same
source set, is at most 34 tokens in every fixture (`clone-removed`: 31;
`dilution-grown` clean module: 27 across files, 24 within `Helpers.php`;
`test-separation`: 23 between the eroded helper and the clone files), so
no unintended clone exists. `clone-removed` has no shared run ≥ 100.

**Dependency edges (§6.5).** All edges are runtime (static calls); every
reference resolves inside the fixture (no unresolved local edge). The only
external reference is `PHPUnit\Framework\TestCase` in the test files.

- `acyclic`: `Handler → Service → Repository → Store`; no cycle.
- `cyclic`: the same plus `Store → Handler` (the static call
  `Handler::handle()` in `Store::read`) — one runtime cycle group of all
  four modules.
- clone pair: `Quote → Shipping`, `Quote → Invoice`; `clone-removed` adds
  `Invoice → Shipping`. No cycle in either.
- branch pair: `Scorecard → Label`, `Scorecard → Grade`. Dilution pair:
  `Quote → Shipping | Invoice | Legacy`; `dilution-grown` adds
  `Clean\Entry → Clean\Helpers`. test-separation: `Combine → Calc`,
  `tests/ErodedHelperTest → Combine`. clean-small: `Convert → Temperature`,
  `tests/TemperatureTest → Temperature`.

**incomplete-parse.** `php -l src/Broken.php` fails (`unexpected token ";"`
on line 7) and nikic/php-parser with `ErrorHandler\Collecting` records one
error there; `src/Ok.php` is valid. Every other fixture file passes
`php -l`.

## Recorded numbers

Recorded 2026-10-27 by `php scripts/validate-corpus.php --runs 3` (analyzer
0.3.0, scoring 0.2.0-provisional, schema 1.2.0; PHP 8.3.13, nikic/php-parser
5.9.0, win32 x64, Intel Core i7-8700K, 32 GiB; corpus revision: no commit
yet, recorded as `unknown`). The full record, with the per-entry sizes,
median runtime, peak memory and every paired-refactor metric table, is
[`docs/corpus-validation.md`](../docs/corpus-validation.md). Every manifest
check and pair expectation held, and every entry stayed within its budget.

| entry | index | median ms | peak MiB |
|---|---|---|---|
| clean-small | 0 | 91 | 8 |
| clone-base → clone-removed | 16 → 0 | 96 → 92 | 8 |
| branch-base → branch-grown | 0 → 26 | 89 → 95 | 8 |
| acyclic → cyclic | 0 → 12 | 105 → 96 | 8 |
| dilution-base → dilution-grown | 42 → 42 | 106 → 127 | 8 → 10 |
| test-separation | 0 | 110 | 8 |
| incomplete-parse | 100 (partial) | 87 | 8 |
| trellis-php-self | 50 | 8,908 | 326 |

Engine values for the design expectations below (all are manifest checks
or pair expectations except where marked):

- `clean-small`, `test-separation`, `branch-base`, `acyclic`,
  `clone-removed`: index 0 — confirmed.
- `clone-removal`: index 16 → 0 (as upstream); duplication groups 1 → 0,
  density 0.8525 → 0, duplicated lines 52 → 0.
- `branch-growth`: index 0 → 26 (as upstream); CC max 3 → 14, eroded
  count 0 → 1, eroded share 0 → 0.9551.
- `cycle-introduction`: index 0 → 12 (as upstream); cycle groups 0 → 1,
  modules 0 → 4, density 0 → 1.
- `dilution`: index 42 → 42 (as upstream). `dilution-grown` keeps both
  production densities above saturation: duplication 0.2464 (> 0.15) and
  eroded share 0.3907 (> 0.25); the scratch-model estimates were ≈ 0.25 and
  ≈ 0.39.
- `test-separation`: test duplication density 0.5794 (> 0.4; estimate
  ≈ 0.58), test eroded count 1, production groups 0.
- `incomplete-parse`: `incomplete`, `partial`, complexity functions
  `incomplete`, index 100 — the parse diagnostic rolls up into every scored
  dimension (SPEC §5.4, §7).

Budgets (upstream's fixtures 2000 ms / 512 MiB, self 10000 ms / 1024 MiB)
were confirmed unchanged on 2026-10-27. Peak memory is the child process's
`memory_get_peak_usage(true)` (Windows has no VmHWM), so it reads lower
than an RSS figure. The self-audit ran close to its runtime budget on this
machine (8.6–9.5 s); see the record's budget review.

Re-measured 2026-11-27, when `composer check:perf` became a gate (same
machine and runtime, revision `e0a3d94` plus the gate changes, CPU load
7–39 % with one audit running; method and runs in the record's "Budget
re-baseline"):

| entry | index | median ms (5 runs) | peak MiB |
|---|---|---|---|
| fixtures (11 entries) | as above | 111–151 | 8–10 |
| trellis-php-self (339 prod files, 37,008 SLOC) | 36 | 17,976 (runs 17,357–18,546; 3 runs: 18,277) | 630 |

The self entry had outgrown its 10,000 ms budget, so its `maxMedianMs` is
now **36,000** (twice the 5-run median, rounded up to the next 1,000 ms);
every other budget passed and is unchanged.

## Running the validation

`scripts/validate-corpus.php` (peer of upstream `scripts/validate-corpus.ts`,
with `scripts/corpus-report.php` rendering the record) audits every entry
through the same audit core the CLI and SDK use — no model, no network, no
project commands, no `composer install` in fixtures — measures wall time
and peak memory per run in a fresh child process, checks each entry against
its manifest budget, and asserts the paired expectations and review checks.

```bash
composer check:perf                                          # the check:all gate: the line below
php scripts/validate-corpus.php                              # exit 0 = corpus validates
php scripts/validate-corpus.php --runs 3 --out record.json   # write the JSON record
php scripts/validate-corpus.php --no-self                    # skip trellis-php-self
```

## Changing the corpus

Fixture changes are measurement-semantics changes: keep pairs identical
except for their controlled change, re-run the validation, and update
`docs/corpus-validation.md`, the hand-verified facts above, and any
calibrated constants in the same commit. Re-verify that clone regions keep
≥ 100 normalized tokens and that no other shared run approaches 100.
External corpus acquisition (cloning outside repositories) is a separate
preparation step and never part of an audit (SPEC §14).
