# Parity: corpus (fixed validation corpus)

Package: the fixed PHP validation corpus, peer of upstream `corpus/`
(trellis @ `5dc9442`, SPEC §14 stage 10 / trellis-e924). Paths: `corpus/**`,
this file. Design authority: upstream `SPEC.md` §5 and §14,
`corpus/README.md`, `docs/corpus-validation.md`; PHP semantics:
`docs/porting/conventions.md` §6.

## 1. File map

Upstream paths are relative to the upstream repo; PHP paths to the
trellis-php repo. `F/` = `corpus/fixtures/`.

| upstream | trellis-php |
|---|---|
| `corpus/README.md` | `corpus/README.md` (adapted; adds hand-verified PHP design facts and a validator-wave TODO) |
| `corpus/manifest.json` | `corpus/manifest.json` (identical content except `$comment` and the self entry id) |
| `F/clean-small/package.json` | `F/clean-small/composer.json` |
| `F/clean-small/src/temperature.ts` | `F/clean-small/src/Temperature.php` |
| `F/clean-small/src/convert.ts` | `F/clean-small/src/Convert.php` |
| `F/clean-small/src/temperature.test.ts` | `F/clean-small/tests/TemperatureTest.php` |
| `F/clone-base/package.json` | `F/clone-base/composer.json` |
| `F/clone-base/src/invoice.ts` | `F/clone-base/src/Invoice.php` |
| `F/clone-base/src/shipping.ts` | `F/clone-base/src/Shipping.php` |
| `F/clone-base/src/index.ts` | `F/clone-base/src/Quote.php` |
| `F/clone-removed/package.json` | `F/clone-removed/composer.json` |
| `F/clone-removed/src/invoice.ts` | `F/clone-removed/src/Invoice.php` |
| `F/clone-removed/src/shipping.ts` | `F/clone-removed/src/Shipping.php` |
| `F/clone-removed/src/index.ts` | `F/clone-removed/src/Quote.php` |
| `F/branch-base/package.json` | `F/branch-base/composer.json` |
| `F/branch-base/src/grade.ts` | `F/branch-base/src/Grade.php` |
| `F/branch-base/src/label.ts` | `F/branch-base/src/Label.php` |
| `F/branch-base/src/index.ts` | `F/branch-base/src/Scorecard.php` |
| `F/branch-grown/package.json` | `F/branch-grown/composer.json` |
| `F/branch-grown/src/grade.ts` | `F/branch-grown/src/Grade.php` |
| `F/branch-grown/src/label.ts` | `F/branch-grown/src/Label.php` |
| `F/branch-grown/src/index.ts` | `F/branch-grown/src/Scorecard.php` |
| `F/acyclic/package.json` | `F/acyclic/composer.json` |
| `F/acyclic/src/a.ts` | `F/acyclic/src/Handler.php` |
| `F/acyclic/src/b.ts` | `F/acyclic/src/Service.php` |
| `F/acyclic/src/c.ts` | `F/acyclic/src/Repository.php` |
| `F/acyclic/src/d.ts` | `F/acyclic/src/Store.php` |
| `F/cyclic/package.json` | `F/cyclic/composer.json` |
| `F/cyclic/src/a.ts` | `F/cyclic/src/Handler.php` |
| `F/cyclic/src/b.ts` | `F/cyclic/src/Service.php` |
| `F/cyclic/src/c.ts` | `F/cyclic/src/Repository.php` |
| `F/cyclic/src/d.ts` | `F/cyclic/src/Store.php` |
| `F/dilution-base/package.json` | `F/dilution-base/composer.json` |
| `F/dilution-base/src/invoice.ts` | `F/dilution-base/src/Invoice.php` |
| `F/dilution-base/src/shipping.ts` | `F/dilution-base/src/Shipping.php` |
| `F/dilution-base/src/legacy.ts` | `F/dilution-base/src/Legacy.php` |
| `F/dilution-base/src/index.ts` | `F/dilution-base/src/Quote.php` |
| `F/dilution-grown/package.json` | `F/dilution-grown/composer.json` |
| `F/dilution-grown/src/{invoice,shipping,legacy,index}.ts` | `F/dilution-grown/src/{Invoice,Shipping,Legacy,Quote}.php` |
| `F/dilution-grown/src/clean/index.ts` | `F/dilution-grown/src/Clean/Entry.php` |
| `F/dilution-grown/src/clean/many-clean.ts` | `F/dilution-grown/src/Clean/Helpers.php` |
| `F/test-separation/package.json` | `F/test-separation/composer.json` |
| `F/test-separation/src/calc.ts` | `F/test-separation/src/Calc.php` |
| `F/test-separation/src/index.ts` | `F/test-separation/src/Combine.php` |
| `F/test-separation/src/eroded-helper.test.ts` | `F/test-separation/tests/ErodedHelperTest.php` |
| `F/test-separation/src/invoice-fixture.test.ts` | `F/test-separation/tests/InvoiceFixtureTest.php` |
| `F/test-separation/src/shipping-fixture.test.ts` | `F/test-separation/tests/ShippingFixtureTest.php` |
| `F/incomplete-parse/package.json` | `F/incomplete-parse/composer.json` |
| `F/incomplete-parse/src/broken.ts` | `F/incomplete-parse/src/Broken.php` |
| `F/incomplete-parse/src/ok.ts` | `F/incomplete-parse/src/Ok.php` |
| manifest entry `trellis-self` (path `..`) | manifest entry `trellis-php-self` (path `..`) |
| `docs/corpus-validation.md` | not in this package — validator wave (see open items) |
| `scripts/validate-corpus.ts`, `scripts/corpus-report.ts` (+ tests) | not in this package — validator wave |

## 2. Behavioural differences

- **Workspaces.** `package.json` (name + version) → `composer.json` with
  name `trellis-corpus/<id>`, `type: project`, `license`, a PSR-4
  `autoload` block, and — for fixtures with tests — `autoload-dev` plus
  `require-dev: phpunit/phpunit`. No `scripts` (upstream has none either),
  so safeguards see no configured checks, as upstream.
- **Free functions → final classes with static methods.** PHP autoloading
  is class-based, so each upstream module's exported functions become
  `public static` methods of one `final class` per file
  (`invoiceTotal` → `Invoice::total`, `shippingCost` → `Shipping::cost`,
  `grade` → `Grade::letter`, `label` → `Label::format`, `a/b/c/d` →
  `Handler::handle`/`Service::run`/`Repository::fetch`/`Store::read`). Each
  fixture family uses one namespace (`Corpus\CloneRemoval`,
  `Corpus\BranchGrowth`, `Corpus\CycleIntroduction`, `Corpus\Dilution`,
  `Corpus\CleanSmall`, `Corpus\TestSeparation`, `Corpus\IncompleteParse`),
  shared by both sides of a pair so unchanged files stay byte-identical.
- **Edges are symbol references, not imports (§6.5).** Every upstream
  `import` becomes a same-namespace static call (a runtime edge). The cycle
  flip is `Store::read`: `return 0;` → `return Handler::handle() * 0;`
  (upstream: `d.ts` gains `import { a }` and `return a() * 0;`). Like
  upstream, the cyclic fixture recurses if executed; it is an audit input.
- **Clone bodies grew one line.** PHP has no `const`/`let` tokens and
  `Math.round(x * 100) / 100` becomes `round($x * 100) / 100`, so a literal
  port of the invoice/shipping body is ~100 normalized tokens — too close to
  the 100-token minimum. Both clone bodies (and the test-separation copies)
  add the same realistic minimum-charge line
  (`$total = max($total, $fee * 2);` / `$cost = max($cost, $base * 2);`):
  the method alone is 111 normalized tokens, the maximal run (whole file
  after `<?php`) 126. CC is unchanged (5).
- **Tests move to `tests/`.** Upstream colocates `*.test.ts` in `src/`; the
  PHP peers are `tests/<Name>Test.php` PHPUnit classes (classified `test` by
  both the `tests/` ancestor and the `Test.php` suffix, §6.1). They carry
  real, passing test methods (verified with PHPUnit in a scratch run) next
  to the upstream helper bodies, which become `private static` helpers.
  Consequences: the test-separation clone is the whole test file (158
  tokens, lines 3–37), `ErodedHelperTest` references production `Combine`
  (a test → production runtime edge; no cycle), and test files reference
  the external `PHPUnit\Framework\TestCase` (recorded by name, never
  resolved; vendor is absent).
- **Branch growth.** `Math.floor(score / 20)` → `intdiv($score, 20)`;
  template literals → interpolated strings (`"grade:{$letter}"`,
  `"B{$cut}"`); `else if` → `elseif` (counted once either way). The CC
  decisions are the same 13 as upstream (CC 3 → 14 under §6.3).
- **Dilution clean module.** The 22 upstream helpers are ported to PHP
  built-ins with the same names and intent. Per-helper CC can differ
  (`lastOf` gains a ternary for the empty case; `sumList` uses
  `array_sum`; `joinPath`/`initials` use `fn` arrow functions, which are
  their own CC-1 inventory entries). All stay ≤ CC 2, so CC max (12),
  eroded count (1) and clone count (1) are unchanged by the addition.
  Upstream `clean/index.ts` imports a non-existent `cleanFn0`; the PHP
  `Clean\Entry::clean` calls an existing helper (`Helpers::clampPositive`)
  so the edge resolves.
- **Syntax error.** `export const nope = ;` → namespaced
  `const NOPE = ;` (a genuine PHP parse error; `php -l` and
  nikic/php-parser's `Collecting` handler both report it on line 7).
- **Self entry.** `trellis-self` → `trellis-php-self` so PHP measurements
  are never confused with upstream's recorded trellis numbers. Budgets are
  upstream's values, except the self entry's runtime: upstream's target is
  10,000 ms, and trellis-php's own checkout outgrew it (median 17,976 ms on
  2026-11-27, 339 production files), so `trellis-php-self` `maxMedianMs` is
  36,000 (twice the measured median; `docs/corpus-validation.md`, "Budget
  re-baseline"). This is a target that differs from upstream's by design: the
  two self entries audit different codebases.

## 3. No direct peer

- `version` in `package.json`: dropped (composer discourages a `version`
  field in root packages; it has no metric effect).
- TypeScript type annotations / generics (`lastOf<T>`, `readonly T[]`):
  expressed as PHP native types plus `@param`/`@return` docblocks (comments,
  so invisible to duplication and line classification as code).
- Upstream's reliance on module-level import resolution (the unresolved
  `cleanFn0` named import still resolving to its file) has no PHP peer;
  handled as described above.
- Upstream's Linux VmHWM peak-RSS measurement belongs to the harness, not
  the corpus; recorded as an open item.

## 4. Tests

- Upstream `scripts/validate-corpus.test.ts` (harness tests that also
  exercise this corpus) is not part of this package; it is ported with the
  harness by the validator wave. Its `toContain("trellis-self")` assertion
  must become `trellis-php-self`.
- The fixture tests (`F/clean-small/tests`, `F/test-separation/tests`) are
  audit inputs, not trellis-php tests: `phpunit.xml` only scans `./tests`.
  They were run once in a scratch PHPUnit invocation (4 tests, all
  passing) to confirm they are realistic.
- Verification performed in scratch (not committed): `php -l` on every
  fixture file (all pass except the intentional `Broken.php`); CC per
  function via a nikic/php-parser visitor implementing §6.3; normalized
  token runs via `PhpToken::tokenize` + §6.4 normalization (all pairs of
  positions, maximal runs); edges via `NameResolver` + §6.5 runtime/type
  classification and SCC; pair `diff -r` shows only the controlled change
  plus the composer package name. Results are recorded in
  `corpus/README.md` ("Hand-verified design facts").

## 5. Open items

- **Validator wave:** port `scripts/validate-corpus.ts` /
  `corpus-report.ts` (+ tests) to PHP, run the corpus, write
  `docs/corpus-validation.md`, and replace the TODO block in
  `corpus/README.md` with recorded numbers; `--no-self` must filter
  `trellis-php-self`.
- **Root `trellis.yaml`** (not owned here) must exclude `corpus/**` from
  the self-audit, as upstream does; otherwise the duplicate class names
  across fixtures become ambiguous resolutions (unresolved → incomplete
  cycles) and the intentional clones/cycle/parse error pollute the dogfood
  score.
- **Quality gates** (php-cs-fixer, PHPStan, coverage, trellis dogfood —
  later wave) must exclude `corpus/**`; fixtures intentionally declare the
  same FQCNs in several workspaces and contain a parse error.
- **Budgets** are upstream's (2000 ms / 512 MiB per fixture, 1024 MiB
  self), but the self runtime budget is 36,000 ms since 2026-11-27 (the
  10,000 ms of upstream failed; measured on Windows only, a Linux CI
  measurement should confirm it). Peak memory on Windows/XAMPP has no VmHWM; the harness
  must document its PHP measurement (e.g. `memory_get_peak_usage(true)` vs
  OS RSS) before budgets are recalibrated.
- **`incomplete-parse` index 100** is kept from upstream; it holds only if
  the engine marks complexity/erosion, duplication and cycle metrics
  `incomplete` for a file with parse diagnostics (SPEC §5.4, §7). To be
  confirmed by the first run.
- **§6.4 `true`/`false`/`null`:** the conventions exclude them from the
  identifier placeholder but do not say whether they share one token id
  (`T_STRING`) or keep their text. The corpus is insensitive to this (the
  clone pairs use the same keyword at the same positions), but the
  duplication package should state its choice.
- Optional: once the engine runs, the hand-verified CC values (3 → 14,
  12, 5) could be pinned as manifest checks on pair entries; upstream
  pins them only in its record, so the manifest mirrors upstream for now.
