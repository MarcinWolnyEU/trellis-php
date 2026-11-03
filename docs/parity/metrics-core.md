# Parity: metrics core — complexity, erosion, the complexity analyzer

Package: per-function cyclomatic complexity and maximum nesting, structural
erosion math, and the complexity/erosion analyzer that turns the shared syntax
inventory into contract metrics and ranked `complexity.hotspot` findings —
peer of upstream `src/metrics/{complexity,erosion,analyze,types}.ts`
(trellis @ `5dc9442`). Paths: `src/Metrics/{Complexity,Erosion,Analyze,Types}.php`,
`tests/Metrics/{Complexity,Erosion,Analyze,HotspotIdentity}Test.php`, this
file. Design authority: upstream `SPEC.md` §5.1–§5.2, §7.1,
`docs/hotspot-identity.md`; PHP semantics: `docs/porting/conventions.md` §6.3.

## 1. File map

| upstream | trellis-php |
|---|---|
| `src/metrics/erosion.ts` | `src/Metrics/Erosion.php` (`functionMass`, `isEroded`, `roundTo`, `nearestRank`, `ccDistribution`, `aggregateMass`, `packageAggregate`) |
| `src/metrics/complexity.ts` | `src/Metrics/Complexity.php` (`measureFunctionComplexity`) |
| `src/metrics/analyze.ts` | `src/Metrics/Analyze.php` (`analyzeComplexity`), `src/Metrics/ScopeMetric.php` (`metric`, `diagnosticsReason`: metric construction shared with `AnalyzeDuplication`) |
| `src/metrics/types.ts` | `src/Metrics/Types.php` (`EROSION_CC_THRESHOLD` + the interfaces as documented array shapes) |
| `src/metrics/index.ts` | — (autoload) |
| `src/metrics/erosion.test.ts` | `tests/Metrics/ErosionTest.php` |
| `src/metrics/complexity.test.ts` | `tests/Metrics/ComplexityTest.php` |
| `src/metrics/analyze.test.ts` | `tests/Metrics/AnalyzeTest.php` |
| `src/metrics/hotspot-identity.test.ts` | `tests/Metrics/HotspotIdentityTest.php` |

Public API (all `public static`, upstream names):

- `Erosion::functionMass(int|float $cc, int|float $sloc): float`
- `Erosion::isEroded(int|float $cc): bool`
- `Erosion::roundTo(float|int $value, int $decimals): float|int`
- `Erosion::nearestRank(list<int|float> $sortedAsc, int|float $percentile): int|float|null`
- `Erosion::ccDistribution(list<int|float> $ccValues): ?array{p50, p90, max}`
- `Erosion::aggregateMass(int $files, int $sloc, list<{mass, eroded}> $contributions): MassAggregate`
- `Erosion::packageAggregate(string $packagePath, int $files, int $sloc, list<{mass, eroded}>): PackageAggregate`
- `Complexity::measureFunctionComplexity(FunctionFacts $fn): array{cc: int, maxNesting: int}`
- `Analyze::analyzeComplexity(SyntaxInventory $inventory): ComplexityAnalysis`
- `Types::EROSION_CC_THRESHOLD = 10`

Shapes (plain arrays, upstream key order; documented on `Types`):
`FunctionMeasurement {identity, path, packagePath, sourceSet, name, kind, range, cc, maxNesting, sloc, mass, eroded}`,
`MassAggregate {files, sloc, functionCount, mass, erodedMass, erodedCount, erodedShare}`,
`PackageAggregate {packagePath, …MassAggregate}`,
`ScopeAggregate {sourceSet, …MassAggregate, diagnosticFiles, cc, maxNesting, packages}`,
`ComplexityAnalysis {functions, scopes: {production, test}, metrics, findings}`.

Metric ids emitted (16, sorted by id, `<set>` ∈ `production`, `test`):
`complexity.functions.<set>` (count, `detail {files, sloc}`),
`complexity.cc.p50|p90|max.<set>` (cc), `complexity.nesting.max.<set>` (depth),
`erosion.mass.<set>` (mass), `erosion.eroded-count.<set>` (count),
`erosion.eroded-share.<set>` (ratio; `numerator`/`denominator` when mass > 0;
`detail {thresholdCc, packages: [{packagePath, functions, mass, erodedMass, erodedShare}]}`).
Metric key order is upstream's construction order: `id, unit, state, value?,
reason?, numerator?, denominator?, detail?`. Findings: `{kind:
'complexity.hotspot', path, range, identity, summary, facts: {rank, name,
functionKind, sourceSet, cc, maxNesting, sloc, mass}}`; an `identified`
identity gains `sourceSet` (appended after `function`, as upstream's spread),
an `ambiguous` one is passed through unchanged.

## 2. Behavioural differences

### CC and nesting table (conventions §6.3; replaces upstream's `SyntaxKind` sets)

`CC = 1 + decisions` over the function's own subtree
(`Functions::walkOwnNodes`, nested function-likes are opaque leaves):

| Decision | php-parser node | Counts |
|---|---|---|
| `if` | `Stmt\If_` | +1 |
| `elseif` clause | `Stmt\ElseIf_` | +1 |
| `else if` (an `else` whose body is an `if`) | inner `Stmt\If_` | +1 |
| `for`, `foreach`, `while`, `do` | `Stmt\For_`, `Stmt\Foreach_`, `Stmt\While_`, `Stmt\Do_` | +1 |
| non-default `case` | `Stmt\Case_` with `cond` | +1 |
| non-default `match` arm | `MatchArm` with `conds` | +1 per condition (`1, 2 =>` → +2) |
| `catch` clause (multi-type `A \| B` is one clause) | `Stmt\Catch_` | +1 |
| ternary `?:`, short `?:` | `Expr\Ternary` | +1 |
| `&&`, `\|\|`, `and`, `or`, `??` | `BinaryOp\BooleanAnd`, `BooleanOr`, `LogicalAnd`, `LogicalOr`, `Coalesce` | +1 per operator |
| `??=` | `AssignOp\Coalesce` | +1 |
| nullsafe `?->` (call and fetch) | `Expr\NullsafeMethodCall`, `Expr\NullsafePropertyFetch` | +1 per operator |

Not counted: `else`, `default:` / `default =>`, `xor`, `finally`,
`break`/`continue`, `throw`, `goto`, `!`, nullable types `?T`.

| Nesting | Adds a level |
|---|---|
| `if` (`If_`), `for`, `foreach`, `while`, `do`, `switch` (`Switch_`), `match` (`Expr\Match_`), `try` (`TryCatch`) | yes |
| `elseif` (part of its `If_`: body at the `if` body's level) | no |
| `else if` (`Else_` > `If_`: the inner `if` nests) | the inner `if` does |
| `case`, match arms, `catch`, `finally`, `else`, blocks `{}` | no |
| nested function-likes (closures, `fn`, anonymous-class methods) | opaque; their own depth starts at 0 |

- **PHP-only decisions**: `elseif` (one `If_` node with clauses — upstream has
  only `else if`), `match` arm conditions, `and`/`or` keyword operators, short
  ternary, multi-catch (one clause → +1). PHP has no `&&=`/`||=` and no
  nullsafe element access (`?.[`), so those upstream rows have no producer.
- **`match` nests** (an expression in PHP, but the peer of `switch`);
  upstream has no `match`.
- **Empty structures**: a structure's interior is one level deeper even when it
  holds no child node — `for (;;) {}` has depth 1. Upstream gets this for free
  because its walk visits keyword tokens; php-parser's AST has no tokens, so
  the level is computed as "nesting ancestors + 1 for a nesting node itself".
  Results equal upstream's `max(nestingOf(node))` in every case.
- **Implementation**: decision/nesting kinds are looked up by exact node class
  (php-parser never subclasses those concrete nodes); levels are memoized per
  node during the pre-order walk (parent's interior level + 1 for a nesting
  node) instead of an upward parent walk per node. The upward walk remains as a
  fallback; a scan of `vendor/nikic` + `vendor/symfony` (4 079 functions)
  confirmed parent attributes always match the walk.

### Erosion / analyzer

- **`roundTo`** = `Num::roundHalfUp($value * 10 ** $decimals) / 10 ** $decimals`
  (Math.round, never PHP `round()`). The result is an `int` when integral
  (PHP `int / int`), so emitted `2`, `33`, `0` are ints and JSON prints them
  identically to upstream. Non-finite input passes through (as JS); a scaled
  value ≥ 2^52 is already integral and is not cast to int (overflow guard).
- **Unrounded masses** (`FunctionMeasurement.mass`, aggregate `mass`/
  `erodedMass`, `erodedShare`) are PHP floats (`sqrt` returns float), `0` int
  only for an empty sum. Only rounded values cross the JSON boundary.
- **Summary text** interpolates the rounded mass with `Num::jsString()` (JS
  `String(number)`), not PHP's `precision`-limited float-to-string.
- **SLOC** comes from `Sloc::classifyLines()` (token-based, conventions §6.3):
  a line holding only `<?php` is not code, so PHP fixtures that want upstream's
  exact line numbers put `<?php` on the signature line.
- **Ordering**: path/id/package comparisons use `strcmp` (upstream `<` /
  default `sort()` code-unit order); `usort` is stable like JS `sort`.
- **Measured sets** unchanged: `production` and `test` only, always separate;
  `generated`, `vendored`, `declaration-only` files are never measured.
- **Complexity refactor (2026-11-27, sloppiness < 10).** `Analyze`'s private
  `metric()`, `stateAndValue()` and `incompleteReason()` moved to the new
  `ScopeMetric` (`metric()`, `diagnosticsReason()`), which `AnalyzeDuplication`
  shares: the two ports each held an identical private copy, which
  trellis-php's own audit measured as a production clone group. Behaviour
  unchanged (same metric arrays, key order and reason text).

## 3. No direct peer

- `metrics/index.ts` barrel: autoload.
- Upstream's `FunctionComplexity` / `MassContribution` interfaces: documented
  array shapes (`{cc, maxNesting}`, `{mass, eroded}`).
- `ts.SyntaxKind` sets (`BRANCH_KINDS`, `LOGICAL_OPERATORS`, `NESTING_KINDS`):
  replaced by the php-parser class maps above; upstream's TS-only decisions
  (`for-in`/`for-of` split, `&&=`, `||=`, `?.[`, optional call `g?.()`) have
  no PHP producer (the nullsafe method call `$g?->run()` is the closest
  peer); the non-null assertion `!` has no PHP peer.

## 4. Tests

All upstream tests of the four files are ported (53 tests). Adaptations:

- `complexity.test.ts`: TS snippets rewritten as PHP exercising the same rule.
  "else-if chains" → `else if` (CC 3, depth 2) **and** a new `elseif` test (CC 4
  for if + 2 elseif, depth 1); "every loop kind" → `for`/`foreach`
  (two forms)/`while`/`do`; "logical assignment" → `??=` only;
  "optional chaining" → `$a?->b?->c ?? 0`; "optional call" →
  `$g?->run() ?? 0`; "non-null assertions and optional type markers" →
  `!$x`, `?Bag`/`?int` types, `throw`, `else`; nested arrow → closure.
  PHP-only additions: `elseif` in a nested position, alternative syntax
  (`if: … endif;`), `match` arms + nesting, multi-catch, `and`/`or`/`xor`,
  short ternary, `$a && $b && $c`, closure under `for > if` stays opaque,
  anonymous-class methods, abstract methods not measured, `for (;;) {}` depth.
- `erosion.test.ts`: ported 1:1; added Math.round half-up (negative halves),
  int-vs-float result, non-finite pass-through.
- `analyze.test.ts`: real temp repos through Discovery + Syntax. Test files
  use PHP markers (`tests/FTest.php`, `src/hot.test.php`); workspaces use a
  Composer `path` repository. The tie-break expectation follows PHP paths:
  `src/hot.php` < `src/hot.test.php` (upstream: `src/hot.test.ts` <
  `src/hot.ts`) — same rule (path ascending on equal mass). Added: exact id
  list, units, metric key order, `Metric::metricValue()` / `Finding::finding()`
  validation of every emitted value, generated/vendored/stub exclusion, JSON
  byte-equality for reproducibility.
- `hotspot-identity.test.ts`: in-memory inventory over the real syntax layer
  (`FileSyntax`/`SyntaxInventory` constructed directly; `FileSyntax` is
  readonly, so the source-set switch builds a second inventory instead of
  mutating). The round-trip test audits the real sloppy render fixture
  (`Tests\Audit\Fixtures\AuditFixtures::auditFixture('sloppy')`, as
  upstream), round-trips the report through `Report::auditReport()`, pins its
  hotspot identity (`Fixture` namespace → `Tangled` class → static method
  `tangled`) and checks the missing / unknown-version / malformed identity
  rejections. Added: namespaced static-method identity.

Result: `vendor/bin/pest tests/Metrics/ErosionTest.php tests/Metrics/ComplexityTest.php tests/Metrics/AnalyzeTest.php tests/Metrics/HotspotIdentityTest.php` — 53 passed (354 assertions).

## 5. Open items

- Done: the hotspot-identity round-trip runs on the real audit fixture
  (`auditFixture('sloppy')`).
- `Num::roundHalfUp()` is `floor(x + 0.5)`, which differs from `Math.round`
  only for `0.49999999999999994`-style inputs (owned by Support).
- PHP 8.4 property hooks are measured like any function (bodies via
  `walkOwnNodes`); no dedicated test while the host parser is PHP 8.3.
