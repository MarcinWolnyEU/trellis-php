# trellis-php — deterministic PHP sloppiness audit

This is the authoritative design record of trellis-php, the PHP port of
TypeScript trellis (upstream `jayminwest/trellis` @ `5dc9442`, version
0.3.0), synced with upstream `main` through `9647202`. The commits after the
port point change no product file (upstream `SPEC.md` included). The
[upstream sync record](docs/ts-php-parity.md#upstream-sync) lists them,
together with the unmerged upstream work that was assessed and not ported.
This record keeps upstream `SPEC.md`'s section numbering (§1–§16) so
cross-references stay valid. Every TypeScript-specific rule is replaced by
the PHP rule trellis-php implements; the binding statement of those rules is
[`docs/porting/conventions.md`](docs/porting/conventions.md) §6, and each
package records its port in [`docs/parity/`](docs/parity/) (overview:
[`docs/ts-php-parity.md`](docs/ts-php-parity.md)). Upstream issue and plan
ids (`trellis-xxxx`, `pl-xxxx`) are kept where they name a design decision;
they refer to upstream's tracker. Records of measurements taken on upstream
TypeScript code are marked **upstream evidence**.

---

## 1. What trellis-php is

trellis-php is a **deterministic, offline-by-default sloppiness audit** for
PHP workspaces. It parses source with nikic/php-parser and measures
structural debt — complexity, structural erosion, duplication, and
dependency cycles — plus a separate, non-scoring inspection of safeguard
configuration (hooks and check wiring). It emits a versioned report with a
**0–100 sloppiness index where lower is better**, raw metrics, score
contributions, ranked hotspots, and safeguard evidence.

Three invariants define the product:

1. **No-model execution.** No audit path — CLI, SDK, fleet, or CI — spawns
   an agent, calls a model, or consumes model-derived grading. There is no
   provider, prompt, or model configuration anywhere in the shipped
   surface. This is an invariant, not a default: a change that introduces
   one is a product bug. Optional analysis providers (§16) are
   deterministic local tools — never models or agents — and this invariant
   covers them without exception.
2. **Offline and zero-footprint by default.** The first audit of a repo
   requires **neither Git nor credentials, a database, network access, or
   installed project dependencies**. It reads files as they exist on disk
   (dirty worktrees included), never runs the target's Composer scripts or
   installs its packages, never reads its `vendor/`, never includes or
   autoloads its PHP code, and writes nothing unless the operator explicitly
   requests an output file, a baseline, or history persistence. Optional
   providers (§16) are explicit opt-in only and, in this release line,
   execute nothing at all.
3. **One core, every surface.** Local CLI runs, the programmatic SDK, fleet
   orchestration, and CI usage all exercise the same deterministic core with
   the same measurement, scoring, and policy code path. Parity is
   mechanical (deep-equal tests), not aspirational.

trellis-php answers one question: *how sloppy is this PHP tree, where
exactly, and is it getting worse?* It does not grade documentation or
process, and it does not execute or verify the project's own checks.

Port contract: trellis-php emits upstream's report contract (schema 1.2.0),
scores with upstream's formula (`0.2.0-provisional`), uses upstream's exit
codes and CLI commands, and renders reports byte-identically to upstream
for equivalent input. What it measures is PHP.

---

## 2. Goals & non-goals

### Release scope (goals)

- **Metric catalog (§5):**
  - **Complexity** — per-function cyclomatic complexity, maximum nesting,
    source size, and distributions.
  - **Structural erosion** — weighted function mass and the share of mass
    in high-complexity functions.
  - **Duplication** — clone groups, unique affected lines, and density,
    under a bounded, deterministic feasibility decision.
  - **Dependency cycles** — complete cyclic module groups over a resolved
    dependency graph built from PHP symbol references (metric ids keep
    upstream's `import-cycle` names).
  - **Basic hook/check inspection (safeguards)** — configuration evidence
    for Git hooks, agent hooks, lint/static-analysis/test scripts, and
    quality budgets, reported **separately** from the score (§5.5).
- **Versioned contracts** for measurements, findings, and audit
  configuration, with explicit analysis states (§6).
- **The provisional, versioned sloppiness formula** with traceable
  contributions (§7), unchanged from upstream.
- **Baseline comparison and failure policies** over saved report
  artifacts, with the 0/1/2 exit-code convention (§9).
- **Optional history** in SQLite (§10); **optional fleet** aggregation and
  the canonical-standards drift capability as independent consumers (§11).
- **CLI and SDK parity** over the single core (§12).

### Non-goals (explicitly deferred)

- **Unused-code analysis** (dead code, unreachable classes, orphan files)
  as a native, scored capability — optional advisory reachability evidence
  from a provider is contracted in §16.
- **Broader architecture rules** (layering constraints, boundary
  enforcement, dependency-direction policies beyond cycle detection) —
  optional advisory evidence for declared rules is contracted in §16;
  native enforcement stays deferred.
- **Project verification execution** — running the target's tests,
  builds, linters, hooks or Composer scripts. trellis-php inspects their
  *configuration*; it never executes them and never claims they pass.
- **AI features** of any kind — no model calls, agent passes, embeddings,
  or LLM-assisted grading, per the §1 invariant.
- **Other language adapters** — PHP only. Blade templates, TypeScript and
  every other language are reported as unsupported coverage (§3.3), never
  analyzed.
- Also deferred: a web UI, automatic remediation / fix fan-out, hosted or
  scheduled services.

---

## 3. Core concepts

### 3.1 Source inventory & classification

Before measurement, trellis-php discovers the workspace's PHP files and
assigns each to exactly one **source set**: `production`, `test`,
`generated`, `vendored`, or `declaration-only`. Analyzed source is every
`*.php` file except `*.blade.php`. Ownership comes from Composer manifests
(`composer.json`; a nested manifest is a nested package, never
double-counted) and the root manifest's `repositories` entries of type
`path` (the workspace declaration), with documented defaults and explicit
per-repo overrides in the audit configuration (§6.5).

Classification precedence, first match wins:

0. `source.exclude` patterns (never classified; reported as excluded);
1. `source.classify` overrides;
2. `vendored` — an ancestor directory named `third_party`;
3. `generated` — an ancestor `generated` / `__generated__`, or a `.gen.` /
   `.generated.` basename marker;
4. `declaration-only` — `*.stub.php`, `_ide_helper*.php`,
   `.phpstorm.meta.php` (file or directory), any `stubs/` directory;
5. `test` — `*Test.php`, `*TestCase.php`, `.test.` / `.spec.` markers, or an
   ancestor `test` / `tests` / `Tests` / `__tests__`;
6. `production` — everything else.

Composer's install directory is the peer of `node_modules`: every `vendor/`
directory and each manifest's `config.vendor-dir` are listed as ignored
(`dependency-dir`) and never read, like `.git` and other dot directories —
except that neither may hide a package's autoloaded sources: a `vendor`
directory or `config.vendor-dir` that is, contains or lies inside a path the
manifest autoloads from is walked as source unless it holds a Composer
install (`autoload.php`), and a `config.vendor-dir` never reaches above its
manifest or covers an autoload path.
Build-output directories (`dist`, `build`, `out`, `coverage`) are reported as
excluded coverage, and so is PHP framework runtime output directly under a
package root — `var/**` (Symfony cache, logs and tool caches such as
`var/phpstan`), `storage/framework/**`, `bootstrap/cache/**` — which is
counted but never parsed. A PHP file or a directory whose name no report can
show (not valid UTF-8, a backslash, a drive-letter prefix; a Linux file system
may hold all three) is excluded with the reason `unrepresentable-name`, counted
and never read, so such a name can not make the JSON report unencodable.
Discovery works on uncommitted files and non-Git
directories, and never installs packages, runs repository scripts, or
touches the network.

Only `production` and `test` sets are scored, and they are scored
**separately** — test code never offsets production debt. `generated`,
`vendored`, `declaration-only` and excluded scopes are reported as coverage,
not counted as clean.

### 3.2 Metrics, findings, and safeguards

- A **metric** is a deterministic numeric measurement with a unit and,
  where meaningful, a numerator/denominator pair (e.g. duplicated lines /
  analyzed lines). Raw metrics are reported separately from their score
  contributions.
- A **finding** is a located piece of evidence: a repo-relative POSIX path
  and a line range, plus a stable kind (hotspot function, clone group,
  cycle group, broken hook reference, …). Findings are ordered
  deterministically (`strcmp`) and are stable across filesystem enumeration
  order.
- A **safeguard result** is configuration evidence about a hook or check
  (§5.5). Safeguards are **not** metrics and contribute **nothing** to the
  sloppiness index.

### 3.3 Analysis states & unsupported-language coverage

Every measurement and every report carries an explicit state:

- `complete` — the measurement ran over its full intended scope.
- `incomplete` — part of the scope could not be analyzed (parse errors,
  unresolved local references, resource exhaustion). The report says what
  and where; an incomplete required dimension prevents publishing an
  apparently complete headline score (§7).
- `unsupported` — the source is outside the analyzed language set
  (`.blade.php`, `.phtml`, `.inc`, `.phpt`, `.twig`, `.ts`, `.tsx`, `.mts`,
  `.cts`, and upstream's non-language list without `.php`). Unsupported
  surface is **coverage**, never cleanliness: a repo that is 60% TypeScript
  shows 60% unsupported coverage, not a clean bill.
- `not-applicable` — the measurement is genuinely meaningless for the scope
  (e.g. complexity of a function-free declaration-only package). Documented
  per metric; never used to hide an analysis failure.

Test coverage (how much *test* source exists) and analysis completeness
(how much of the intended scope was actually measured) are distinct fields
and are never conflated.

Two further states apply to optional provider analyses (§16.2):
`unrequested` (not enabled for this run; no evidence and no invented
metrics) and `unavailable` (enabled but could not run; located, with a
reason, never a silent clean result). Provider states never roll into the
native completeness rollup above: overall evidence completeness and score
completeness are independent quantities (§16.2).

### 3.4 The sloppiness index

The headline number is a **0–100 index where lower is better**, produced by
the provisional formula in §7.

- **It is not a percentage of bad code.** It is a weighted, normalized
  composite of structural signals; 40 does not mean "40% of the code is
  bad." Renderers always display the direction ("lower is better") and the
  scoring version alongside the number (`N/100 · lower is better · scoring
  <version>`), and never present it as a percentage of anything.
- **Infrastructure cannot offset it.** Safeguards, CI wiring, hooks, test
  volume, and process artifacts contribute nothing to the index. A repo with
  perfect tooling and sloppy code scores sloppy; the safeguard report is
  where the tooling shows up. Test-source measurements are reported
  separately and never dilute production debt.
- **Counts and densities are both retained.** Large clean additions cannot
  erase hotspot findings: absolute counts (e.g. number of functions over the
  complexity threshold) and normalized densities are reported side by side,
  and findings persist regardless of ratio movement.
- **Missing required dimensions block the headline.** If a required metric
  is `incomplete`, the report says so and the index is published explicitly
  flagged as partial — never silently complete-looking.

### 3.5 Versioning

Three versions travel with every report:

- **Analyzer version** — the trellis-php release that produced the
  measurements (`Trellis\Version::VERSION`, 1.0.0, which tracks upstream
  0.3.0).
- **Scoring version** — the formula version (§7), `0.2.0-provisional`,
  upstream's. Any recalibration bumps the scoring version and its test
  expectations together.
- **Schema version** — the report/configuration contract version (§6),
  `1.2.0`. The readers also accept upstream's historical schemas 1.0.0 and
  1.1.0.

Comparability rule: two reports are trend-comparable only when analyzer,
scoring, and configuration semantics are compatible; incompatible
comparisons are reported explicitly rather than silently computed (§9).
Every native analysis identity also records the parser
(`trellis.php-parser` plus the nikic/php-parser version) and the host PHP
minor version (`php-version` option), because parsing follows the host PHP
grammar: runs under different PHP minor versions are different
measurements.

The scoped hotspot identity and its version rules are specified in
[`docs/hotspot-identity.md`](docs/hotspot-identity.md).

**Deterministic payload.** The measurement payload excludes timestamps,
durations, and machine identifiers from equality and fingerprint inputs:
same files + same configuration + same analyzer/scoring versions + same
PHP minor version ⇒ equal measurement payload. Timings may be recorded as
metadata but never participate in identity.

---

## 4. Architecture

Deterministic module layout (PSR-4 `Trellis\` → `src/`):

```
trellis-php/
├─ bin/trellis             # CLI entry: locates Composer's autoloader, runs Cli\Main
├─ src/
│  ├─ Cli/                 # THIN symfony/console commands; delegate to core (§13.1)
│  ├─ Client/              # SDK over the core (Client static methods)
│  ├─ Audit/               # deterministic core: auditWorkspace + runWorkspaceAudit
│  ├─ Analysis/            # native analyzer registry + provenance
│  ├─ Config/              # declarative audit configuration: load + validate
│  ├─ Contract/            # versioned contracts + the in-house Schema validator
│  ├─ Discovery/           # PHP source discovery → classified workspace inventory
│  ├─ Syntax/              # shared parse layer (nikic/php-parser) + function inventory
│  ├─ Metrics/             # complexity, erosion, duplication, dependency graph, cycles
│  ├─ Safeguards/          # hook/check configuration inspection (non-scoring)
│  ├─ Scoring/             # provisional sloppiness formula (pure)
│  ├─ Report/              # terminal / JSON / markdown renderers
│  ├─ Compare/             # baseline comparison + failure policies
│  ├─ Store/               # OPTIONAL PDO SQLite history (opt-in)
│  ├─ History/             # history dashboard projection
│  ├─ Fleet/               # OPTIONAL targets orchestration over the same core
│  ├─ Providers/           # provider capability table (§16)
│  ├─ Standards/           # canonical-config drift + brand check (separate, §11)
│  ├─ Guides/              # bundled, read-only task guidance
│  ├─ Support/             # Json / Path / Num helpers (JS-compatible output)
│  └─ Version.php          # public library version constant
└─ ...
```

The pipeline is one-directional:

```
discover → parse (shared inventory) → measure (metrics + safeguards)
        → score (pure, provisional formula) → assemble report
        → [render] [compare vs baseline + policy] [persist, if asked]
```

Persistence and policy evaluation live **outside** the measurement pass; a
measurement never touches the database or the network.

The **api>cli>sdk discipline** (§13.1) is unchanged: all behavior in core
namespaces; `src/Cli/` and `src/Client/` are thin pass-throughs exercising
one code path. See [`docs/architecture.mmd`](docs/architecture.mmd).

---

## 5. The metric catalog (release scope)

### 5.1 Complexity

Per-function measurements over the shared syntax inventory. Function-like
inventory entries are `Stmt\Function_`, `Stmt\ClassMethod` **with a body**,
`Expr\Closure`, `Expr\ArrowFunction`, and PHP 8.4 property hooks with a
body; methods of anonymous classes are entries. Abstract and interface
methods are the peer of bodiless overload signatures and are not entries.

- **Cyclomatic complexity (CC)** per function: `CC = 1 + decisions` over the
  function's own subtree. Counted, +1 each: `if`; each `elseif` clause
  (`else if` is an `else` containing an `if` and counts once); `for`,
  `foreach`, `while`, `do`; each non-default `case`; each condition of every
  non-default `match` arm; each `catch` clause (a multi-type catch is one
  clause); ternary `?:` including short `?:`; `&&`, `||`, `and`, `or`, `??`,
  `??=`; each nullsafe operator `?->` (method call and property fetch).
  Not counted: `else`, `default`, `xor`, `finally`, `break` / `continue`,
  `throw`, `goto`, `!`, nullable types. Nested functions are attributed to
  themselves, never folded into the parent's branch totals.
- **Maximum nesting depth** per function: `if`, `for`, `foreach`, `while`,
  `do`, `switch`, `match` and `try` add one level; `elseif` clauses sit at
  their `if`'s level unless written `else if`; `case`, match arms, `catch`,
  `finally`, `else` and blocks add none; nested functions are opaque and
  start at depth 0. A structure's interior is one level deeper even when
  empty (`for (;;) {}` has depth 1).
- **Source size** per function and per file: a physical line is `code` when
  any PHP token other than `T_WHITESPACE`, `T_COMMENT`, `T_DOC_COMMENT`,
  `T_OPEN_TAG`, `T_CLOSE_TAG` or `T_INLINE_HTML` covers it (multi-line
  strings and heredocs mark every spanned line code; `<?=` is code),
  `commentOnly` when only comments cover it, else `blank`.
- **Distributions** per package and repo (p50/p90/max CC), plus ranked
  **hotspots** with exact relative paths and line ranges.

Size and nesting are explanatory signals unless the scoring formula
explicitly includes them (§7). Empty or function-free scopes produce
documented finite values or `not-applicable`, never crashes or silent
zeros.

*(Implemented: `src/Metrics/Complexity.php`, `Analyze.php`, line rules in
`src/Syntax/Sloc.php`; [metrics-core parity](docs/parity/metrics-core.md).)*

### 5.2 Structural erosion

Erosion weights complexity by size so a huge tangled function outranks a
tiny tangled one:

- **Function mass** = `CC × sqrt(SLOC)`.
- **Eroded mass share** = the share of total mass belonging to functions
  with `CC > 10`.
- Aggregation from functions → packages → repo uses **summed masses**,
  never averages of package percentages.

Rounding reproduces JavaScript `Math.round` (`Num::roundHalfUp()`), never
PHP's `round()`.

### 5.3 Duplication

Clone detection over the shared inventory, under a **bounded,
deterministic feasibility decision**: the analysis runs under declared work
budgets; if they are exhausted, the metric is `incomplete` with the reason —
resource limits never silently return a clean result.

- **Clone groups**: stable group identifiers, member ranges, and copy
  counts; deterministic ordering independent of filesystem enumeration.
- **Unique affected lines**: the numerator counts the *union* of duplicated
  source lines once (overlapping clones are not double-counted), over a
  documented compatible denominator, yielding a duplication **density**.
- **Scope discipline**: no clones cross excluded/generated scopes; test and
  production duplication are reported separately.

**Decision (upstream trellis-5a91, kept): a small normalized-token detector
over the shared parse, built and owned by trellis.** Upstream rejected both
embeddable jscpd forms as the native engine (an external process boundary
inside the measurement path, clone pairs instead of groups, type-1 only by
default, timestamped payloads). The decision holds for PHP with the same
reasoning: the detector reuses the one shared parse and adds no runtime
dependency beyond nikic/php-parser. Upstream's evaluation record (fixtures,
corpora, Bun/jscpd timings) is **upstream evidence** and is not repeated
here; see upstream `SPEC.md` §5.3 at `5dc9442`.

Semantics fixed by this decision, as implemented for PHP:

- **Token stream**: the shared parse's token list (`getTokens()`, PHP's own
  lexer) in order, skipping `T_WHITESPACE`, `T_COMMENT`, `T_DOC_COMMENT`,
  `T_OPEN_TAG`, `T_CLOSE_TAG`, `T_INLINE_HTML` and `T_BAD_CHARACTER`. PHP's
  lexer is exact, so upstream's template-literal re-scan concern has no
  counterpart.
- **Exact/normalized semantics**: identifiers (`T_STRING` except
  `true`/`false`/`null`, `T_VARIABLE`, `T_NAME_QUALIFIED`,
  `T_NAME_FULLY_QUALIFIED`, `T_NAME_RELATIVE`) map to one placeholder;
  literals (`T_LNUMBER`, `T_DNUMBER`, `T_CONSTANT_ENCAPSED_STRING`,
  `T_ENCAPSED_AND_WHITESPACE`, `T_NUM_STRING`) map to one placeholder;
  `true`, `false` and `null` (any case) are three distinct kinds; every
  other token contributes its token id. This detects exact (type-1) and
  identifier/literal-renamed (type-2) clones. Near clones (type-3) are
  **out of scope**: a divergence splits a match into maximal
  exact-normalized runs, each reported independently if above the minimum
  size.
- **Minimum clone size**: **100 normalized tokens and 3 lines**, both
  required (upstream's corpus calibration trellis-e924, kept; see
  [`docs/corpus-validation.md`](docs/corpus-validation.md)).
- **Grouping**: a clone group is the set of ranges sharing one identical
  normalized token sequence, with at least two members after dropping
  same-file token-contained members; no transitive pairwise merging.
  Within-file repeats count as clones.
- **Ranges** are token-exact maximal runs; a reported line range may
  include a partial boundary line. A token's end line is the line of its
  last byte (PHP heredoc tokens end in a newline).
- **Line-overlap review context** (trellis-8a72): clone findings add
  `facts.lineOverlap = { version: 1, overlaps, memberIndexes, spans }` —
  zero-based indexes into `facts.members` and the sorted union of inclusive
  `{ path, startLine, endLine }` ranges covered by at least two members of
  the group in the same file. This is line overlap, not proof of token
  overlap or a safe extraction opportunity. It does not participate in
  finding identity, metrics, scoring or comparison compatibility; missing
  overlap metadata means unknown, never false.
- **Overlap union**: the numerator is the union of code-classified lines
  (§5.1) covered by any member range, counted once per file; the
  denominator is the scope's total code-classified lines.
- **Production/test boundary**: detection runs **per source set** — token
  streams are never matched across sets; `generated`, `vendored`,
  `declaration-only`, and excluded files are never tokenized.
- **Bounded feasibility (work accounting v2)**: per source set
  **2,000,000 normalized tokens**, **100,000,000 work units**, 100,000
  streams, 32,000,000 numeric scratch cells, 200,000 retained groups and
  1,000,000 retained member occurrences. Callers may lower `maxTokens` /
  `maxMatchWork`; non-finite, fractional, negative or above-ceiling values
  are operational errors. Every stopped pass is `incomplete`, with its
  phase and cap and no uncommitted value presented as measured zero.
  Shared parsing precedes the detector and is not claimed to fit its
  scratch limit.

**Delivered bounded engine** (upstream pl-da6d / trellis-e55c, ported):
SA-IS induced suffix sorting, Kasai LCP and maximal-context interval
extraction, legacy-compatible ordering, bounded finalization and code-line
union accounting. The old quadratic engine remains only as a test reference
and oracle. Per-operation unit weights are upstream's; PHP charges O(n)
passes in blocks of at most 1,024 units and counts lexer tokens instead of
AST stack operations, so completed totals equal per-operation charging but
absolute work totals are not comparable with upstream's
([duplication parity](docs/parity/duplication.md)). The frozen
native-duplication contract is upstream's
`docs/research/native-duplication/README.md`.

**Revision (upstream trellis-06f8, kept):** the decision stands for the
native default engine and scoring basis. Pinned jscpd may become a
**supplemental, unscored** duplication evidence provider under §16 (provider
id `jscpd`); native clone groups and overlap-union line accounting remain
authoritative.

### 5.4 Dependency cycles

- **Graph construction**: PHP has no import statements. A module is one
  analyzed PHP file. Edges come from **symbol references resolved by
  `NameResolver`** — class-like names (class, interface, trait, enum) and
  namespaced functions and constants declared in the analyzed scope — plus
  `include` / `require` / `_once` with a literal path (a string, or
  `__DIR__` / `__FILE__` / `dirname(…)` concatenated with literals), the
  peer of literal dynamic imports. References come from the AST, so
  comments, docblocks and string contents cannot forge edges. A `use`
  import alone is not an edge; usages are the sites. References to symbols
  declared in the same file are not edges; a literal include of the file
  itself is a retained self-edge.
- **Resolution**: a global symbol table built from the syntax inventory
  (class-likes and functions case-insensitive; constants with a
  case-sensitive name). A miss whose namespace prefix matches a PSR-4 /
  PSR-0 mapping of the governing `composer.json` (nearest walking up;
  `autoload` + `autoload-dev`; workspace manifests' `autoload`) is an
  **unresolved (local)** edge (`no-target`); any other miss is **external**,
  recorded by fully-qualified name and never resolved into. Host PHP
  built-ins are always external. `vendor/` is never consulted; an include
  into it is external. A symbol declared in several files is unresolved
  (`ambiguous-symbol`) unless Composer's own mapping names exactly one of
  the declaring files. Unqualified global functions and constants declared
  nowhere locally are ignored (PHP's global fallback). Non-literal includes
  are unresolved (`non-literal-include`); an existing non-inventoried
  include target (`.phtml`, `.inc`, excluded output) is `out-of-scope`.
  Plain relative includes resolve against the including file's directory.
  `class_alias()`, string class names and container lookups are runtime
  only and never edges.
- **Edges are typed**: **runtime** edges are references that load code —
  `new`, static call / property / constant access (including enum cases),
  `extends`, `implements`, trait `use`, namespaced function calls and
  constant fetches, includes. **Type-only** edges are every other reference
  — parameter, return, property and class-constant types, `instanceof`,
  `catch` types, `::class`, attributes. One edge per ordered (from, target)
  file pair: runtime when any reference is runtime, otherwise type-only.
  Edge kinds are `class`, `function`, `const` and `include`.
  *(Implemented: `src/Metrics/Graph*.php` + `AnalyzeGraph.php` under
  `GRAPH_POLICY` version **`2.0.0`** — upstream `1.0.0` — with
  `edgeSource: resolved-symbol-references`, `typeOnlyEdges:
  retained-distinct`, `includes: literal-only`, `selfEdges: retained`,
  `externalPackages: recorded-never-resolved`, `ambiguousSymbols:
  unresolved`, `globalFallback: ignored`. `graph.edges.local.detail` is
  `{typeOnly, includes, outOfScope}`. [graph-cycles parity](docs/parity/graph-cycles.md).)*
- **Cycle measurement**: strongly connected components expose **complete
  cyclic module groups** (not first-cycle-only), with affected-module
  density and representative paths. Group identifiers and representative
  paths are stable across enumeration order. Package and repo views
  preserve cross-package cycles without double-counting. Disjoint,
  overlapping, acyclic, and self-include cases have specified, tested
  outcomes. *(Implemented: `src/Metrics/Cycles.php` + `AnalyzeCycles.php`,
  an exact port under `CYCLE_POLICY` version `1.0.0`. Runtime and type-only
  edges form two separate subgraphs — a pair linked runtime one way and
  type-only the other is not a cycle in either — and the two classes are
  **scored separately**; a group cyclic in both appears once per class. A
  retained self-edge is a size-1 group with representative path `[p, p]`.
  Ids `cycle-<n>` follow (smallest member, class) order. Emits
  `import-cycle.groups` / `import-cycle.modules` / `import-cycle.density`
  and one located `import-cycle` finding per group; incomplete graph
  coverage (unresolved local edges, parse diagnostics) rolls every cycle
  metric up `incomplete` with the graph's reasons and a machine-readable
  `unresolvedEdges` count.)*

The metric ids and the `import-cycle` / `graph.unresolved-import` finding
kinds keep upstream's names for contract parity.

### 5.5 Safeguards (hook/check inspection — separate from the score)

Safeguards inspect **configuration**, never execution, over a small
documented set of supported formats:

- Git pre-commit hooks (`core.hooksPath`, `scripts/hooks`, husky, lefthook,
  pre-commit, plus CaptainHook `captainhook.json`, GrumPHP `grumphp.yml[.dist]`
  / `grumphp.yaml[.dist]`, composer-git-hooks `extra.hooks`); supported
  agent hook surfaces. `.git/hooks` and `.git/config` are local state and
  are never inspected.
- lint / static-analysis / test scripts in `composer.json` `scripts`
  (strings or arrays of commands), including custom named scripts
  recognized through supported wiring — `@name`, `composer <name>`,
  `composer run[-script] <name>` — not named-tool presence alone.
  Recognized tools: lint — php-cs-fixer, phpcs, phpcbf, pint, ecs (bare `ecs`
  only with an option, no argument or `check`),
  `mago lint|format|fmt|fix`, parallel-lint, phpmd, phpmnd, jsonlint,
  editorconfig-checker, phpcheckstyle, `php -l`; static analysis —
  `phpstan analyse` (or `phpstan` with options and no command, whose default
  command is `analyse`), `mago analyze`, psalm, phan, `exakat project|analyze`,
  `artisan code:analyse`; tests — pest, phpunit, paratest, `codecept run`,
  behat, kahlan, tester, simple-phpunit, `phpspec run`, infection, `artisan test`,
  `php run-tests.php`. A tool counts only at the **command position**
  of a command, pipeline stage or `&&` / `||` / `;` segment, after leading
  assignments and wrappers — `sudo`, `env`, `time`, `nice`, `nohup`, `exec`,
  `command`, `call`, `timeout`, `xargs`, `npx`, `bunx`, `pnpx`, `uvx`,
  `travis_wait`, `travis_retry`, `xvfb-run`, `gosu`, `su-exec`, `parallel`; `php`, `phpdbg`, `hhvm` (a few
  options only), `python` (a `.py` script) or a variable naming a PHP binary
  as an interpreter; `composer exec`, `find -exec`, `sh|bash|su -c "…"`,
  `cmd /c`, `powershell -Command`; the package runners `pnpm|yarn exec|dlx`,
  `npm exec`, `pipx run`, `uv run`, `bundle exec`; `wp-env run <container> …`;
  the container wrappers
  `docker|podman [container|compose] run|exec` and
  `docker-compose|podman-compose run|exec` (the command follows the image
  operand; other subcommands wrap nothing); and `ddev`, `fin`, `symfony`,
  `lando`, `sail` (the command is at position 1) — optionally behind a
  `bin/` or `tools/` directory or `./`, with a `.phar`, `.bat`, `.cmd` or
  `.exe` suffix, `\` separators or a `$VAR/`, `$env:VAR/`, `${{ … }}/`
  prefix. Arguments, comments, quoted text, command substitutions, `case`
  arms and function headers never count (`echo phpunit`,
  `git commit -m rector`, `pip install sqlmap`, `` `phpunit` ``,
  `phpunit) make unit ;;`), a candidate with a `--version`/`--help`/`-V`/`-h`
  token is not an invocation, and `phpunit || true` (also a group) is not
  gating. Script references (`composer lint`, `@name`) and hook runners
  follow the same rule. A body that runs several kinds counts for
  each of them. Options may precede the php-cs-fixer and mago subcommands in
  the forms each CLI parses there (`php-cs-fixer -v fix`,
  `mago --workspace src lint`). A check that CI runs directly, with no
  composer script naming it, is `structurally-wired`, as is a CI step using
  a check action (`php-actions/phpunit`, `php-actions/phpstan`, `php-actions/phpcs`,
  `php-actions/phpmd`, `OskarStark/phpstan-ga`, `OskarStark/php-cs-fixer-ga`,
  `aglipanci/laravel-pint-action`, `10up/wpcs-action`, `overtrue/phplint`). `phpstan` with no command runs its default
  `analyse` and counts, except for its other commands (`worker`, `clear-result-cache`,
  `diagnose`, …); setup, configuration and listing modes (`phpcs --config-set`,
  `phpunit --list-tests`, `psalm --init`, …) are not checks. A command over 16 KiB or 1,024 words,
  or with more than 64 distinct invocations, is not read: its CI file is `unknown` and says so, and a composer script with such a
  command is an unread script, not a failed manifest. It keeps its name and line, has no commands (nothing in it is matched, and a
  `@name` reference to it is a dead end), and every check kind that no other script and no CI step wires is `unknown` instead of
  `absent` or `configured`, with a note naming the script (cut to 80 bytes, never its text). So is a script whose value is not a string
  or a list of strings, and so is any script past the CI byte and command budgets (8,000 commands and 1 MiB of command text for the CI
  files and the composer scripts together; a CI file past them is `unknown`). A repeated script key is read as its last value.
  A file that is not valid UTF-8 is not read as if it were: a `composer.json` that is not (composer refuses it) is an unparseable
  manifest, so the script safeguards are `unknown`; a CI file, a JSON, YAML or NEON tool config, a hook config or a budget file that is
  not (the parsers of those files refuse it) is `unknown` and says so; only the files whose consumer decodes like Node (`package.json`,
  `.claude/settings.json`, a Jenkinsfile) are read with each invalid byte replaced by U+FFFD. A check that runs but cannot gate is `configured`, never `absent`: a
  composer script or CI command whose failure is lost (behind a masking `|| true`, after `set +e`, before the last command of a step whose shell goes on after a failure, in a pipe without `pipefail`, in the background, negated; each says which in its note, and a status that the script passes on to an `exit` is not lost), and every command a CI
  reader collects as non-gating (`continue-on-error`, `allow_failure`, manual jobs,
  `workflow_dispatch`-only workflows, epilogues and `after_script`, unpromoted
  Semaphore pipelines, Travis jobs named in `allow_failures`, workflows with
  `on: []`, Jenkins `post` / `warnError` / `catchError(SUCCESS)` / `returnStatus`
  and a `try` whose `catch` swallows the failure), is located and noted as running without gating; reports-only tools
  (PhpMetrics, PHPQA, `php-semver-checker compare`, ZAP actions without
  `fail_action: true`) stop at `configured`. CI that was not read or not followed
  (`include:`, local composite actions, Scripted Pipelines) is named in the note of a
  `configured` or `absent` result, which then never claims that no reference exists.
  Add-on packages
  (Larastan, Bladestan, Dead Code Detector, PHPCompatibility) only add a
  note that dependency presence is not evidence.
- Coverage / file-size / duplication budgets and references to the checks
  that enforce them: the JSON budget files, `.jscpd.json`, Infection
  `minMsi` / `minCoveredMsi`, and inline `pest --coverage --min=N` /
  `infection --min-msi=N`; without a jscpd config, a composer script or CI
  step running `phpcpd` is the duplication surface. `phpunit.xml` is never a
  budget (PHPUnit has no coverage gate).
- CI configurations, parsed into one command model so every wiring rule
  applies to all of them: GitHub Actions workflows, `.gitlab-ci.yml`,
  `.circleci/config.yml`, `.travis.yml`, `.semaphore/semaphore.yml` (and the
  files reached through literal `pipeline_file:` values) and a Declarative
  `Jenkinsfile` (literal `sh`/`bat`/`powershell`/`pwsh` steps). Non-GitHub
  providers are parsed (`Yaml::parse` with custom tags) and walked
  structurally, per provider, for the commands that run — GitLab
  jobs through their effective configuration (`extends` per key, `!reference`
  reads the key it names; a hidden job only through them). A command that
  runs but cannot gate — Travis `after_*`, GitLab `after_script`, Semaphore
  epilogues, a literal `continue-on-error: true`, `if: false` (also
  `${{ false }}`), `when: never`/`manual`, `allow_failure: true`, a CircleCI
  `when`/`unless` condition or workflow, a Semaphore `skip` or a promotion
  without `auto_promote` — is collected as non-gating (it configures its check,
  see below); a job nothing reaches is not read; a GitHub `run` under a `shell` that is not a
  shell is skipped, and a `run` that is exactly `${{ matrix.<path> }}` is
  looked up in the job's matrix (not evaluated). A GitLab `include:` of a
  local file of the repository is read and merged (round 24); any other
  `include:`, `import:`, `orbs:`, `setup: true`, `commands_file:`,
  `@Library`, `library(` and `load ` pull commands from elsewhere and are
  never followed (a GitLab `include:` or a Travis `import:` that is not read
  makes the file's commands non-gating). An
  unparseable or non-mapping YAML file (GitHub included), a file over
  1 MiB or over the walkers' work budget, and a Scripted Pipeline
  (arbitrary Groovy) are `unknown` and contribute no commands. No read leaves
  the repository: a file or directory that resolves through a symlink to a
  place outside the root, or to no file at all, is `unknown` with a message that
  names no target. A config file over 1 MiB is `unknown` for every reader, a JSON config over 256 KiB or whose decoded size, estimated from raw counts of its `[`, `{`, `,` and bytes before it is decoded, is over a fixed limit (24 MiB for one, 64 MiB for an inspection) is too, and a
  YAML text over 512 KiB, or whose estimated parse time or memory is over a fixed
  limit, is refused before it is parsed (`unknown`); the estimate is made from raw
  counts of the bytes of the text (its size, lines, `,` `[` `{`, `<<`, `*`, `!`,
  nesting by indentation and `- ` chains, and runs of blanks), none of which depends
  on what the parser makes of the text, and the time is summed over the inspection.
  `symfony/yaml` is required from 7.4.18 (7.x) or 8.1.6 (8.x), the first release of each
  branch whose parser limits the nesting of flow collections before it recurses into them:
  on 7.3.x and 7.4.0 to 7.4.11 the nesting and alias arguments of `Yaml::parse` are
  silently ignored, 7.4.12 to 7.4.17 and all of 8.0 and 8.1.0 to 8.1.5 recurse before they
  check (a 70 KB text of unclosed brackets is fatal at 128M), and 8.0.0 to 8.0.11 do not
  take the arguments at all. A merge of one alias (`<<: *name`) is priced at the entries
  of its anchor's block, not of the whole text, when the text is of a form in which a
  block's extent is its indentation; every other merge keeps the whole-text price. No note, issue or finding
  carries a parser message or a quotation of a file: they name the file, the line
  of a syntax error, a script, a tool, a path or an action, and a
  broken-reference finding carries the command it came from (at most 2 KiB, cut
  and marked, as is every note and every string of a finding; a result's `notes`
  field joins at most 43 notes, so it is under 90 KB). What an inspection builds per command is capped
  (100 surfaces per inspector, 200 locations and 40 notes per result, 200
  findings, each followed by "and N more"), and the level is computed from all
  matches.
- The tool catalog — safeguards `architecture-check` (deptrac, `mago guard`,
  PHPat in the PHPStan neon, Pest arch tests in `tests/ArchTest.php` and the
  other usual paths, wired by a CI Pest run whose arguments select no tests
  and whose PHPUnit configuration holds the file), `dependency-check` (`composer validate` /
  `check-platform-reqs`, composer-normalize, composer-require-checker,
  composer-unused, validate-prefer-lowest), `security-check` (`composer
  audit`, `roave/security-advisories`, ZAP, sqlmap), `code-quality-check`
  (Rector, PhpMetrics, PHPQA, php-semver-checker, Code Climate, Scrutinizer)
  and `performance-check` (PHPBench, Blackfire) — from a parseable config
  file, a composer script, a CI step or a CI action. Executable PHP configs
  (`rector.php`, `deptrac.php`, `composer-unused.php`) are `unknown`, never
  evaluated.

The panel is always the same fourteen ids, in order: the eight upstream ids
(`pre-commit-hook`, `agent-hooks`, `lint-script`, `typecheck-script`,
`test-script`, `coverage-budget`, `file-size-budget`, `duplication-budget`)
and the PHP extension `ci-pipeline`, `architecture-check`,
`dependency-check`, `security-check`, `code-quality-check`,
`performance-check`. The `id` of a safeguard result is an open slug, so the
extension needs no schema version change.

Each safeguard is reported at one of four **evidence levels**:

| level | meaning |
|---|---|
| `absent` | no configuration surface found |
| `configured` | configuration exists — including a check that CI or a script runs but cannot gate (behind `\|\| true`, `continue-on-error`, `allow_failure`, a manual job or promotion, `workflow_dispatch`-only, an epilogue or `after_script`, a report-only tool): it is a surface, with a note saying so |
| `structurally-wired` | configuration is verifiably connected to an enforcement point (e.g. a CI step invoking the check script) that runs at a gating phase, in a position where, as far as the static reading shows, the failure of the check fails the step (it is not behind `\|\| true`, `continue-on-error`, a lost status, a branch that never runs or a shape the reading does not follow); it does not claim that CI actually ran or that branch protection requires the job |
| `unknown` | the surface uses unsupported constructs (arbitrary shell, executable configuration, non-literal or out-of-repo `core.hooksPath`) — explicitly unverified |

Rules:

- **Passing execution is never inferred.** trellis-php reports that a check
  is wired, not that it succeeds.
- Broken local hook/check references produce **located findings** (path +
  range). Paths under dependency-installed directories (`vendor/`,
  `config.vendor-dir`, `config.bin-dir`, phive `tools/`) are never local
  references, so a fresh checkout yields no false broken references.
- Unsupported shell constructs or executable configuration remain `unknown`
  — never guessed. Executable runners (`php <file>.php`, Composer PHP
  callbacks such as `App\Checks::all`) stop the wiring chain.
- **No score credit.** Safeguard results do not enter the sloppiness index
  in either direction, and the presence of agent-instruction files grants
  no structural credit.

*(Implemented: `src/Safeguards/`; [safeguards parity](docs/parity/safeguards.md).)*

---

## 6. Data shapes (versioned contracts)

All contracts are validated at every boundary by `Trellis\Contract\Schema`,
an in-house validator reproducing the zod 4.4.3 subset upstream uses
(messages, abort rule, output key order), and carry the §3.5 schema
version. Schemas reject invalid ranges, non-finite numbers, missing required
version data, and misleading `complete` states. Contract values are plain
PHP arrays with upstream's key names and order; an absent optional value is
an absent key. Encoding emits `{}` for empty objects.

### 6.1 Metric value

```jsonc
{
  "id": "duplication.density.production",
  "state": "complete",              // complete | incomplete | unsupported | not-applicable
  "value": 0.006182,                // finite number, unit per metric catalog
  "unit": "ratio",
  "numerator": 113,                 // optional raw pair (unique duplicated lines)
  "denominator": 18280,             //   (analyzed lines)
  "detail": { /* per-metric extras: distributions, group counts, ... */ }
}
```

### 6.2 Finding

```jsonc
{
  "kind": "complexity.hotspot",     // stable, versioned kind
  "path": "src/Contract/Schema/Issues.php",   // repo-relative POSIX
  "range": { "start": { "line": 95, "column": 5 }, "end": { "line": 171, "column": 6 } },
  "summary": "CC 35, mass 286.487, nesting 2, SLOC 67",
  "facts": { "rank": 1, "name": "message", "functionKind": "method", "cc": 35 /* … */ },
  "identity": { "version": "1.0.0", "state": "identified" /* scopes, function */ }
}
```

Scoped native hotspot identity v1 is defined in
[`docs/hotspot-identity.md`](docs/hotspot-identity.md), including the PHP
function-form table and the historical compatibility matrix. Schema 1.2.0
requires identified or explicitly ambiguous provenance on native hotspots.

### 6.3 Safeguard result

```jsonc
{
  "id": "lint-script",
  "evidence": "structurally-wired", // absent | configured | structurally-wired | unknown
  "locations": [ { "path": "composer.json", "range": { "start": { "line": 73 }, "end": { "line": 73 } } } ],
  "notes": "referenced from CI (.github/workflows/publish.yml: lint)"
}
```

### 6.4 Report

```jsonc
{
  "schemaVersion": "1.2.0",
  "analyzerVersion": "1.0.0",
  "scoringVersion": "0.2.0-provisional",
  "repo": { "root": "/abs/path", "identity": "acme/billing" },
  "sourceCoverage": {
    "production": { "files": 214, "sloc": 18280 },
    "test": { "files": 169, "sloc": 22627 },
    "excluded": { "files": 100, "note": "build outputs and config-excluded paths — not analyzed" },
    "unsupported": { "files": 1, "note": "non-PHP sources, not analyzed" }
  },
  "completeness": "complete",       // rolled up from metric states
  "metrics": { /* §6.1 by id, raw values separate from contributions */ },
  "score": {
    "index": 50,                    // 0–100, LOWER IS BETTER — not a percentage
    "direction": "lower-is-better",
    "partial": false,               // true when a required dimension is incomplete
    "contributions": [ /* per-dimension points, traceable to raw metrics */ ]
  },
  "findings": [ /* §6.2, deterministically ordered */ ],
  "safeguards": [ /* §6.3 — separate; never folded into score */ ],
  "run": { "auditedAt": "2026-10-27T13:59:34.617Z", "durationMs": 7761 },
  "evidence": { /* §6.6 — native analysis identities + optional provider analyses */ }
}
```

The deterministic measurement payload (everything except run metadata such
as `auditedAt` and durations) is equality-stable per §3.5. The JSON
renderer re-validates the contract at the boundary.

### 6.5 Audit configuration (declarative)

Per-repo configuration is data, not code — **no executable hooks**. It is
read from `trellis.yaml` with symfony/yaml; nothing in the target is
executed or included.

```yaml
# trellis.yaml (optional; sensible defaults without it)
source:
  exclude: ["src/Generated/**"]        # additions to documented defaults
  classify:
    "tools/**": "test"                  # explicit source-set overrides
providers:                             # optional provider selection (§16) — additive, unscored
  jscpd:                               #   no provider requested by default
    mode: normalized                   #   exact | normalized | near
  deptrac:                             #   declared architecture rules — inline data, never
    rules:                             #   a target's own deptrac.yaml
      - kind: boundary
        name: domain-must-not-depend-on-http
        allowance: forbidden           #   forbidden, or allowed as an explicit exception
        edges: [runtime, type-only]    #   the dependency kinds the rule governs
        from: { path: "^src/Domain/" } #   start-anchored, repo-relative scope selectors
        to: { path: "^src/Http/" }
      - kind: cycle
        name: no-runtime-cycles
        edges: [runtime]
  dead-code-detector:                  #   declared reachability context — explicit entries,
    entries: [bin/console]             #   public surfaces and test participation; an absent
    public: [{ path: src/Kernel.php }] #   key records undefined reachability, never dead code
    tests: excluded
policy:                                 # failure policy only — never mutates scoring weights
  maxIndex: 40
  regression:                           # score regression vs a baseline report (§9)
    maxIncrease: 2                      # absolute tolerance, in index points
    maxIncreasePercent: 10              # relative tolerance, % of the baseline index
  budgets:
    duplication.density.production: { max: 0.05 }
  failOnNew: [import-cycle, complexity.hotspot]
  requireEvidence: [jscpd]              # demanded provider evidence (§16.3)
```

Provider selection (`providers`) names exactly the known optional
providers — `jscpd`, `deptrac`, `dead-code-detector`, `sonarphp`; any other
id (including upstream's `dependency-cruiser`, `knip`, `sonarjs`) is invalid
configuration. In this release line every requested provider resolves to
located `unsupported` evidence (§16). Selection never mutates scoring: the
default audit (no block) requests nothing, stages nothing and launches
nothing.

Architecture rules (`providers.deptrac.rules`) are upstream's bounded
declarative dependency-rule subset — boundary, cycle and unresolved rules
over explicit runtime / type-only edge kinds. Unknown rule kinds,
executable tool configs, ambiguous rule sets and invalid patterns are
rejected at load time; selectors are compiled with the same regex engine
the future adapter will use. Reachability configuration
(`providers.dead-code-detector`) is upstream's reachability context;
`public` export names must be PHP identifiers. Both compiled policies'
normalized digests ride the analysis identity (§16.2).

Policy budgets gate the run; they never change how the index is computed
(§7). A budget key may name a provider's namespaced evidence
(`provider.jscpd.pairs`), evaluated only over that analysis's carried
evidence, never a fabricated zero. `requireEvidence` lists provider ids
whose evidence the policy demands: a required analysis that is
unrequested, unavailable, unsupported or incomplete fails the run closed
(§16.3) even when the native score is complete.

Loading errors are operational: `invalid trellis.yaml: <path>: <message>`
for schema violations, a `ConfigError` naming the file for YAML syntax
errors. An empty document means defaults.

### 6.6 Provider evidence

Provider observations join the report as an **additive, namespaced
evidence area** (`evidence`) — never inside `metrics`, never as native
finding kinds, never inside `score`. The area also carries the native
analyses' identities (`trellis.complexity`, `trellis.duplication`,
`trellis.dependency-graph`, `trellis.import-cycles`) with their selected
files and content fingerprints. Each provider entry carries provider
identity, analysis identity, observed coverage, one of the §16.2 states,
and located findings. Older reports without the area remain valid, and its
absence reads as `unrequested` (§16.6), never as a failure.

---

## 7. Scoring — the provisional formula

Scoring is a **pure function** of structural raw metrics
(`scoringVersion: 0.2.0-provisional`), ported unchanged from upstream and
cross-checked against upstream's implementation on 700 random metric sets
with identical output, explanation strings included. Constants are
recalibrated only with a scoring-version bump.

Formula rules:

- **Dimensions**: complexity/erosion, duplication, dependency cycles
  (`import-cycle`). Overlapping signals (complexity, erosion, size) are
  **grouped** so a repo is not penalized multiple times for the same
  underlying tangle.
- **Normalization**: each dimension normalizes its raw metric against
  documented thresholds into 0–100 points; the index is the documented
  weighted sum, clamped to 0–100 with stable rounding. Lower is better, and
  the function is monotonic: no code change that worsens a raw metric may
  improve the index.
- **Contributions**: every point is traceable — the report lists each
  dimension's contribution alongside the raw metrics and findings that
  produced it.
- **Missing-analysis policy**: a required dimension that is `incomplete`
  flags the headline index (§3.4); it is never treated as zero debt.
- **Aggregation**: package scores roll up from summed masses/counts, not
  averages of package ratios.
- **No offsets**: safeguards, test code, and infrastructure contribute
  nothing (§3.4). Policy budgets (§6.5) gate pass/fail; they do not mutate
  weights.
- **Providers never score** (§16.5): the formula consumes native metrics
  only.

### 7.1 The provisional constants

`src/Scoring/Formula.php` pins every constant below in `SCORING_FORMULA`
under `SCORING_VERSION`; `src/Scoring/Sloppiness.php` implements
`scoreSloppiness($metrics)` over contract metric values. The function takes
**no configuration input**, so policy budgets can never mutate the weights —
the strict audit-config schema rejects scoring keys outright.

The index scores the **production** source set only; test-set metrics are
reported raw (§3.1) and never offset production debt. Dependency cycles are
repo-level by construction.

| dimension | weight | terms (raw value ⇒ saturation ⇒ 100) |
|---|---|---|
| `complexity-erosion` | 0.50 | `erosion.eroded-share.production` @ 0.25; `erosion.eroded-count.production` log scale 20 |
| `duplication` | 0.30 | `duplication.density.production` @ 0.15; `duplication.groups.production` log scale 15 |
| `import-cycle` | 0.20 | `import-cycle.density` @ 0.10; `import-cycle.groups` log scale 5 |

- Density terms normalize linearly: `100 × min(1, value / saturation)`.
  Absolute counts use `b = ln(1 + count / scale)`, then `100 × b / (1 + b)`.
  There is no finite count saturation and no repository-size denominator.
  Each dimension retains a 50/50 count/density blend. Clean additions
  cannot reduce count contributions or erase hotspot weight; unsaturated
  densities can still decrease. The integer headline can round away small
  changes. See [count calibration](docs/count-calibration.md) — the
  calibration evidence is upstream's; the PHP corpus confirms the pair
  directions, and the constants have not been recalibrated on PHP
  repositories.
- `index = clamp(⌊Σ weight × dimension + 0.5⌋, 0, 100)` — round-half-up
  over IEEE-754 doubles, stable across runs and platforms. Each reported
  contribution is the **largest-remainder integer apportionment** of its
  exact weighted points (ties by dimension id), so contributions always
  sum exactly to the index.
- **Missing analysis is never zero debt**: a dimension whose required
  metrics are `incomplete` (or absent) scores at its full weight and the
  headline is flagged `partial`. A `not-applicable` ratio with complete
  zero counts is a genuinely empty scope and scores 0.
- **Aggregation**: the formula consumes only summed-mass repo metrics.
  Per-package ratios in metric `detail` are explanatory and are never
  averaged into the index.

---

## 8. Offline, no-model, and zero-footprint invariants

An audit run, end to end:

- **No model.** No agent process, provider SDK, prompt, or API key is
  involved in any code path.
- **No network.** All native analysis is local parsing and arithmetic. No
  process is started during an audit.
- **No Git required.** Dirty worktrees and uncommitted files are analyzed
  as they exist; non-Git directories audit fine.
- **No credentials.** Nothing to authenticate against.
- **No database by default.** An audit without explicit persistence flags
  is stateless: it creates no hidden database or report files. History
  (§10) is opt-in.
- **No installed project dependencies, no target code.** trellis-php never
  runs `composer install`, never executes the target's Composer scripts,
  tests or hooks, never reads its `vendor/`, and never includes, evaluates
  or autoloads its PHP files — executable configs such as
  `.php-cs-fixer.dist.php` are read as text. Absent dependencies only make
  references external by name (§5.4).
- **Controlled optional-provider execution** (§16.4): in this release line
  no provider adapter exists, so no provider process, staging or scratch is
  ever created.

*(Verified: `tests/Audit/OfflineTest.php` runs the audit in a guarded PHP
child process with process, network and DNS functions disabled,
`allow_url_fopen=0`, an empty `PATH` and home/temp directories inside a
snapshotted work dir; hostile target scripts and hooks would leave markers.
Byte snapshots prove zero footprint for a default and a provider-requesting
audit; with history the only new file is the requested database.)*

---

## 9. Baseline comparison & failure policies

The scoped-hotspot matching contract and historical fallback boundaries are
specified in [`docs/hotspot-identity.md`](docs/hotspot-identity.md). Native
hotspots match only on unique compatible scoped identities; ambiguity never
falls back to historical pairing and never bypasses scored compatibility.

- **Artifact comparison**: two saved JSON reports compare directly — no
  Git, no SQLite. Comparison requires compatible analyzer/scoring/
  configuration/source-scope semantics; incompatible pairs are reported
  explicitly.
- **Finding matching is conservative**: modern native hotspots match by
  scoped identity; historical hotspots and other kinds retain kind + path
  matching with tolerance for line shifts. Ambiguous matches are reported
  as new/resolved pairs rather than silently paired. Reports classify
  findings as new, resolved, or persistent.
- **Tolerances**: absolute vs. relative tolerances are documented per
  policy knob; score regression uses the configured tolerance, not zero.
- **Policies are independent**: metric budgets, score-regression, and
  new-finding policies are evaluated independently — a better aggregate
  index cannot suppress a configured cycle or hotspot failure. Policies
  return structured reasons.
- **Exit codes**: `0` clean; `2` when a policy trips (the report is still
  emitted to stdout; reasons go to stderr); `1` on operational error (the
  audit could not run). Policy failure and operational failure are always
  distinguishable.
- **Provider failure semantics** (§16.3): a requested provider that cannot
  run becomes located evidence in the emitted report — never fabricated
  metrics, never a silent clean result. A declarative requirement violated
  by it trips policy (exit `2`); invalid provider configuration remains an
  operational error (exit `1`).

*(Implemented: `src/Compare/` — `Load.php` reads a saved JSON report and
re-validates it against the §6.4 contract (failures are operational errors,
never policy failures). `Compare.php` compares two validated artifacts:
comparability is refused explicitly on schema/analyzer/scoring version,
metric-catalog, scored-measurement semantics (a scored analysis's recorded
producer identity and options, including the PHP version), or
supplied-configuration mismatches, while unverifiable configuration and
changed source scope are reported as caveats; finding matching uses scoped
identities for modern native hotspots and kind + path for historical
hotspots and other kinds, with unlimited line-shift tolerance inside a 1:1
group. `Policy.php` evaluates max-index, metric budgets, score regression
(absolute `maxIncrease` points / relative `maxIncreasePercent` of the
baseline index) and `failOnNew` kinds independently; baseline-dependent
policies skip on an absent baseline but fail closed on an incompatible one.
Ordering uses `strcmp` (byte order), so findings in mixed-case paths list in
a different order than upstream's ICU `localeCompare` — never a different
classification. [compare-store-history parity](docs/parity/compare-store-history.md).)*

---

## 10. History (optional)

- Persistence is **opt-in** (`--history` / SDK `history: true`); the
  default audit is stateless (§8).
- When enabled, runs append to a local SQLite database through PDO
  (`ext-pdo_sqlite`; append-only migrations, upstream's SQL verbatim,
  `user_version` gating). The database lives at
  `~/.trellis-php/trellis.db` (`HOME`, else `USERPROFILE`); `TRELLIS_DB`
  or `--db` overrides it, and `:memory:` passes through. Without the
  extension, `--history` is an operational error with an actionable message;
  nothing else needs it.
- Repository identity (`<label>#<sha256(canonical root)[:12]>`, the label
  being the report's declared identity — the root `composer.json` `name` —
  else the directory basename; the root is hashed in POSIX form) avoids
  accidental collisions between unrelated directories that share a basename
  or a package name.
- Trend queries and baseline selection use only compatible runs (§3.5),
  reusing the scored-basis verdict over the stored JSON; foreign or corrupt
  rows are never compatible.

---

## 11. Fleet & standards (optional consumers)

- **Fleet** (`targets.yaml`) orchestrates the same core over multiple repos
  and aggregates results; per-repo findings and completeness are preserved,
  and fleet results match independent core audits. Unknown configuration
  keys are rejected; relative paths resolve against the declaration's
  directory. No scheduling or hosting is added. Fleet runs are stateless by
  default; `--history` records each run. The fleet exit rollup fails on
  target errors and tripped declarative policies only.
- **Standards / canonical-config drift** is a **separate capability**: it
  compares shared tooling files against the bundled canonical set, and its
  results **do not contribute to the sloppiness index** in either direction.
  Drift rides along per fleet target as non-scoring evidence. The matchers
  (`exact`, `text`, `json-subset`, `yaml-subset`, `template`), manifest
  schema and report format are upstream's. The bundled set is a PHP set
  (manifest version `1.0.1`, restarted at `1.0.0` rather than continuing
  upstream's TypeScript line): `.php-cs-fixer.dist.php`, `phpstan.neon.dist`,
  `phpunit.xml.dist`, `.jscpd.json`, `.github/workflows/ci.yml`,
  `.github/dependabot.yml`, `AGENTS.md`, `scripts/hooks/pre-commit`. Target
  files are data — JSON and YAML are parsed, everything else is compared as
  bytes or text, and nothing is included, evaluated or autoloaded.
- **Brand check** (`trellis brand`) reports static findings against the CLI
  brand standard ([`docs/brand-standard.md`](docs/brand-standard.md)),
  mapped to Composer `bin`, Packagist badges and symfony/console command
  registrations. Unscored.

*(Implemented: `src/Fleet/`, `src/History/`, `src/Standards/`;
[standards-guides-scoring parity](docs/parity/standards-guides-scoring.md).)*

---

## 12. CLI & SDK surface

```
trellis audit <path>           # measure + score; print report
  [--json|--md] [--out <file>]
  [--baseline <report.json>]   # compare against a saved report (§9)
  [--config <trellis.yaml>]
  [--provider <id[:mode]>]     # optional evidence provider, repeatable (§16)
  [--history] [--db <path>]    # opt-in persistence (§10)
  [--quiet|--verbose]
trellis compare <a.json> <b.json>   # artifact comparison without an audit
trellis fleet                  # optional multi-repo run (§11)
trellis report                 # history views (only with --history data)
trellis drift <path>           # canonical drift (separate capability, §11)
trellis standards              # canonical manifest + versions
trellis brand <path>           # static CLI brand findings (unscored)
trellis guide cleanup          # bundled instructions only; no audit or agent execution
```

`trellis` is `vendor/bin/trellis` when installed with Composer and
`php bin/trellis` in a checkout. For `audit`, `--out <file>` sends the
report to that file instead of stdout, including when policy fails.
`--json`/`--md` override the file extension's format. The write confirmation
and policy failure reasons go to stderr; `--quiet` suppresses the
confirmation and progress. The CLI entry point raises `memory_limit` to
`2G` unless it is already higher (`TRELLIS_MEMORY_LIMIT` overrides) and
disables PHP's cycle collector around the audit; the core and SDK never
touch process state.

The cleanup workflow is canonical in `src/Guides/Cleanup.php`.
`Guides::getGuide()`, the thin CLI `guide <name>`, and SDK
`Client::guide($name)` share that content. Reading guidance needs no target
and performs no workspace I/O or command execution. Unknown names fail with
the supported names; the CLI returns exit 1. Human/Markdown output is the
guide text; JSON and the SDK return `{ name, content }`.

- Terminal output shows headline index + completeness, raw metric
  summaries, score contributions, ranked hotspots, and safeguard evidence;
  JSON carries the full structured report; Markdown is a bounded summary.
  Every displayed score carries its direction and scoring version (§3.4).
  The renderers (`src/Report/`) emit byte-identical text to upstream's for
  equivalent input (81 golden renderings), with no ANSI escapes.
- The SDK (`Trellis\Client\Client`) exposes `audit`, `compare`, `fleet`,
  `report`, `drift`, `brand`, `guide`, `assessPolicy` and `assessFleet`
  over the same core; deep-equal tests prove CLI and SDK are one code path.

*(Implemented: `trellis audit` folds `Audit\Run::runWorkspaceAudit()` —
configuration (`--config`, else the root's `trellis.yaml`) → the
deterministic core → baseline resolution (`--baseline`, else the latest
compatible stored run when `--history` is on) → declarative policy
assessment → opt-in persistence. `trellis compare` folds
`Compare\Run::runComparison()` with terminal/Markdown views in
`src/Report/CompareRender.php`; an incompatible pair fails closed (exit 2,
the comparison still emitted). The CLI is symfony/console with upstream's
commands, flags, output variants and exit codes; help layout and
usage-error wording are symfony/console's
([cli-client-fleet parity](docs/parity/cli-client-fleet.md)).)*

---

## 13. Tech stack & conventions

- **Runtime:** plain `php` CLI ≥ 8.3 and Composer 2. No Bun or Node in the
  product or its gates.
- **Language:** PHP with `declare(strict_types=1)` everywhere; PSR-4; PHPStan
  2 (repo level 8, canonical level 9).
- **Parsing:** nikic/php-parser ^5 (`ParserFactory::createForHostVersion()`,
  `ErrorHandler\Collecting`, `NameResolver`, the token list) — one shared
  parse layer reused by all **native** metrics within an audit. A broken
  file is located and marked incomplete, never fatal. Optional providers
  (§16) may run their own pinned engines behind the §16.4 boundary.
- **Validation:** `Trellis\Contract\Schema` at every external boundary
  (contracts, configuration).
- **Lint/format:** PHP-CS-Fixer, PER Coding Style plus risky rules.
- **Storage:** PDO SQLite (opt-in history only).
- **CLI:** symfony/console; progress and handled errors write to stderr.
  **YAML:** symfony/yaml.
- **Conventions:** `PascalCase.php` files with one `final class`; upstream
  exported functions become `public static` methods with the same name;
  tests as `tests/<Module>/<Name>Test.php` (Pest 4), golden fixtures under
  `__golden__/`; plain arrays at the JSON boundary; `strcmp` ordering;
  JS-compatible number and JSON text through `src/Support/`. trellis-php
  keeps the quality-gate ratchets and audits itself with the deterministic
  audit (dogfood, §14). Binding detail:
  [`docs/porting/conventions.md`](docs/porting/conventions.md).

### 13.1 api>cli>sdk core discipline

All behavior lives in the surface-agnostic core namespaces under `src/`;
the CLI is a thin symfony/console pass-through and the SDK a client whose
request and response shapes mirror the core's arrays. There is exactly one
implementation of each operation, so surfaces cannot drift. There is **no
HTTP server**; a network API remains a deferred surface over the same core.

---

## 14. Validation and acceptance

Native measurement is tested against a fixed PHP corpus with recorded
analyzer versions, runtime and memory budgets
([`docs/corpus-validation.md`](docs/corpus-validation.md)). Paired
refactors exercise clone removal, branch growth, cycle introduction and
clean-addition dilution; every pair reproduces upstream's index move. Score
changes require versioned calibration. Corpus preparation is separate from
offline audits.

CLI, SDK and fleet parity tests exercise the same core, configuration,
policy and optional history. The upstream test suites are ported per
package (status in [`docs/ts-php-parity.md`](docs/ts-php-parity.md)). A
packaged-install smoke test is not automated yet; see
[release acceptance](docs/release-acceptance.md).

trellis-php audits itself offline (`trellis.yaml` excludes `corpus/**`). A
regression in its own sloppiness index is a real failure; safeguards and
optional provider evidence never offset the score.

---

## 15. Deferred / open

- **Unused-code analysis** — deferred as a native capability; optional
  advisory reachability evidence (`dead-code-detector`) is contracted in
  §16.
- **Broader architecture rules** — enforced layering/boundaries beyond
  cycle detection (optional advisory evidence for declared rules, `deptrac`,
  is contracted in §16; native enforcement stays deferred).
- **Provider adapters** — phase 2 (§16).
- **Project verification execution** — actually running checks; trellis-php
  stays an inspector, not a runner.
- **Other language adapters** — Blade and the rest stay `unsupported`
  coverage, so they can land later without a schema break.
- **Web dashboard, hosted/scheduled service, auto-remediation fan-out** —
  adjacent surfaces over the same core, not now.

Port-specific open items (PHPStan level 9, an output-sensitive duplication
extraction for long periodic token runs, a packaged smoke test, PHP
calibration) are tracked in [`docs/ts-php-parity.md`](docs/ts-php-parity.md).

---

## 16. Optional quality-evidence providers (integration contract — plan `pl-43c5`)

> **Implementation status (trellis-php).** Phase 1 delivers the seams only:
> provider ids, configuration blocks, the `--provider` flag,
> `policy.requireEvidence`, the report evidence area, evidence comparison,
> history and rendering. **No adapter is delivered**: every requested
> provider resolves to located `unsupported` evidence with the reason
> "adapter not delivered in trellis-php phase 1". Upstream delivered jscpd,
> dependency-cruiser and Knip adapters and deferred SonarJS; their PHP
> peers are phase 2. See [`docs/quality-evidence.md`](docs/quality-evidence.md).
> Native measurement and scoring remain authoritative.

### 16.1 What a provider is — and is not

A **provider** is a pinned, deterministic local analysis tool that
trellis-php may run — **only when explicitly enabled by the operator** — to
add supplemental engineering-quality evidence to a report. Contracted
candidates, with their PHP ids: `jscpd` (duplication evidence; jscpd
supports PHP), `deptrac` (declared architecture-rule evidence; peer of
dependency-cruiser), `dead-code-detector` (contextual reachability
candidates; shipmonk/dead-code-detector, peer of Knip); `sonarphp` is gated
(§16.7).

A provider is **not**: a model, agent, or network service; a replacement
for any native analyzer; a scored signal; a runner of the target's scripts
or configuration; or any new default behavior. A provider's absence never
marks code clean or dirty.

The contract revises two foundation restrictions — the restrictions, never
the guarantees — exactly as upstream: a provider may run its own pinned
engine behind the §16.4 boundary (the shared-parse rule governs native
measurement only), and an explicitly enabled provider may run as a
controlled local subprocess over an isolated staged view. Neither applies
in phase 1, because nothing runs.

**Unchanged guarantees:** no-model execution; no target commands and no
executable target configuration; no audit-time downloads; and the default
audit stays offline and zero-footprint (§8) — an unrequested provider runs
nothing.

### 16.2 Identity, coverage, status, and states

Every provider analysis recorded in a report carries:

- **Provider identity** — a stable provider id, the pinned tool version,
  the trellis-php adapter version, and the exact mode/option set supplied.
  Phase-1 entries record `toolVersion` / `adapterVersion` `0.0.0` and mode
  `capability-request`.
- **Analysis identity** — the input snapshot identity (selected source sets
  and files with content fingerprints), the provider's own parser/version
  where it differs from trellis-php's, and the trellis-owned declarative
  options in effect.
- **Observed coverage** — what the analysis actually observed, **asserted
  from the provider's own evidence, never inferred from exit status**.
- **Status** — **required** or **advisory**, declared by the audit's
  declarative policy.

The allowed states for a provider analysis are exactly five:

| state | meaning |
|---|---|
| `complete` | ran over its full intended scope, with observed coverage asserted |
| `incomplete` | ran but did not cover the full intended scope — what and where is recorded |
| `unavailable` | enabled but could not run — missing or malformed pinned tool, exhausted execution limits; located, with reason |
| `unsupported` | enabled but the capability is not supported for this scope/platform/inputs — including an undelivered adapter (phase 1) or a gated, explicitly deferred capability (§16.7); located, with reason |
| `unrequested` | not enabled for this run; no evidence exists |

Rules:

- **No invented metrics.** An absent execution is recorded as its state; it
  never materializes zero-valued metrics, "0 findings", or clean coverage.
- **No conflation with native states.** Provider states never roll into the
  native completeness rollup (§3.3): an `unsupported` or `unavailable`
  provider never makes the native score partial. A requested provider makes
  `evidence.completeness` `incomplete` while `score.partial` and the report
  `completeness` are unchanged.
- **Truthful success.** A successful run with empty or partial observed
  coverage is reported as exactly that.

### 16.3 Failure semantics and exit codes

The declarative requirement surface is `policy.requireEvidence` in
`trellis.yaml` (§6.5) — a list of supported provider ids, validated as pure
data at config-load time (native `trellis.*` ids, `provider.*` evidence ids
and command strings are rejected). `Policy::assessPolicy()`
(`src/Compare/Policy.php` + `PolicyEvidence.php`) fails the run closed on
every unmet requirement — unrequested, unavailable, unsupported or
incomplete. In phase 1, a required provider the report does not carry fails
with `requirement-evidence-unsupported` citing the phase-1 reason (upstream,
with delivered adapters, reads `requirement-analysis-unrequested`). Budgets
and `failOnNew` entries under the reserved `provider.` namespace evaluate
over that analysis's carried evidence and never fabricate zero values.

- A **requested provider failure is located evidence**: the report carries
  the provider id, state, reason, and — where known — the location.
- A **declarative requirement can trip policy**: the run exits **`2`** —
  the report is still emitted to stdout, reasons go to stderr. An
  advisory-only provider failure leaves the exit unchanged.
- **Operational error `1` is preserved** for invalid configuration and
  inability to run the audit (unknown provider id, malformed options,
  contradictory requirements). A *valid* request whose execution fails is
  evidence, not an abort.
- Policy failure and operational failure remain always distinguishable.

### 16.4 Execution, trust, and storage boundary

The boundary is upstream's and binds any phase-2 adapter:

- **Default: no scratch.** A native audit creates no scratch files and
  writes nothing — §8 is unchanged. In phase 1 this also holds for
  provider-requesting audits (verified by `tests/Audit/OfflineTest.php`).
- **Opt-in external execution may use isolated temporary storage owned by
  trellis-php** — a staged source view and working area — with owned
  cleanup when the run ends, and **never a write to the target workspace**.
  A cleanup failure is a visible, reported condition.
- **Declarative requests only.** No executable target configuration and no
  arbitrary command strings. The target's own tool configuration (a
  discovered `.jscpd.json`, `deptrac.yaml`, `phpstan.neon`, …) is never
  executed or trusted.
- **Trust boundary — supported installation.** The supported execution
  context is a local tool installation prepared by the operator (pinned,
  verified against recorded digests, discoverable offline). trellis-php
  never installs, updates, or downloads tools at audit time. This is a
  **controlled execution** statement, not a sandbox claim.
- **Never**: target scripts, target verification, models, network fetches,
  opportunistic downloads, or credentials.

Upstream's delivered staging layer, process runner and tool manifest /
resolver have no PHP peer yet (phase 2).

### 16.5 Scoring semantics

- **Provider observations are unscored.** The index and its contributions
  are computed exclusively from native metrics under the §7.1 constants.
- Provider findings live in their own **namespaced evidence area** (§6.6).
- **Absence never invalidates a native score.**
- **Backend promotion or extra weights require a separately versioned
  calibration** — an explicit scoring-version bump with its own corpus
  validation.
- Summing provider counts into any composite quality number is rejected.

### 16.6 Compatibility and versioning rules

- **Comparisons evaluate per basis**: the *scored basis* compares under the
  native analyzer/scoring/configuration rules, and provider presence,
  absence, or upgrade never changes the native index or fragments score
  history; the *evidence basis* compares provider evidence only across
  identical provider identity and identical input/config identity, with
  mismatches reported explicitly.
- **Input/config identity**: a changed option set or source scope is a
  different analysis — never presented as the same evidence continuing a
  trend.
- **Older artifacts remain valid**: reports without provider evidence load
  and compare; missing provider evidence reads as `unrequested`, never as a
  regression or an `unavailable` failure.
- **Schema evolution**: provider evidence is an additive, versioned report
  change; older schemas stay loadable per §9.

### 16.7 Sonar decision gate

SonarPHP evidence is **contingent on an affirmative, documented
distribution and metric-interface decision**, as upstream's SonarJS
evidence is (upstream `trellis-db3e`). Until a decision clears a route,
`sonarphp` is **explicitly deferred**: the id is known, so a request is
valid configuration, but it resolves to `unsupported` with the deferral
reason recorded. The deferral is visible and policy-testable — a
declarative requirement on it fails closed (§16.3) — and no nonexistent
analysis is ever reported as `complete`.

> **Decision recorded: DEFERRED.** The decision record is
> [`docs/parity/contract.md`](docs/parity/contract.md) §6: no SonarPHP
> distribution route, licence review or metric interface (cognitive
> complexity, selected bug rules) is established for trellis-php, and phase
> 1 delivers no adapter. The typed capability carrier is
> `src/Providers/Capabilities.php`; the clearance prerequisite keeps
> upstream's id `trellis-7f5d`. Upstream's SonarJS control sets are not
> carried over; a cleared SonarPHP route defines its own.
