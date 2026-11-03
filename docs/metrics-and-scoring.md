# Metrics and scoring

[Back to the README](../README.md)

## What the index measures

The headline number is a **weighted composite, not a percentage of bad
code** — 40 does not mean "40% of the code is bad." Every renderer shows the
direction and scoring version alongside it. Infrastructure cannot offset it:
safeguards, CI wiring, hooks, and test volume contribute nothing, and test
code is measured separately from production code.

### Metric catalog (SPEC §5)

| dimension | metrics |
| --- | --- |
| **Complexity** | per-function cyclomatic complexity (`complexity.cc.{p50,p90,max}.{production,test}`), max nesting depth, function counts, SLOC — with ranked `complexity.hotspot` findings. Functions are named functions, methods with a body, closures, arrow functions and property hooks. |
| **Structural erosion** | function mass = `CC × √SLOC` (`erosion.mass.*`), share of mass in functions with CC > 10 (`erosion.eroded-share.*`) and their count (`erosion.eroded-count.*`) |
| **Duplication** | normalized-token clone groups over PHP lexer tokens (type-1 and identifier/literal-renamed type-2, ≥ 100 tokens and ≥ 3 lines), unique affected lines (`duplication.duplicated-lines.*`), density (`duplication.density.*`), group counts (`duplication.groups.*`) — under a declared token/match-work budget that fails `incomplete`, never silently clean |
| **Dependency cycles** | complete cyclic module groups over a graph of resolved class, function and constant references and literal includes (`import-cycle.{groups,modules,density}`); runtime and type-only edges scored separately; unresolved-reference coverage rides along (`graph.edges.*`) |
| **Safeguards** (non-scoring) | configuration evidence for Git hooks, agent hooks, lint/static-analysis/test scripts, quality budgets, CI pipelines (GitHub Actions, GitLab CI, CircleCI, Travis CI, Semaphore, Jenkins) and architecture, dependency, security, code-quality and performance checks (fourteen ids), at four evidence levels: `absent` / `configured` / `structurally-wired` / `unknown`. Passing execution is never inferred. |

The metric ids keep upstream's names (`import-cycle.*`,
`graph.unresolved-import`) so reports stay contract-compatible, although
PHP has no import statements.

Only `production` and `test` source sets are scored, separately;
`generated`, `vendored`, `declaration-only` and excluded scopes are reported
as coverage, not counted as clean. The index scores the **production** set
only.

### PHP measurement rules

- **CC** counts `if`, `elseif`, `for`, `foreach`, `while`, `do`, each
  non-default `case`, each condition of a non-default `match` arm, `catch`,
  `?:`, `&&`, `||`, `and`, `or`, `??`, `??=` and nullsafe `?->`. Nested
  closures and functions are measured on their own.
- **Nesting** is added by `if`, loops, `switch`, `match` and `try`.
- **SLOC** counts physical lines covered by a code token; comments, blank
  lines, `<?php` / `?>` tags and inline HTML are not code.
- **Duplication tokens** come from PHP's own lexer: identifiers and
  variables map to one placeholder, literals to another; `true`, `false`
  and `null` stay distinct.
- **Dependency edges** are runtime when the reference loads code (`new`,
  static access, `extends`, `implements`, trait `use`, namespaced function
  calls, literal includes) and type-only otherwise (type declarations,
  `instanceof`, `catch` types, `::class`, attributes).

The full tables are in the [parity document](ts-php-parity.md#php-semantics-decisions)
and [`docs/porting/conventions.md`](porting/conventions.md) §6.

### The provisional formula (SPEC §7)

Scoring is a pure function of raw metrics — no configuration input, so policy
budgets can never move weights. Each dimension blends a density term with an
absolute-count term (50/50). Clean additions cannot dilute count contributions;
unsaturated density contributions can decrease:

| dimension | weight | density saturation · count log scale |
| --- | --- | --- |
| complexity-erosion | 0.50 | eroded share 0.25 · scale 20 |
| duplication | 0.30 | density 0.15 · scale 15 |
| import-cycle | 0.20 | density 0.10 · scale 5 |

Counts use `b = ln(1 + count / scale)` and `100 × b / (1 + b)`, with no
finite saturation. The constants are upstream's `0.2.0-provisional` set,
unchanged; see [calibration evidence](count-calibration.md).

Every reported point traces to the raw metric ids and thresholds that
produced it. A required dimension that could not be fully analyzed scores at
full weight and flags the headline `partial` — an apparently complete score
is never published from partial analysis.

## Known limitations

- **PHP only.** Other languages, Blade templates, `.phtml`, `.inc`, `.phpt`
  and Twig are never analyzed; they surface as explicit `unsupported`
  coverage (a repo that is 60% TypeScript shows 60% unsupported — not a
  clean bill).
- **Type-3 near clones are out of scope.** A divergence splits a clone into
  its maximal exact-normalized runs, each reported independently if above
  the 100-token minimum.
- **Long periodic token runs** (large literal tables, generated class maps
  committed as source) can exhaust the duplication work budget; that source
  set's duplication is then `incomplete` with the reason, never a silent
  zero.
- **Configuration inspection, not execution.** trellis-php never runs the
  target's tests, builds, linters, hooks or Composer scripts and never
  claims they pass; a `structurally-wired` safeguard means "verifiably
  connected to an enforcement point," nothing more. Unsupported shell
  constructs stay `unknown`, never guessed.
- **Static references only.** `vendor/` is never read, so references to
  installed packages are recorded as external by name. `class_alias()`,
  class names in strings and container lookups produce no edge. A class
  declared in several files is unresolved unless Composer's autoload
  mapping decides, and unresolved local references roll cycle metrics up
  `incomplete`. Plain relative includes resolve against the including file's
  directory; `include_path` is not modelled.
- **Parsing follows the host PHP version.** The PHP minor version is part
  of every native analysis identity, so runs under different PHP versions
  are different measurements.
- **Provisional calibration.** The weights and curves are upstream's. The
  PHP corpus confirms the paired-refactor directions, but the constants
  have not been recalibrated on PHP repositories. See the
  [release acceptance record](release-acceptance.md) for tested scope.
- **Explicitly not in this product:** unused-code analysis, architecture
  rules beyond cycle detection, any AI feature, a web UI, hosted/scheduled
  services, automatic remediation (SPEC §2, §15).
