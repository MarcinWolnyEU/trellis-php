# Parity: dependency graph + cycles

Package: the resolved, typed dependency graph and complete cyclic module
groups — peer of upstream `src/metrics/graph-*.ts`, `analyze-graph.ts`,
`cycles.ts`, `analyze-cycles.ts` (trellis @ `5dc9442`, trellis-d214 /
trellis-cbde / trellis-f6b0). Paths: `src/Metrics/{GraphTypes,GraphImports,
GraphResolve,GraphResolver,GraphWorkspace,GraphAssets,AnalyzeGraph,Cycles,
AnalyzeCycles}.php`, `tests/Metrics/{GraphImports,GraphResolve,GraphWorkspace,
GraphAssets,AnalyzeGraph,Cycles,AnalyzeCycles}Test.php`,
`tests/Metrics/GraphFixtures.php`, this file. Design authority: upstream
`SPEC.md` §5.4 (incl. the "Landed" notes) and §3.3/§3.5; PHP semantics:
`docs/porting/conventions.md` §6.5.

Public API:

- `AnalyzeGraph::analyzeDependencyGraph(SourceInventory, SyntaxInventory): array`
  → `['graph' => DependencyGraph, 'metrics' => list<MetricValue>, 'findings' => list<Finding>]`
  (metrics `graph.edges.external`, `graph.edges.local`, `graph.edges.unresolved`,
  `graph.files`; findings `graph.unresolved-import`).
- `AnalyzeCycles::analyzeCycles(array $graphAnalysis): array`
  → `['policyVersion', 'groups', 'packages', 'affectedModules', 'metrics', 'findings']`
  (metrics `import-cycle.density`, `import-cycle.groups`, `import-cycle.modules`;
  findings `import-cycle`).

All shapes are plain arrays with upstream key names and order (documented in
the `GraphTypes` / `Cycles` / `AnalyzeCycles` class docblocks).

## 1. File map

| upstream | trellis-php |
|---|---|
| `src/metrics/graph-types.ts` | `src/Metrics/GraphTypes.php` (`GRAPH_POLICY_VERSION`, `GRAPH_POLICY`, `EDGE_KINDS`, `UNRESOLVED_REASONS`; shapes in the docblock) |
| `src/metrics/graph-imports.ts` | `src/Metrics/GraphImports.php` (`collectImportSites` — reference-site collection) |
| `src/metrics/graph-resolve.ts` | `src/Metrics/GraphResolve.php` (`createGraphResolver`, resolution-order docblock) + `src/Metrics/GraphResolver.php` (the `GraphResolver` interface as a stateful class: symbol table, manifest cache) |
| `src/metrics/graph-workspace.ts` | `src/Metrics/GraphWorkspace.php` (Composer autoload machinery: `autoloadPrefixes`, `matchPrefix`, `matchingPrefixes`, `autoloadCandidates`) |
| `src/metrics/graph-assets.ts` | `src/Metrics/GraphAssets.php` (`includeTarget`, `resolveAsset`) |
| `src/metrics/analyze-graph.ts` | `src/Metrics/AnalyzeGraph.php` |
| `src/metrics/cycles.ts` | `src/Metrics/Cycles.php` (exact port) |
| `src/metrics/analyze-cycles.ts` | `src/Metrics/AnalyzeCycles.php` (exact port) |
| `graph-imports.test.ts` | `tests/Metrics/GraphImportsTest.php` |
| `graph-resolve.test.ts` | `tests/Metrics/GraphResolveTest.php` |
| `graph-workspace.test.ts` | `tests/Metrics/GraphWorkspaceTest.php` |
| `graph-assets.test.ts` | `tests/Metrics/GraphAssetsTest.php` |
| `analyze-graph.test.ts` | `tests/Metrics/AnalyzeGraphTest.php` |
| `cycles.test.ts` | `tests/Metrics/CyclesTest.php` |
| `analyze-cycles.test.ts` | `tests/Metrics/AnalyzeCyclesTest.php` |
| (per-file `analyze()`/`byId()`/`projectEdges()` test helpers) | `tests/Metrics/GraphFixtures.php` |

Exported names are kept (`collectImportSites`, `createGraphResolver`,
`resolveAsset`, `analyzeDependencyGraph`, `buildAdjacency`,
`stronglyConnectedComponents`, `representativeCycle`, `detectClassGroups`,
`compareStrings`, `analyzeCycles`, `CYCLE_POLICY[_VERSION]`,
`GRAPH_POLICY[_VERSION]`). Upstream's `wildcardMatch` / `exportsCandidates` /
`manifestCandidates` have no peer (see §3); `GraphWorkspace` exports the
Composer equivalents instead. `includeTarget` is new.

## 2. Behavioural differences

### 2.1 TS import → PHP reference mapping (the edge source)

PHP has no imports. A module is one analyzed PHP file; an edge comes from a
resolved symbol reference or a literal include. Metric ids, the
`import-cycle` finding kind and the `graph.unresolved-import` finding kind
keep upstream's names for contract parity although nothing is "imported".

| upstream TS construct | upstream edge | PHP construct (after `NameResolver`) | PHP edge |
|---|---|---|---|
| `import x from "./a"`, `import {x}`, `import * as`, side-effect `import "./a"` | `import`, runtime | `new A`, `A::m()`, `A::$p`, `A::C` / enum case, `extends A`, `implements A`, interface `extends`, enum `implements`, trait `use A` (+ `insteadof`) | `class`, runtime |
| `import type {T}` / `export type … from` | `import`/`re-export`, type-only | parameter / return / property / class-constant types (incl. `?T`, unions, intersections), `instanceof`, `catch (T)`, `T::class`, `#[Attr]` | `class`, type-only |
| `import {type U, v}` (mixed) — statement still loads the module ⇒ runtime | — | several references from one file to one target file | **one** edge per ordered (from, target) pair: runtime when any reference is runtime, else type-only; located at the first reference of that class |
| unused `import {x}` | edge (statement loads the module) | unused `use A\B;` | **no edge** — `use` is a compile-time alias; usages are the sites (also avoids false edges for namespace aliases `use App\Models; new Models\User`) |
| `export … from "./a"` | `re-export` | — | no peer (PHP has no re-exports) |
| `import("./a")` literal | `dynamic`, runtime | `include`/`require`/`_once` of a string, `__DIR__`/`__FILE__`/`dirname(__DIR__\|__FILE__[, n])` optionally `.`-concatenated with string literals | `include`, runtime |
| `import(expr)` non-literal | unresolved `non-literal-dynamic` | `include $x`, `require BASE . '/x.php'`, any other argument | unresolved `non-literal-include` |
| `import x = require("./a")` | `import` | — | no peer (covered by `include`) |
| type-position `import("./a").T` | `import`, type-only | — | no peer (covered by type positions) |
| — | — | function call / constant fetch: qualified (`\App\f()`, `Sub\f()`, `use function App\f; f()`) exactly; unqualified inside a namespace → `App\f` if declared, else global `f` if declared locally (PHP's own order) | `function` / `const`, runtime |
| — | — | unqualified function/constant declared nowhere locally (`strlen()`, `PHP_EOL`), global FQ function/constant declared nowhere (`\count()`) | no edge (PHP's global fallback / built-ins) |
| — | — | unqualified **class** name in a namespace without `use` (`new Exception` in `namespace App`) | resolves to `App\Exception` like PHP does (classes never fall back to the global space) — unresolved when `App\` is a local prefix, which is a real fatal error |
| `true`/`false`/`null` | — | `true`/`false`/`null` | never a site |
| file importing itself | `local` self-edge | `require __FILE__` / `require __DIR__ . '/Self.php'` | `local` self-edge (size-1 cycle group) |
| — | — | reference to a symbol declared in the same file (`new self`, `A::make()` inside `A.php`) | no edge |
| `self`/`this` | — | `self`, `static`, `parent` | never a site (`parent` is already the `extends` edge) |
| comments, strings, JSDoc `@type {import()}` | never sites | comments, docblocks (`@var`, `@param`), string/heredoc contents, `new $class`, `$c::m()` | never sites |

### 2.2 Resolution (TS module resolution → symbol table + Composer)

| upstream step | PHP peer |
|---|---|
| relative specifier → file on disk | **global symbol table** from the syntax inventory's declarations (FQCN/function/const → declaring files). Class-likes and functions keyed case-insensitively; constants: namespace case-insensitive, name case-sensitive |
| tsconfig `paths`/`baseUrl` aliases, governing = nearest `tsconfig.json` | governing = nearest `composer.json` walking up from the referencing file (stopping at the root); its `autoload` + `autoload-dev` PSR-4/PSR-0 prefixes mark **local intent** |
| workspace package names → manifest `exports`/`main` | every other discovered `composer.json` (workspace/nested packages): its `autoload` (not `-dev`) prefixes also mark local intent |
| matched alias / workspace name with no file → `unresolved` `no-target` | prefix-matching symbol declared in no analyzed file → `unresolved` `no-target`; a class whose PSR path names an existing non-inventoried file → `out-of-scope` |
| bare specifier otherwise → `external` (package name) | no local prefix → `external`, recorded by **fully-qualified symbol name** (`packageName` key kept); host PHP built-ins (`ReflectionClass::isInternal`) are always `external`, even under an empty `""` fallback prefix |
| `node_modules` never consulted | `vendor/` (and `config.vendor-dir`) never consulted; an include into it is `external`, recorded by its repo-relative path (e.g. `vendor/autoload.php`), never probed |
| — | symbol declared in several files → `unresolved` `ambiguous-symbol` (detail lists the files) — **unless** Composer's own mapping decides: the governing manifest's PSR-4/PSR-0 path names one of the declaring files, or the other workspace manifests agree on exactly one (order-independent). That is the autoloader's resolution, not a guess; functions/constants are never disambiguated |
| relative asset probe (`graph-assets`) | include target probe: exact file only, never extension-substituted; existing non-inventoried (`.phtml`, `.inc`, excluded build output) → `out-of-scope`; missing → `unresolved` `no-target`; above the root → `unresolved` `outside-root` |
| `configs`: tsconfigs consulted (`parsed`/`unreadable`) | `configs`: `composer.json` files consulted (`parsed`/`unreadable`); an unreadable manifest contributes no prefixes |

Include path approximation: a plain relative literal (`include 'x.php'`,
`'../x.php'`) resolves against the including file's directory. PHP itself
consults `include_path` and the working directory first, which is not
statically knowable; `__DIR__`-based paths are exact (and follow PHP string
concatenation: `__DIR__ . 'x.php'` is the sibling `<dir>x.php`).

### 2.3 Other differences

- **Graph policy version `2.0.0`** (upstream `1.0.0`): the edge source
  changed. Keys: `edgeSource: resolved-symbol-references` (new),
  `typeOnlyEdges: retained-distinct`, `includes: literal-only` (replaces
  `dynamicImports`), `selfEdges: retained`, `externalPackages:
  recorded-never-resolved`, `ambiguousSymbols: unresolved` (new),
  `globalFallback: ignored` (new). `CYCLE_POLICY` stays `1.0.0` — the cycle
  rules are a function of the graph and unchanged.
- **Edge granularity.** Upstream has one edge per import site. PHP aggregates
  per file: one edge per (from, resolved target file), per (from, external
  name), per (from, unresolved symbol/include path); each non-literal include
  is its own edge. Consequently a pair is never both a runtime and a
  type-only edge, so a group "cyclic in both classes" needs distinct pairs
  (tested with a 3-module runtime ring plus the reverse type-only ring).
- **Edge kinds** are `class` (class-like), `function`, `const`, `include`
  (upstream `import`/`re-export`/`dynamic`). `specifier` is the FQ symbol
  (no leading `\`), the include literal / argument source text, or `null`.
- **`graph.edges.local.detail`** is `{typeOnly, includes, outOfScope}`
  (upstream `{typeOnly, reExports, dynamic, outOfScope}`: no re-exports;
  `includes` is the peer of `dynamic`). `graph.edges.external.detail.packages`
  counts distinct external names.
- **Reason / summary wording**: "N local dependency edge(s) could not be
  resolved" and "N file(s) produced parse diagnostics; their references may
  be missing" (upstream says "import"). Finding summary
  `unresolved <kind> '<specifier>': <detail>` keeps upstream's format.
  `graphIncompleteness` concatenates the distinct metric reasons exactly as
  upstream, so the diagnostics clause can appear twice.
- **Resolver signature**: `createGraphResolver($source, $syntax)` — the
  symbol table needs the syntax inventory's declarations.
- **String order**: `strcmp` (bytes) instead of UTF-16 code units — differs
  only for astral vs. high-BMP characters in paths.

### 2.4 Complexity refactor (2026-11-27, sloppiness < 10)

Behaviour unchanged (byte-identical graphs and cycle findings on fixed
inputs; no public signature changed). Split into private helpers:

- `GraphImports::sitesOf()` → `classReferences()` (expression, `catch` and
  attribute class names), `inheritanceReferences()` (`extends`/`implements`/
  trait use), `declaredType()`, `runtimeSymbolSites()` (calls, constants,
  includes); `dirnamePath()` → `plainArgumentValues()`, `dirnameLevels()`.
- `GraphResolver::__construct()` → `indexSymbols()`; `resolveSymbol()` →
  `resolveByPrefix()`; `manifest()` → `readText()`, `decodeManifest()`,
  `declaredVendorDir()`.
- `GraphWorkspace::autoloadPrefixes()` → `stylePrefixes()`.
- `Cycles::representativeCycle()` → `memberTargets()` (the group-restricted
  successors, shared by the start node and the BFS).

### 2.5 Rector dead-code pass (2026-11-28, `check:rector`)

Behaviour unchanged. `GraphResolver::autoloadedDeclaration()` returns
`array_key_first($mapped)` without a `(string)`: the keys are declaring
paths built by `GraphWorkspace::autoloadCandidates()`, which all end in
`.php`, so PHP never turns one into an integer key. `toRepoRelative()`
returns `Path::relative()` directly.

### 2.6 Security hardening (2026-12, untrusted pull requests audited in CI)

- An include that lands on an existing file through a symlinked or junction
  directory resolves `out-of-scope` only when the file's real path is inside
  the root; otherwise it is `unresolved: no-target`, so the report never
  tells whether a file outside the workspace exists
  (`GraphResolver::isAssetInside()`; the autoload probe likewise).
- Include specifiers and every other finding string reach the report
  through `Untrusted::text()` (docs/parity/report.md), so a specifier that
  is not UTF-8 shows U+FFFD instead of failing the JSON output.
- Manifests are read through `Support\BoundedRead` (real path inside the
  root, at most 1 MiB); a `composer.json` linked out of the workspace is
  `unreadable` in the consulted list and contributes no autoload map or
  vendor dir.
- A file discovery inventoried is never a dependency path, so a `vendor`
  directory discovery walked as source (docs/parity/discovery-syntax.md)
  resolves as `local`, not `external`.

## 3. No direct peer

- `graph-workspace.ts` `exports` maps (conditions, single `*` wildcards,
  encapsulation) and `main`/`types`/`index` fallbacks: Composer has no entry
  points. Replaced by PSR-4/PSR-0 prefix matching (longest prefix ↔
  upstream's longest-literal-prefix rule). `exports-encapsulation` and
  `unsupported-exports` reasons are dropped; malformed autoload shapes
  contribute nothing.
- tsconfig specifics (`extends` chains, `moduleResolution`, `baseUrl`,
  extension substitution `.js`→`.ts`, directory `/index` barrels): no peer.
- `classmap` / `files` autoload: not needed — declarations come from the
  symbol table (`files` functions resolve like any declared function).
- Re-exports and type-position `import()` types: no PHP construct.
- `class_alias()`, string class names (`'App\\Foo'`, `$class = …; new $class`),
  container/service-locator lookups: runtime-only, never edges (like
  non-literal dynamic imports, but not reported as unresolved — only
  includes have a "non-literal" form to report).

## 4. Tests

Every upstream test is ported (81 tests; `vendor/bin/pest` on the seven
files: **81 passed, 345 assertions**). TS fixtures were rewritten as PHP
class-reference fixtures exercising the same rule:

- `graph-imports.test.ts`: static imports → runtime class references;
  `import type` → type positions; per-specifier `type` → `use` imports are
  not sites; re-export forms → interface/enum/anonymous-class/trait-adaptation
  forms; import-equals → include/require forms; `export {}` without module →
  `self`/`static`/`parent`; dynamic/non-literal/type-position imports →
  literal/non-literal includes; forgery (comments, strings, JSDoc → docblocks,
  heredocs, mixed line with exact columns). Added: function/const fallback,
  global-code names, dynamic class expressions.
- `graph-resolve.test.ts`: relative/extension/barrel → symbol table
  (case rules, functions, constants, `define`); missing → `no-target`;
  self-import → self-include; out-of-scope file → include of build output /
  `.phtml` and PSR path probe; tsconfig aliases → governing composer.json,
  autoload-dev, nested subtree, unreadable manifest, PSR-0; workspace exports →
  workspace autoload prefixes; externals install-state independence → with
  and without an installed `vendor/`. Added: ambiguity (and autoloader
  disambiguation), built-ins under an empty prefix, global fallback.
- `graph-workspace.test.ts`: `wildcardMatch`/`exportsCandidates`/
  `manifestCandidates` → `autoloadPrefixes`/`matchPrefix`/
  `autoloadCandidates` (longest prefix, unsupported shapes, PSR-0 mapping).
- `graph-assets.test.ts` (upstream runs a full audit; here
  `analyzeDependencyGraph` + `analyzeCycles`, the audit layer is not ported
  yet): exact/inherited/relative asset targets → `.phtml`/`.inc`/`.ini`
  includes. **Deviation**: upstream counts the `node_modules` alias as
  unresolved (4); PHP counts the `vendor/` include as external, so 3
  unresolved + 1 external.
- `analyze-graph.test.ts`, `cycles.test.ts`, `analyze-cycles.test.ts`: all
  cases ported (disjoint, overlapping, acyclic, self-edge via self-include,
  runtime-vs-type-only pair not a cycle in either class, both classes,
  cross-package cycle keeping one id across package views, unresolved
  coverage, enumeration-order stability). Added: per-pair aggregation,
  20 000-node iterative Tarjan, corpus `acyclic` (no cycle) and `cyclic`
  (exactly one 4-module runtime cycle, 0 unresolved edges).

Skipped: none.

Sanity runs (scratch script, not in the repo):

| repo | files | local (type-only) | external (distinct) | unresolved | cycles |
|---|---|---|---|---|---|
| `onnxruntime-php` | 17 | 33 (2) | 18 (8) | 0 | 0 |
| `slop-scoring/php` | 62 | 216 (68; 9 to `src/functions.php`) | 41 (18) | 0 | 0 |
| `trellis-php` (dogfood) | 275 | 735 (128) | 244 (112) | 0 | 5 runtime groups, 15 modules (incl. the corpus `cyclic` fixture); incomplete via the corpus `incomplete-parse` fixture |

## 5. Open items

- **Audit wiring** (`src/analysis/native.ts` `runDependencyGraphAnalysis` /
  `runImportCycleAnalysis`) is not part of this package; the products are
  ready to wrap unchanged (`products.graph = {nodes, edges}`).
- **Host dependence**: built-in detection uses the running PHP's
  extensions; it only decides `external` vs `unresolved` for names under a
  local prefix (e.g. the empty `""` fallback), never a local edge.
- **Plain relative includes** use the including file's directory (see §2.2);
  a configurable `include_path` is not modelled.
- Possible later refinements (not in upstream either): source-set-aware
  disambiguation of duplicate test fixtures without an autoload mapping;
  `class_alias` support.
- `Erosion::roundTo` (metrics-core) is used for the density; contract
  schemas (`Metric::metricValue`, `Finding::finding`) validate every emitted
  metric/finding in the tests.
