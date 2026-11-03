# TypeScript ⇄ PHP parity

[Back to the README](../README.md)

trellis-php is a PHP port of TypeScript trellis (upstream
[`jayminwest/trellis`](https://github.com/jayminwest/trellis) @ `5dc9442`,
version 0.3.0; synced with upstream `main` through `9647202`, see
[Upstream sync](#upstream-sync)). It audits **PHP** codebases with the
same contract as upstream: the same versioned report, the same 0–100
sloppiness index (lower is better), the same exit codes (0 / 2 policy / 1
operational) and the same CLI commands.

This document is the map between the two implementations. It records what
was ported, the PHP rules that replace TypeScript-specific rules, what has no
PHP counterpart, and what is left for later. Each package keeps a detailed
parity fragment under [`docs/parity/`](parity/). This page summarizes them
and links to them; the fragments are authoritative for file maps, exact
messages and test lists.

## How to read this document

- **Status vocabulary** (capability matrix and package index):
  - **same**: the PHP code reproduces upstream behaviour, normally checked
    against upstream output (byte-identical goldens, a cross-check harness,
    or ported tests with unchanged expectations).
  - **adapted**: the same capability under PHP language or ecosystem rules.
    The contract shape is unchanged; the measured inputs are PHP's.
  - **no direct peer**: an upstream element with no PHP meaning. It is
    dropped or replaced, with the reason recorded.
  - **deferred**: in scope for trellis-php but not delivered yet. Phase 2
    or a later wave.
- **Binding rules.** [`docs/porting/conventions.md`](porting/conventions.md)
  holds the porting rules every contributor follows. §6 of that file is the
  source of the PHP semantics summarized below.
- **Design record.** [`SPEC.md`](../SPEC.md) is the design record rewritten
  for PHP, with upstream's section numbering kept.

## Upstream sync

The port was made at upstream `5dc9442` (0.3.0). Each later sync with
upstream `main` is recorded here. The package fragments under
[`docs/parity/`](parity/), the corpus README and the report goldens keep
naming `5dc9442`, because that is where their package was ported or their
output generated. A sync that changes none of their upstream files leaves
them as they are.

| synced | upstream `main` | upstream product change | trellis-php change |
|---|---|---|---|
| 2026-11-26 | `5dc9442` → `9647202` (2026-11-06) | none. The one commit deletes upstream's own root `.github/dependabot.yml`. Upstream still bundles `src/standards/canonical/.github/dependabot.yml.canon`, and `SPEC.md`, `src/`, `corpus/` and `scripts/` are unchanged | the pin statements name `9647202`. trellis-php keeps its root `.github/dependabot.yml`, the canonical copy that drift checks, as a deliberate divergence ([tooling §1](parity/tooling.md)) |

**Assessed, not ported (2026-11-26).** The upstream branch
`claude/admiring-noether-xedvim` holds 11 commits of 2026-09-25 that never
reached `main`; its pull request
([jayminwest/trellis#64](https://github.com/jayminwest/trellis/pull/64)) was
closed unmerged on 2026-11-06. trellis-php follows upstream `main` only, so
none of it is ported. The assessment is kept here so a later sync need not
repeat it:

| upstream item (branch) | relevance to trellis-php |
|---|---|
| graph policy `1.1.0`: a non-literal `import(expr)` is opaque. It keeps its unresolved edge, finding and a `nonLiteralDynamic` count, but no longer makes the graph and the cycle metrics `incomplete` (trellis-42ad) | applies. A non-literal `include`/`require` is a `non-literal-include` unresolved edge and makes the graph and every cycle metric `incomplete`, so the import-cycle dimension scores at full weight (graph policy `2.0.0`). Porting it would bump the policy and move scores |
| workspace `exports` fallback arrays, nested and custom conditions, absent `dist/` entries mapped back to source (trellis-a98b) | no direct peer: PHP edges resolve through Composer autoload prefixes, and there is no build output to map back |
| JSDoc comments and empty syntax-list leaves dropped from duplication tokens (trellis-57aa) | already the case: the PHP token stream skips `T_COMMENT` and `T_DOC_COMMENT` ([duplication](parity/duplication.md)) |
| coverage and file-size budgets wired through one hop, when a CI-reachable script runs a check file whose text names the budget (trellis-b412) | applies. It is a new credit path, so it would need the false-wired review the safeguard inspection goes through |
| one `parseYaml` helper over js-yaml 5 (trellis-06cd) | no direct peer: trellis-php reads YAML with symfony/yaml |
| `scripts/profile-audit.ts` and `docs/large-workspace-memory.md` (trellis-92b4) | applies as developer tooling only |
| validation study kit, `src/research/validation-study.ts` (trellis-f999, trellis-ba11) | applies as research only; its tasks are TypeScript code |
| TypeScript 7 decision, npm `bin` normalization and publish credentials (trellis-ea21, trellis-689e) | no direct peer |

## Capability matrix

| upstream capability (module) | PHP peer | status | notes |
|---|---|---|---|
| Versioned zod contracts (`src/contract/`) | `Trellis\Contract`, in-house zod-like validator `Trellis\Contract\Schema` | adapted | zod 4.4.3 messages, abort rule and key order reproduced; schema versions unchanged ([contract](parity/contract.md)) |
| `trellis.yaml` loading (`src/config/`) | `Trellis\Config\Load` | same | `symfony/yaml`; messages kept, causes are PHP's ([contract](parity/contract.md)) |
| Source discovery and classification (`src/discovery/`) | `Trellis\Discovery` | adapted | PHP source sets, Composer manifests, `vendor/` ignored ([discovery-syntax](parity/discovery-syntax.md)) |
| Shared parse layer (`src/syntax/`, TypeScript compiler API) | `Trellis\Syntax` (nikic/php-parser 5) | adapted | one parse per file per audit, collecting error handler ([discovery-syntax](parity/discovery-syntax.md)) |
| Function inventory and scoped hotspot identity | `Trellis\Syntax\Functions`, `Identity` | adapted | identity vocabulary and schema unchanged; PHP forms mapped ([hotspot identity](hotspot-identity.md)) |
| SLOC line classification | `Trellis\Syntax\Sloc` | adapted | token-based line rules |
| Cyclomatic complexity and nesting (`src/metrics/complexity.ts`) | `Trellis\Metrics\Complexity` | adapted | PHP decision and nesting table ([metrics-core](parity/metrics-core.md)) |
| Structural erosion, complexity analyzer, hotspots | `Trellis\Metrics\Erosion`, `Analyze` | same | `Math.round` reproduced, metric ids and key order unchanged |
| Native duplication engine (SA-IS, Kasai LCP, bounded work) | `Trellis\Metrics\Duplication*` | adapted | PHP lexer tokens; thresholds, grouping and limits unchanged ([duplication](parity/duplication.md)) |
| Clone line-overlap facts | `Trellis\Metrics\LineOverlap` | same | `facts.lineOverlap` v1 |
| Dependency graph (TypeScript module resolution) | `Trellis\Metrics\Graph*`, `AnalyzeGraph` | adapted | edges from resolved symbol references and literal includes; Composer autoload; graph policy `2.0.0` ([graph-cycles](parity/graph-cycles.md)) |
| Import cycles (Tarjan SCC, cycle policy) | `Trellis\Metrics\Cycles`, `AnalyzeCycles` | same | exact port, cycle policy `1.0.0` |
| Safeguard inspection (`src/safeguards/`) | `Trellis\Safeguards` | adapted | `composer.json` scripts, PHP tools, CaptainHook / GrumPHP / composer-git-hooks, Infection ([safeguards](parity/safeguards.md)) |
| Scoring formula (`src/scoring/`) | `Trellis\Scoring` | same | cross-checked against upstream on 700 random fixtures ([standards-guides-scoring](parity/standards-guides-scoring.md)) |
| Native analyzer registry and provenance (`src/analysis/`) | `Trellis\Analysis` | adapted | parser identity `trellis.php-parser` plus a `php-version` option ([audit](parity/audit.md)) |
| Audit core and run service (`src/audit/`) | `Trellis\Audit` | same | synchronous, no cancellation signal ([audit](parity/audit.md)) |
| Report renderers (`src/report/`) | `Trellis\Report` | same | byte-identical to upstream on 81 golden renderings ([report](parity/report.md)) |
| Artifact comparison and declarative policy (`src/compare/`) | `Trellis\Compare` | same | `strcmp` ordering; PHP provider ids ([compare-store-history](parity/compare-store-history.md)) |
| SQLite history (`src/store/`, `bun:sqlite`) | `Trellis\Store` (PDO SQLite) | adapted | same SQL and migration; `~/.trellis-php/trellis.db`; `ext-pdo_sqlite` optional |
| History dashboard (`src/history/`) | `Trellis\History` | same | golden files byte-identical to upstream snapshots |
| Fleet orchestration (`src/fleet/`) | `Trellis\Fleet` | same | `targets.yaml` via symfony/yaml; fleet render goldens byte-identical to upstream ([cli-client-fleet](parity/cli-client-fleet.md)) |
| CLI (`src/cli/`, commander) | `Trellis\Cli` (symfony/console), `bin/trellis` | adapted | same commands, flags, output variants and exit codes; usage-error wording is symfony's ([cli-client-fleet](parity/cli-client-fleet.md)) |
| SDK (`src/client/`) | `Trellis\Client\Client` | adapted | static methods over the same core services; plain-array results ([cli-client-fleet](parity/cli-client-fleet.md)) |
| Canonical-config drift and manifest (`src/standards/`) | `Trellis\Standards` | adapted | matchers and report format unchanged; canonical set replaced by a PHP set ([standards-guides-scoring](parity/standards-guides-scoring.md)) |
| Brand check | `Trellis\Standards\Brand` | adapted | Composer `bin`, Packagist badges, symfony/console command forms ([brand standard](brand-standard.md)) |
| Bundled guides (`src/guides/`) | `Trellis\Guides` | adapted | same five-step cleanup guide, text adapted to PHP |
| Provider capability table (`src/providers/capabilities.ts`) | `Trellis\Providers\Capabilities` | adapted | PHP provider ids; every request resolves `unsupported` in phase 1 |
| Provider execution: staging, process runner, tool manifest/resolver, jscpd / dependency-cruiser / Knip adapters (`src/providers/**`) | none | deferred | phase 2 ([quality evidence](quality-evidence.md)) |
| SonarJS gate (`docs/sonarjs-decision.md`) | `sonarphp` gate | adapted | deferred; decision record in [contract §6](parity/contract.md) |
| Research spikes (`src/research/`, `scripts/spike-*.ts`) | none | no direct peer | upstream research, no product surface |
| Fixed corpus (`corpus/`) | `corpus/` | adapted | one PHP peer per fixture, same ids and controlled changes ([corpus](parity/corpus.md)) |
| Corpus harness (`scripts/validate-corpus.ts`, `corpus-report.ts`) | `scripts/validate-corpus.php`, `scripts/corpus-report.php` | adapted | peak memory from `memory_get_peak_usage(true)` ([corpus validation](corpus-validation.md)) |
| Quality-gate scripts and ratchets (`scripts/`) | `scripts/*.php`, Composer scripts | adapted | same gate names and budgets model ([tooling](parity/tooling.md)) |
| Package smoke test (`scripts/smoke-package.ts`) | none | deferred | peer would be `composer archive` plus a run of `bin/trellis` |
| Provider tool smoke and acceptance (`smoke-provider-tools.ts`, `provider-acceptance.ts`) | none | deferred | phase 2 |
| npm publish workflow | `.github/workflows/publish.yml` (Git tag → Packagist) | adapted | version source `src/Version.php` ([RUNBOOK](../RUNBOOK.md)) |
| os-eco session tooling (`.seeds/`, `.mulch/`, `.warren/`, canopy) | none | no direct peer | excluded by the project owner |

## Technology mapping

| upstream (TypeScript) | trellis-php |
|---|---|
| Bun runtime, `bun run` | plain `php` CLI (≥ 8.3), Composer scripts |
| TypeScript compiler API (AST, scanner) | `nikic/php-parser` ^5 (AST, `NameResolver`, token list from `getTokens()`) |
| zod | `Trellis\Contract\Schema` (in-house; zod 4.4.3 messages and semantics) |
| commander | `symfony/console` |
| js-yaml / yaml | `symfony/yaml` |
| `bun:sqlite` | PDO SQLite (`ext-pdo_sqlite`, optional, history only) |
| `bun test` | Pest 4 (`vendor/bin/pest`) |
| `node:fs`, `node:path` | native PHP filesystem functions, `Trellis\Support\Path` |
| `JSON.stringify(x, null, 2)` | `Trellis\Support\Json::pretty()` |
| `Math.round`, `toFixed`, `String(number)` | `Trellis\Support\Num::roundHalfUp()`, `toFixed()`, `jsString()` |
| async/await | synchronous PHP |
| Biome (lint + format) | PHP-CS-Fixer (PER-CS + risky rules), `composer lint` |
| `tsc --noEmit` | PHPStan 2 (repo level 8, canonical level 9), `composer analyse` |
| `knip --dependencies` | `icanhazstring/composer-unused`, `composer check:deps` |
| `bunx jscpd` gate | native duplication self-audit against a `trellis.yaml` budget, `composer check:dups` |
| lcov + JUnit reporters | Clover + JUnit (`composer test:ci`) |
| `package.json` scripts | `composer.json` scripts |
| `prepare` (`git config core.hooksPath`) | `composer hooks:install` (run by `post-install-cmd` / `post-update-cmd`) |
| `oven-sh/setup-bun` in CI | `shivammathur/setup-php` (PHP 8.3, `pdo_sqlite`, `pcov` for the gate; a `compat` job runs PHPStan and the suite on PHP 8.4, 8.5 and on macOS) |
| `bun link` / npm install | `composer require --dev marcinwolnyeu/trellis-php` / `php bin/trellis` from a checkout |
| npm registry publish | Git tag `vX.Y.Z`; Packagist reads the tags |
| `package.json` `version` + `src/index.ts` `VERSION` | `src/Version.php` `Trellis\Version::VERSION` only |
| `~/.trellis/trellis.db` | `~/.trellis-php/trellis.db` (`TRELLIS_DB` override unchanged) |

## PHP semantics decisions

These are the rules that replace TypeScript-specific ones. Conventions §6
states them; the fragments record how they were implemented and tested.

### Source sets

Analyzed source is every `*.php` file except `*.blade.php`. Unsupported
surface (reported as coverage, never analyzed) is upstream's non-language
list without `.php`, plus `.ts .tsx .mts .cts .blade.php .phtml .inc .phpt
.twig`. Classification precedence is upstream's, first match wins:

| precedence | set | PHP rule |
|---|---|---|
| 0 | excluded | `source.exclude` in `trellis.yaml` |
| 1 | override | `source.classify` patterns |
| 2 | `vendored` | an ancestor directory named `third_party` |
| — | ignored, never read | every `vendor/` directory and each manifest's `config.vendor-dir` (reason `dependency-dir`, the `node_modules` peer), `.git`, other dot directories |
| — | excluded (`build-output`), counted, never parsed | upstream's build dirs (`dist`, `build`, `out`, `coverage`) plus PHP framework runtime output under a package root: `var/**` (Symfony cache, logs, tool caches such as `var/phpstan`), `storage/framework/**`, `bootstrap/cache/**` |
| 3 | `generated` | ancestor `generated` / `__generated__`, or a `.gen.` / `.generated.` basename marker |
| 4 | `declaration-only` | `*.stub.php`, `_ide_helper*.php`, `.phpstorm.meta.php` (file or directory), any `stubs/` directory |
| 5 | `test` | `*Test.php`, `*TestCase.php`, `.test.` / `.spec.` markers, an ancestor `test` / `tests` / `Tests` / `__tests__` |
| 6 | `production` | everything else |

`composer.json` replaces `package.json`. A nested `composer.json` is a nested
package; the workspace declaration peer is the root manifest's `repositories`
entries of `type: path`. Details: [discovery-syntax §2](parity/discovery-syntax.md).

### Parsing, inventory and identity

- `ParserFactory::createForHostVersion()` with
  `ErrorHandler\Collecting`: a broken file is located and marked
  incomplete, never fatal. Parse diagnostics have code `parse-error`.
- Inventory entries: named functions, methods with a body, closures, arrow
  functions, PHP 8.4 property hooks with a body, and methods of anonymous
  classes. Abstract and interface methods are the peer of bodiless overload
  signatures and are not entries.
- Native analysis identities record `parser: {engine: "trellis.php-parser",
  version: <nikic/php-parser version>}` and add the option
  `"php-version": "<host major.minor>"`. Parsing depends on the host PHP
  version, so a run under another PHP minor version is a different
  measurement for history and comparison ([audit §2](parity/audit.md)).
- Hotspot identity keeps upstream's vocabulary and schema (identity version
  `1.0.0`). The PHP form table is in [hotspot-identity.md](hotspot-identity.md).

### Complexity, nesting and lines

`CC = 1 + decisions` over the function's own subtree. Nested function-likes
are attributed to themselves.

| counts +1 each | not counted |
|---|---|
| `if`, `elseif`, `else if` (the inner `if`), `for`, `foreach`, `while`, `do`, non-default `case`, each condition of a non-default `match` arm, `catch` (a multi-type catch is one clause), `?:` and short `?:`, `&&`, `\|\|`, `and`, `or`, `??`, `??=`, nullsafe `?->` (call and fetch) | `else`, `default`, `xor`, `finally`, `break` / `continue`, `throw`, `goto`, `!`, nullable types |

Nesting levels are added by `if`, loops, `switch`, `match` and `try`. An
`elseif` stays at its `if`'s level; `else if` nests. `case`, `catch`,
`finally` and plain blocks add none.

A physical line is `code` when any token other than whitespace, comments,
`<?php` / `?>` tags or inline HTML covers it (heredocs and multi-line strings
mark every spanned line). It is `commentOnly` when only comments cover it,
otherwise `blank`. A line holding only `<?php` is not code.
Details: [metrics-core §2](parity/metrics-core.md).

### Duplication token normalization

The token stream is the shared parse's token list in order. Thresholds (100
normalized tokens and 3 lines), grouping, overlap-union line accounting,
per-source-set separation and every limit are upstream's.

| PHP tokens | stream kind |
|---|---|
| whitespace, comments, doc comments, open/close tags, inline HTML, `T_BAD_CHARACTER` | skipped |
| `T_STRING` (except `true`/`false`/`null`), `T_VARIABLE`, qualified / fully qualified / relative names | one identifier placeholder |
| `T_LNUMBER`, `T_DNUMBER`, `T_CONSTANT_ENCAPSED_STRING`, `T_ENCAPSED_AND_WHITESPACE`, `T_NUM_STRING` | one literal placeholder |
| `true`, `false`, `null` (any case) | three distinct kinds (peer of the TS keyword kinds) |
| every other token | its token id (single characters: the character) |

Details: [duplication §2](parity/duplication.md).

### Dependency graph edges

PHP has no import statements. A module is one analyzed PHP file. Edges come
from symbol references resolved by `NameResolver`, plus `include` /
`require` with a literal path (the peer of literal dynamic imports).

- **Runtime edges** are references that load code: `new`, static calls,
  properties and constants, `extends`, `implements`, trait `use`, namespaced
  function calls and constant fetches, literal includes.
- **Type-only edges** are every other reference: parameter, return and
  property types, `instanceof`, `catch` types, `::class`, attributes.
- One edge per ordered file pair: runtime when any reference is runtime.
  A `use` import alone is not an edge. References inside the same file are
  not edges.
- Resolution uses a global symbol table built from the inventory. A miss
  under a PSR-4/PSR-0 prefix of the governing `composer.json` (`autoload` +
  `autoload-dev`) is an **unresolved local** edge. Any other miss is
  **external**, recorded by name and never resolved into. `vendor/` is
  never read. A symbol declared in several files is unresolved
  (`ambiguous-symbol`) unless Composer's own mapping picks one file.
- Unqualified global functions and constants that are declared nowhere
  locally are ignored (PHP's global fallback).
- The graph policy is `2.0.0` (upstream `1.0.0`) because the edge source
  changed. The cycle policy stays `1.0.0`.

Metric ids and finding kinds (`import-cycle`, `graph.unresolved-import`) keep
upstream's names for contract parity. Details: [graph-cycles §2](parity/graph-cycles.md).

### Safeguards ecosystem mapping

| upstream | trellis-php |
|---|---|
| `package.json` scripts | `composer.json` scripts (strings or arrays of commands) |
| `bun\|npm\|pnpm\|yarn run <name>` | `@name`, `composer <name>`, `composer run[-script] <name>` (Composer built-ins never name a script) |
| lint: biome, eslint, oxlint | php-cs-fixer, phpcs, phpcbf, pint, ecs, `mago lint\|format\|fmt\|fix`, parallel-lint, phpmd, phpmnd, jsonlint, editorconfig-checker, phpcheckstyle, `php -l` |
| typecheck: `tsc --noEmit` | `phpstan analyse` (or bare `phpstan`, its default command), `mago analyze`, psalm, phan, exakat, `artisan code:analyse` |
| test: bun test, vitest, jest, mocha, `node --test` | pest, phpunit, paratest, `codecept run`, behat, kahlan, tester, `phpspec run`, infection, `artisan test`, `php run-tests.php` |
| GitHub Actions workflows | the same, plus GitLab CI, CircleCI, Travis CI, Semaphore and a Declarative Jenkinsfile in one command model |
| (no peer) | `ci-pipeline`, `architecture-check`, `dependency-check`, `security-check`, `code-quality-check`, `performance-check` (tool catalog, [awesome-php coverage](parity/safeguards.md#6-awesome-php-coverage)) |
| runner `bun\|node <file>.ts` | `php <file>.php`, Composer PHP callbacks (`Class::method`) |
| husky, lefthook, pre-commit, `core.hooksPath` | the same, plus CaptainHook, GrumPHP and composer-git-hooks; husky install wiring via Composer install events |
| vitest/jest coverage thresholds | Infection `minMsi` / `minCoveredMsi`, inline `pest --coverage --min=N` |

Evidence levels and "passing execution is never inferred" are unchanged.
The panel keeps upstream's eight ids in order and appends six PHP ids
(fourteen in total). Tools must appear at the command position (not as an argument, comment or quoted
text), so package and
config names (`phpunit/phpunit`, `phpunit.xml`) never count as checks.
Details: [safeguards §2](parity/safeguards.md).

### Standards canon

The drift matchers, manifest schema and report format are upstream's. The
bundled canonical set is replaced by a PHP set that restarted at manifest
version `1.0.0` and is now at `1.0.1`:

| canonical file | upstream peer | matcher |
|---|---|---|
| `.php-cs-fixer.dist.php` | `biome.json` | text (never evaluated) |
| `phpstan.neon.dist` | `tsconfig.base.json` | text |
| `phpunit.xml.dist` | `bunfig.toml` | text |
| `.jscpd.json` | `.jscpd.json` | json-subset |
| `.github/workflows/ci.yml` | same | text |
| `.github/dependabot.yml` | same | yaml-subset |
| `AGENTS.md` | same | template |
| `scripts/hooks/pre-commit` | same | exact |

Target files are data: nothing in a target is included, evaluated or
autoloaded. Details: [standards-guides-scoring §2–§3](parity/standards-guides-scoring.md).

### Brand rules

| rule | trellis-php |
|---|---|
| `bin-pair` | `composer.json` `bin` basenames; the long name drops the vendor and trailing `-cli` / `-php` |
| `description` | `composer.json` `description`, one line, no emoji |
| `readme-badges` | Packagist version, CI workflow and license badges |
| `commands` | `#[AsCommand]`, `setName()`, `new Command('…')`, `$defaultName` in `src/**/*.php` |

See [brand-standard.md](brand-standard.md).

### Provider ids

| upstream id | trellis-php id | phase-1 state |
|---|---|---|
| `jscpd` | `jscpd` (jscpd supports PHP) | adapter pending; requests resolve `unsupported` |
| `dependency-cruiser` | `deptrac` (takes the same declarative architecture rules) | adapter pending; `unsupported` |
| `knip` | `dead-code-detector` (shipmonk/dead-code-detector; takes the same reachability context) | adapter pending; `unsupported` |
| `sonarjs` | `sonarphp` (gated) | deferred; `unsupported` with the recorded decision |

Upstream ids are unknown keys in trellis-php (operational error). Every phase-1
reason is "adapter not delivered in trellis-php phase 1". See
[quality-evidence.md](quality-evidence.md).

## No direct peer

Each entry links to the fragment that records the handling.

- **TypeScript script variants** (`ScriptVariant`, TSX, `scriptKind`):
  dropped; PHP has one grammar per host version. ([discovery-syntax](parity/discovery-syntax.md))
- **`object` identity scope, `#private` names, class static blocks**: no PHP
  producer. ([discovery-syntax](parity/discovery-syntax.md))
- **TypeScript-only complexity decisions** (`for-in`/`for-of` split, `&&=`,
  `||=`, `?.[`, optional call `g?.()`, non-null `!`): no PHP syntax. The
  nullsafe method call `?->` is the closest peer. ([metrics-core](parity/metrics-core.md))
- **TypeScript AST leaf walk and template-literal re-scan** in duplication:
  replaced by PHP's own lexer token list, which is exact.
  ([duplication](parity/duplication.md))
- **Module-resolution machinery**: re-exports, `import x = require()`,
  type-position `import()` types, tsconfig `paths` / `baseUrl` / `extends` /
  `moduleResolution`, extension substitution, `/index` barrels, package
  `exports` maps. PHP references classes by name; Composer PSR-4/PSR-0
  prefixes replace these rules. `class_alias()`, string class names and
  container lookups are runtime-only and never edges.
  ([graph-cycles](parity/graph-cycles.md))
- **Unused zod features and `z.infer` types**: not implemented; contract
  values are plain arrays documented with PHPStan shapes. ([contract](parity/contract.md))
- **SonarJS control sets** (`SONARJS_METRIC_CONTROLS`,
  `SONARJS_BUG_RULE_CONTROLS`): they name SonarJS/ESLint rules. A cleared
  SonarPHP route must define its own. ([contract](parity/contract.md))
- **Executable coverage configs** (`vitest.config.*`, `jest.config.*`): PHP
  has no executable coverage-threshold config. ([safeguards](parity/safeguards.md))
- **Cancellation (`AbortSignal`), staging, owned scratch, pinned-tool
  resolution**: dropped for phase 1. PHP runs synchronously and no provider
  process exists. ([audit](parity/audit.md))
- **`bun:sqlite` statements**: replaced by PDO. ([compare-store-history](parity/compare-store-history.md))
- **Biome complexity-override rows** in the quality-metrics report: no
  PHP-CS-Fixer equivalent. ([tooling](parity/tooling.md))
- **Research spikes** (`src/research/`, `scripts/spike-maintainability.ts`,
  `scripts/spike-slop.ts`): upstream research with no product surface.
  ([tooling](parity/tooling.md))
- **TypeScript canonical files** (`biome.json`, `tsconfig.base.json`,
  `knip.json`, `bunfig.toml`): replaced by the PHP canon. knip's peer is a
  PHPStan extension configured in a repository's own `phpstan.neon`, so it
  has no canonical file. ([standards-guides-scoring](parity/standards-guides-scoring.md))
- **os-eco session tooling** (`.seeds/`, `.mulch/`, `.warren/`, canopy, the
  `.seeds/config.yaml` canonical file, the `mx-XXXX` tracker prefix): excluded
  by the project owner. No `sd` / `ml` / `cn` step exists anywhere in
  trellis-php. ([tooling](parity/tooling.md))
- **`.env.example`**: upstream lists model-provider keys for an
  investigation layer the deterministic product does not have. trellis-php
  reads only `TRELLIS_DB` and the CLI's `TRELLIS_MEMORY_LIMIT`, both
  documented in [cli-reference.md](cli-reference.md).
- **`version` in fixture manifests**: Composer discourages a `version` field
  in root packages; it has no metric effect. ([corpus](parity/corpus.md))
- **`CODEOWNERS`**: not created; the owner decides. ([tooling](parity/tooling.md))
- **Upstream documents not ported**, because they describe TypeScript-only
  providers, spikes or acceptance runs:
  - `docs/provider-tools.md` (pinned jscpd / dependency-cruiser / Knip
    manifest and resolver);
  - `docs/provider-acceptance.md` and `docs/provider-acceptance-macos.json`;
  - `docs/jscpd-conformance.md`;
  - `docs/sonarjs-decision.md` (the `sonarphp` record lives in
    [contract §6](parity/contract.md));
  - `docs/scoped-identity-duplication-acceptance.md`;
  - everything under `docs/research/` (provider spike, native-duplication
    contract and acceptance, maintainability and slop spikes).

  The native-duplication contract under `docs/research/native-duplication/`
  is still the design authority for the engine; trellis-php implements it
  unchanged except for the PHP token stream and work-accounting notes in
  [duplication](parity/duplication.md).

## Behavioural differences

Places where trellis-php measures or reports differently from upstream,
with the reason.

1. **Analyzed language.** PHP instead of TypeScript; `.ts`/`.tsx` files are
   now unsupported coverage. This is the purpose of the port.
   ([discovery-syntax](parity/discovery-syntax.md))
2. **Installed dependencies are never read.** `vendor/` and
   `config.vendor-dir` are ignored like `node_modules`, so a fresh checkout
   and an installed one audit identically. The reason string stays
   upstream's `dependency-dir`. ([discovery-syntax](parity/discovery-syntax.md))
3. **Graph edge source.** Edges come from resolved symbol references and
   literal includes, aggregated to one edge per file pair. Edge kinds are
   `class`, `function`, `const` and `include`; `graph.edges.local.detail` is
   `{typeOnly, includes, outOfScope}`. Graph policy version `2.0.0` records
   the change. ([graph-cycles](parity/graph-cycles.md))
4. **Includes into `vendor/` are external**, not unresolved. Upstream counts
   a `node_modules` alias as unresolved. ([graph-cycles](parity/graph-cycles.md))
5. **Ambiguous symbols are unresolved** (`ambiguous-symbol`) unless the
   Composer autoload mapping decides. PHP allows the same class name in
   several files; a guess would invent an edge. This is why `corpus/**` must
   be excluded from the self-audit. ([graph-cycles](parity/graph-cycles.md))
6. **Complexity decisions** follow PHP syntax: `elseif`, `match` arm
   conditions, `and`/`or`, short ternary and nullsafe operators count;
   `match` nests like `switch`. ([metrics-core](parity/metrics-core.md))
7. **Line classification is token-based.** A line holding only `<?php` is
   not code, so SLOC differs from a naive count. ([metrics-core](parity/metrics-core.md))
8. **Duplication line ends** use the line of a token's last byte, because
   PHP heredoc tokens end in a newline. ([duplication](parity/duplication.md))
9. **Duplication work accounting** charges O(n) passes in blocks of up to
   1,024 units and counts lexer tokens instead of AST stack operations.
   Completed totals equal per-operation charging, but absolute work totals
   are not comparable with upstream's. With `maxTokens: 1, maxMatchWork: 1`
   the token ceiling trips first. ([duplication](parity/duplication.md), [audit](parity/audit.md))
10. **PHP version in the analysis identity.** Runs parsed under different
    PHP minor versions are different measurements; history never pairs
    them. ([audit](parity/audit.md))
11. **Provider ids and phase 1.** A requested provider is `unsupported`
    evidence. A required provider the report does not carry fails with
    `requirement-evidence-unsupported`, not upstream's
    `requirement-analysis-unrequested`, because no capability can be
    requested yet. ([audit](parity/audit.md), [compare-store-history](parity/compare-store-history.md))
12. **Mixed-case path order.** Findings are ordered with `strcmp` (byte
    order) instead of ICU `localeCompare`, so `src/Foo.php` sorts before
    `src/bar.php`. Byte order is deterministic across locales and ICU
    versions. It changes list order only, never classification.
    ([compare-store-history](parity/compare-store-history.md))
13. **Repository identity on Windows** hashes the canonical root as `C:/…`
    where Node hashes `C:\…`. POSIX identities are identical. trellis-php
    uses its own database directory, so no shared history is affected.
    ([compare-store-history](parity/compare-store-history.md))
14. **History location and extension.** `~/.trellis-php/trellis.db`
    (`HOME`, else `USERPROFILE`). Without `ext-pdo_sqlite`, `--history` is an
    operational error with an actionable message; everything else works.
    ([compare-store-history](parity/compare-store-history.md))
15. **Error causes are PHP's** ("no such file or directory", `JsonException`
    text) inside upstream's message wording. ([contract](parity/contract.md), [compare-store-history](parity/compare-store-history.md))
16. **Configuration edge cases.** A YAML syntax error becomes a
    `ConfigError` naming the file. An empty PHP array is accepted as `{}`
    (PHP cannot tell `[]` from `{}`). Reachability `export` names must be
    PHP identifiers. ([contract](parity/contract.md))
17. **Safeguard parsing.** Composer array scripts, string-aware brace
    counting, command-position tool matching (this changes the original
    lint/typecheck/test recognition too), multi-kind bodies, `phpstan` with `analyse` or no command (its default),
    CRLF lines, non-literal or out-of-repo `core.hooksPath` as `unknown`,
    and no broken-reference findings for paths under installed-dependency
    directories. `phpunit.xml` is never a coverage budget (PHPUnit has no
    coverage gate). ([safeguards](parity/safeguards.md))
18. **Canonical set.** The PHP canon replaces upstream's TypeScript/os-eco
    set and restarted its version line at `1.0.0`.
    ([standards-guides-scoring](parity/standards-guides-scoring.md))
19. **Glob and text details.** `?` matches one UTF-8 code point; the line
    map follows PHP's lexer (lone `\r` breaks a line, U+2028 does not);
    names compare exactly although PHP resolves them case-insensitively;
    `$a = (fn () => 1)` is identified because php-parser has no
    parenthesized-expression node. ([discovery-syntax](parity/discovery-syntax.md))
20. **Corpus fixtures.** Free functions became static methods of one class
    per file, the clone bodies gained one line to stay above 100 normalized
    tokens, and tests moved to `tests/`. Pair directions and index moves
    match upstream. ([corpus](parity/corpus.md), [corpus validation](corpus-validation.md))
21. **Coverage ratchet.** The functions floor counts PHPUnit's covered
    methods, which requires every line of a method to run. That is stricter
    than Bun's function count, so the functions floor is lower than the
    lines floor. ([tooling](parity/tooling.md))
22. **Process tuning.** The CLI raises `memory_limit` to `2G` (override:
    `TRELLIS_MEMORY_LIMIT`) and disables PHP's cycle collector around the
    audit. The shared AST and token objects need the headroom, and the
    collector slows token collection about 8.5×. The SDK leaves process
    state to the caller. ([duplication §6](parity/duplication.md))

## Test-port status

Counts come from the parity fragments and a full-suite run on this checkout
(`vendor/bin/pest` on Linux with PHP 8.3 (8.4 and 8.5 are covered by the CI matrix), and with symfony/console and symfony/yaml 8.x; without ext-bcmath, which the code no longer uses, no test fails; round 23: 3,960 passed, 2 skipped, 79,073 assertions). Round 24: 4,227 passed, 2 skipped and 9 with a warning (cases that need `git`, a symlink or `proc_open`, which the stock `php:8.3-cli` image does not give), none failed; on Windows 4,212 passed, 26 skipped, 79,395 assertions. Round 25 (the Linux suite as an unprivileged user): 4,661 passed, 2 skipped and 11 with a warning (no `git` for `proc_open`, an unprivileged `chmod()` in the clean-up of symlink cases, the package staging), 90,197 assertions, none failed; on Windows 4,647 passed, 27 skipped, 90,134 assertions. "Upstream files" counts `*.test.ts` files.

| package | upstream files | result recorded | ported | adapted | skipped / deferred |
|---|---:|---|---|---|---|
| [contract](parity/contract.md) (contract, config, capabilities) | 19 | 256 passed | every file | provider ids, deptrac config rejection, SonarPHP gate wording | 1 case skipped (SonarJS control fixtures) |
| [discovery-syntax](parity/discovery-syntax.md) | 8 | 147 passed, 2 skipped | every file | overloads → abstract methods, object methods → anonymous classes, TSX → inline HTML | 2 skipped (script variants); symlink cases skip without privileges |
| [metrics-core](parity/metrics-core.md) | 4 | 53 passed | every file | TypeScript snippets rewritten as PHP | none |
| [duplication](parity/duplication.md) | 10 | 82 passed (71 upstream + 11 PHP-only) | every file | fixtures sized to upstream token and line counts | none |
| [graph-cycles](parity/graph-cycles.md) | 7 | 81 passed | every file | imports → class references and includes | none (1 expected-count deviation, `vendor/` include) |
| [safeguards](parity/safeguards.md) | 4 | 106 ported + the PHP-only cases; the counts of round 24 are in [safeguards §4](parity/safeguards.md#4-tests), those of rounds 25 to 29 under "Results of round 25" to "Results of round 29" (on Windows the symlink cases, a backslash file name and a non-UTF-8 file name skip, and run on Linux) | every file | composer/PHP fixtures | none (1 case retargeted to Infection) |
| [audit](parity/audit.md) (analysis, audit) | 13 | 131 passed | 8 files fully, phase-1 cases of 2 | offline guard runs a PHP child process | real-binary provider cases, `providers-knip.test.ts`, `cross-provider.test.ts`; the CLI/SDK/fleet paths of `offline.test.ts` (open item) |
| [report](parity/report.md) | 9 | 192 passed | every file | stand-in fixtures with PHP paths | assertions on real core reports pending the switch to `AuditFixtures` |
| [compare-store-history](parity/compare-store-history.md) | 15 | 168 passed | every file | schema-validated artifact stand-ins | none |
| [standards-guides-scoring](parity/standards-guides-scoring.md) | 8 + guide core cases | 132 passed | every file | PHP fixtures, regenerated drift golden | 1 case replaced (string vs byte input); CLI-level guide cases live in `tests/Cli/GuideTest.php` |
| [tooling](parity/tooling.md) (`scripts/`) | 12 | 153 passed | every ported script, incl. the corpus harness | Pest/PHPStan/PHP-CS-Fixer failure signatures, Clover fixtures | `smoke-package`, `smoke-provider-tools` not ported; `countComplexityOverrides` cases dropped |
| providers (`src/providers/**` except capabilities) | 40 | — | — | — | deferred to phase 2 |
| research (`src/research/`) | 2 | — | — | — | no direct peer |
| [cli-client-fleet](parity/cli-client-fleet.md) | 24 | 217 passed | every file | PHP fixtures; phase-1 provider cases expect `unsupported` evidence; fleet snapshots → byte-identical goldens | real-binary / pinned-tool provider cases (complete jscpd, knip, missing pinned tool) deferred to phase 2 |

## Phase 2 and open items

Consolidated from the fragments' open-item sections.

- **Provider adapters** (phase 2): deliver the PHP jscpd adapter (with
  PHP-appropriate pinned thresholds), `deptrac` and `dead-code-detector`.
  For each one: flip its `Capabilities` entry to `delivered`, wire
  staging, owned scratch and pinned resolution in `Providers`, restore
  upstream's `requirement-analysis-unrequested` expectations, and port the
  deferred real-binary, cancellation, knip and cross-provider tests.
  `sonarphp` needs a recorded clearance (licence, distribution route,
  metric interface and its own control set) before any adapter work.
  ([contract](parity/contract.md), [audit](parity/audit.md))
- **Long periodic token runs** (for example large literal tables) are
  quadratic in extraction, as upstream. One such file in a source set makes
  that set's duplication `incomplete` (reported, never a silent zero). An
  output-sensitive extraction would keep results identical but needs an
  upstream-level contract decision. ([duplication §7](parity/duplication.md))
- **PHPStan level 9** (the canonical level): about 900 `mixed` findings at
  the plain-array JSON boundaries remain. ([tooling](parity/tooling.md))
- **Report tests** still run on `RenderReports` stand-ins. They should switch
  to the real `AuditFixtures::auditFixture()` reports; the metrics-core
  hotspot-identity round trip likewise. ([report](parity/report.md), [metrics-core](parity/metrics-core.md))
- **Package smoke test**: port `smoke-package` as `composer archive` plus an
  install that exercises `vendor/bin/trellis` and its bundled assets
  (canonical files, `manifest.yaml`, migrations). ([tooling](parity/tooling.md), [cli-client-fleet](parity/cli-client-fleet.md))
- **Offline guard for every surface**: extend `tests/Audit/OfflineTest.php`
  to spawn `bin/trellis audit|fleet` and the SDK in the guarded child.
  ([audit](parity/audit.md), [cli-client-fleet](parity/cli-client-fleet.md))
- **Safeguard recognition gaps**: phpmd size rules, third-party coverage checkers, GrumPHP `tasks:` and
  CaptainHook actions as check evidence, and Code Climate / Scrutinizer
  build commands stay unverified. ([safeguards](parity/safeguards.md))
- **Graph refinements** not in upstream either: a configurable
  `include_path`, `class_alias` support, source-set-aware disambiguation of
  duplicate test fixtures. ([graph-cycles](parity/graph-cycles.md))
- **Brand check on trellis-php itself**: `bin-pair` fails (no short alias
  for `bin/trellis`) and `commands` fails (no `prime` / `onboard` / `setup`
  commands). ([standards-guides-scoring](parity/standards-guides-scoring.md))
- **Pre-commit hook mode**: `scripts/hooks/pre-commit` must be committed
  executable (`git add --chmod=+x`). ([tooling](parity/tooling.md))
- **Scoring calibration**: the weights are upstream's. The PHP corpus
  confirms the pair directions, but the weights have not been recalibrated
  on PHP repositories. ([count calibration](count-calibration.md))

## CLI, SDK and fleet

Detail: [cli-client-fleet](parity/cli-client-fleet.md). The CLI and SDK
stay thin: every command and every `Client` method calls exactly one core
service (`Audit\Run::runWorkspaceAudit`, `Compare\Run::runComparison`,
`Fleet\Run::runFleetTargets`, `History\Run::buildReport`,
`Standards\Drift::driftRepo`, `Standards\Manifest::loadManifest`,
`Standards\Brand::checkBrand`, `Guides\Guides::getGuide`). The parity suites
prove CLI ⇄ SDK ⇄ core deep equality.

**Same as upstream:** the command set (`audit`, `compare`, `fleet`,
`report`, `drift`, `standards`, `brand`, `guide`), every flag and its
semantics, the global `--json` / `--md` / `--help` / `--version` options,
the three output variants, the stderr `trellis: <reason>` lines, the JSON
error envelope, the exit codes, the progress glyphs, the fleet report
shape and its renderings (goldens byte-identical to upstream's snapshots),
and the fleet exit rollup. The full command and flag table is in
[cli-reference.md](cli-reference.md).

**PHP-specific behaviour:**

- **symfony/console replaces commander.** The global definition is
  commander's: symfony's own `--quiet`, `--verbose`, `--ansi`,
  `--no-interaction` and `--silent` globals are removed, so a verbosity
  flag can never silence the report, and report text is written raw, never
  parsed as console markup. `--db` is listed in help (symfony/console has no
  hidden options).
- **Usage-error wording** is symfony's (`The "--x" option does not exist.`,
  `Not enough arguments (missing: "path").`); `--fail-on` keeps commander's
  choice message. All usage errors are exit 1. Help and version lines end
  with `PHP_EOL`; reports, errors and progress always end with `\n`.
- **Operational errors.** `ExitCodes::OPERATIONAL_ERRORS` maps the core's
  error classes (`AuditRunError`, `ConfigError`, `ReportArtifactError`,
  `StoreError`, `MigrationError`, `PDOException`, `DriftError`,
  `ManifestError`, `GuideError`, `SchemaError`, `TargetsError`) to exit 1.
  `report` maps a broken database to exit 1 where upstream crashes; any
  other throwable is `trellis: internal error (<class>): <message>`, exit 1.
- **`{}` in JSON output.** Reports, fleet entries and comparison findings
  are emitted through the contract's `dump()`, so empty maps print `{}`.
- **Process tuning** (no upstream peer): `bin/trellis` raises
  `memory_limit` to `2G` (`TRELLIS_MEMORY_LIMIT` overrides); `audit` and
  `fleet` disable the cycle collector around the core call. The SDK leaves
  process state alone.
- **SDK shape.** `Trellis\Client\Client` exposes static `audit`, `compare`,
  `fleet`, `report`, `drift`, `brand`, `guide`, `assessPolicy`,
  `assessFleet` and `GUIDE_NAMES`. Results are the core's plain arrays,
  documented as PHPStan aliases. PHP has no re-exports: operational errors
  are the core classes themselves. The `config` option takes a parsed
  configuration (`Config::auditConfig()->parse(...)`), like upstream's typed
  `AuditConfig`; a raw array is not validated there.
- **Fleet.** `targets.yaml` is parsed with symfony/yaml; schema issues name
  the first issue path (`targets.yaml [targets.0.path]: …`); paths resolve
  to absolute POSIX form (`C:/…` on Windows). `targets.yaml.example` uses
  generic PHP targets and the PHP canonical set `1.0.1`.
- **Provider flags** take the PHP ids; a required but unrequested provider
  fails `requirement-evidence-unsupported` (see behavioural difference 11).

**No direct peer:** commander's `exitOverride` and hidden options (mapped
in `Main`); the Bun shebang and `import.meta.main` (replaced by
`bin/trellis`, which finds Composer's autoloader through
`$GLOBALS['_composer_autoload_path']`, the checkout's `vendor/`, or the
installed-package layout); TypeScript re-exports and types; Promises.

**Deferred:** the provider cases that need a delivered adapter or a pinned
tool (complete jscpd evidence, the delivered knip adapter, missing pinned
tool → `unavailable`, cross-provider complete variant); the `smoke-package`
peer (`composer archive` plus an install exercising `vendor/bin/trellis` and
its bundled assets); CLI, SDK and fleet paths in the guarded-child
`tests/Audit/OfflineTest.php`.
## Per-package index

| fragment | upstream modules | PHP namespaces / paths | status |
|---|---|---|---|
| [contract.md](parity/contract.md) | `src/contract/`, `src/config/`, `src/providers/capabilities.ts`, zod | `Trellis\Contract`, `Trellis\Config`, `Trellis\Providers\Capabilities` | adapted |
| [discovery-syntax.md](parity/discovery-syntax.md) | `src/discovery/`, `src/syntax/` | `Trellis\Discovery`, `Trellis\Syntax` | adapted |
| [metrics-core.md](parity/metrics-core.md) | `src/metrics/{complexity,erosion,analyze,types}.ts` | `Trellis\Metrics\{Complexity,Erosion,Analyze,Types}` | adapted |
| [duplication.md](parity/duplication.md) | `src/metrics/duplication*`, `analyze-duplication.ts`, `line-overlap.ts` | `Trellis\Metrics\Duplication*`, `AnalyzeDuplication`, `LineOverlap` | adapted |
| [graph-cycles.md](parity/graph-cycles.md) | `src/metrics/graph-*`, `cycles.ts`, `analyze-*.ts` | `Trellis\Metrics\Graph*`, `Cycles`, `AnalyzeCycles` | adapted |
| [safeguards.md](parity/safeguards.md) | `src/safeguards/` | `Trellis\Safeguards` | adapted |
| [standards-guides-scoring.md](parity/standards-guides-scoring.md) | `src/scoring/`, `src/guides/`, `src/standards/` | `Trellis\Scoring`, `Trellis\Guides`, `Trellis\Standards` | scoring same; guides and standards adapted |
| [audit.md](parity/audit.md) | `src/analysis/`, `src/audit/` | `Trellis\Analysis`, `Trellis\Audit` | same / adapted |
| [report.md](parity/report.md) | `src/report/` | `Trellis\Report` | same |
| [compare-store-history.md](parity/compare-store-history.md) | `src/compare/`, `src/store/`, `src/history/` | `Trellis\Compare`, `Trellis\Store`, `Trellis\History` | same / adapted |
| [corpus.md](parity/corpus.md) | `corpus/` | `corpus/` | adapted |
| [tooling.md](parity/tooling.md) | `scripts/`, `package.json` scripts, `.github/`, root tool configs | `scripts/`, `composer.json` scripts, `.github/`, root tool configs | adapted |
| [cli-client-fleet.md](parity/cli-client-fleet.md) | `src/cli/`, `src/client/`, `src/fleet/` | `Trellis\Cli`, `Trellis\Client`, `Trellis\Fleet`, `bin/trellis` | fleet same; CLI and SDK adapted |
