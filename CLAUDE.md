# trellis-php

Deterministic, offline-by-default sloppiness audit for **PHP** workspaces —
a PHP port of TypeScript trellis (upstream `5dc9442`, version 0.3.0;
synced with upstream `main` through `9647202`). trellis-php parses PHP
with nikic/php-parser and measures structural debt — complexity, structural
erosion, duplication, and dependency cycles — plus a separate, non-scoring
inspection of safeguard configuration (hooks and check wiring). Each run
emits a versioned report with a **0–100 sloppiness index where lower is
better** (not a percentage of bad code; infrastructure cannot offset it),
raw metrics, traceable contributions, ranked hotspots, and safeguard
evidence.

**Invariants (SPEC §1):** no-model execution on every audit path; the first
audit needs neither Git nor credentials, a database, network, or installed
project dependencies; one deterministic core serves local, fleet, and CI use
with CLI/SDK parity.

[`SPEC.md`](SPEC.md) is the authoritative design record.
[`AGENTS.md`](AGENTS.md) is the canonical agent guide.
[`docs/porting/conventions.md`](docs/porting/conventions.md) holds the
binding porting rules and PHP semantics; every package records its port in
[`docs/parity/`](docs/parity/), summarized by
[`docs/ts-php-parity.md`](docs/ts-php-parity.md). This file adds
tool-specific conventions.

## Tech Stack

- **Runtime:** plain `php` CLI ≥ 8.3 (8.3, 8.4 and 8.5 are tested; `ext-json`, `ext-mbstring`
  and `ext-tokenizer` only, no bcmath) and Composer 2 — no Bun or Node
  anywhere in the product or its gates.
- **Parsing:** nikic/php-parser ^5 (`createForHostVersion()`, collecting
  error handler, `NameResolver`) — one shared parse layer reused by every
  native metric within an audit.
- **Validation:** `Trellis\Contract\Schema`, an in-house zod-like validator
  (report/configuration contracts, §6).
- **CLI:** symfony/console (`^7.3 || ^8.0`); progress and handled errors write to stderr.
- **YAML:** symfony/yaml (`^7.4.18 || ^8.1.6`: the first release of each branch whose parser limits
  the nesting of flow collections).
- **Storage:** PDO SQLite (`ext-pdo_sqlite`, opt-in run history only;
  audits are stateless by default).
- **Tests:** Pest 4 (the layering rules are Pest arch tests, `tests/ArchTest.php`).
  **Lint/format:** PHP-CS-Fixer (PER-CS). **Static analysis:** PHPStan 2
  (repo level 8; canonical level 9), with spaze/phpstan-disallowed-calls
  enforcing SPEC §1 (no process, no network). **Dead code:** Rector's
  dead-code set (`rector.php`, dry run).
- No LLM provider exists in the product (no-model invariant). Optional
  analysis providers (SPEC §16) are deterministic local tools; in phase 1
  every request resolves to `unsupported`.

## Architecture (api>cli>sdk core discipline, SPEC §13.1)

All behavior lives in one surface-agnostic **domain core**; every other
surface is a thin pass-through.

```
src/
  Cli/            # THIN symfony/console commands; parse args, call core, shape output
  Client/         # SDK: Client static methods over the same core services
  Audit/          # deterministic core: auditWorkspace + runWorkspaceAudit service
  Analysis/       # native analyzer registry, wrapped analyzers, provenance
  Guides/         # bundled, read-only task guidance
  Config/         # declarative audit configuration (trellis.yaml, SPEC §6.5)
  Contract/       # versioned contracts + the Schema validator (§6)
  Discovery/      # PHP source discovery → classified source-set inventory (§3.1)
  Syntax/         # shared parse layer (nikic/php-parser) + function inventory
  Metrics/        # complexity, erosion, duplication, dependency graph/cycles (§5)
  Providers/      # provider capability table (adapters are phase 2, §16)
  Safeguards/     # hook/check configuration inspection (non-scoring, §5.5)
  Scoring/        # pure provisional sloppiness formula (§7)
  Report/         # terminal / JSON / markdown renderers
  Compare/        # artifact comparison + declarative failure policies (§9)
  Store/          # PDO SQLite history + migrations/ (opt-in, §10)
  History/        # sloppiness dashboard projection over the store
  Fleet/          # targets.yaml loader + multi-repo orchestration (optional, §11)
  Standards/      # canonical/ (bundled files), manifest.yaml, Drift, Brand
                  #   (separate capability; never feeds the sloppiness index)
  Support/        # Json, Path, Num helpers (JS-compatible number/JSON text)
  Version.php     # Trellis\Version::VERSION — the only version source
```

- **Core** = every namespace above except `Cli/` and `Client/`. It holds all
  validation, measurement, scoring and drift logic. There is no HTTP server.
- **CLI** never reimplements logic; the **SDK** calls the same core
  functions in-process, so a programmatic audit and a CLI audit exercise one
  code path (`tests/Client/`).
- Process state (raised `memory_limit`, disabled cycle collector) is set by
  the CLI entry point only (`src/Cli/Runtime.php`), never by the core.

See [`docs/architecture.mmd`](docs/architecture.mmd) for the module graph.

## Conventions

- **Files:** PSR-4, one `final class` per `PascalCase.php`;
  `declare(strict_types=1);` everywhere. Every class docblock names its
  upstream source file.
- **Tests:** `tests/<Module>/<Class>Test.php`; `describe('<unit>')` +
  `test('verb-led …')`, no `should`/`it()`. No mocks for the filesystem or
  SQLite — real temp dirs and `:memory:`/temp databases. Goldens under
  `__golden__/`, regenerated only through their documented gate.
- **JSON boundary:** plain arrays with upstream key names and order; absent
  optional values are absent keys. Use `Json`, `Num` and `Path` from
  `src/Support/` for JS-compatible output.
- **Ordering:** `strcmp` with explicit comparators; sort directory listings.
- **Platforms:** code and tests pass on Windows and Linux; report paths are
  repo-relative POSIX.
- **Debt markers:** every `TODO`/`FIXME`/`HACK`/`XXX` carries a tracker on
  the same line — `trellis-<hex>` / `#NNN` / a URL.
- **Porting:** port the upstream tests with the code; record PHP-semantics
  decisions, behavioural differences, no-peer items and skipped tests in the
  package's parity fragment.
- **Dogfood:** trellis-php audits itself offline (`php bin/trellis audit .`);
  a regression in its own sloppiness index is a real failure.

## Build & Test Commands

```bash
composer install                       # install dependencies + git hooks path
composer test                          # run all tests
vendor/bin/pest tests/Scoring          # run one module's suites
composer lint                          # php-cs-fixer check --diff
composer lint:fix                      # php-cs-fixer fix
composer analyse                       # phpstan analyse
composer check:all                     # quiet runner: 13 gates in canonical order (check:dups also enforces the trellis.yaml sloppiness budgets)
composer verify                        # alias for check:all
composer check:coverage                # tests + coverage ratchet (pcov or Xdebug)
```

`check:all` is `scripts/check-all.php`. It runs lint, analyse,
check:agents, check:dups, check:deps, check:size, check:debt, then the
conditional gates `composer.json` defines (check:security-data,
check:security, check:rector, check:perf), check:coverage, then
check:ci-parity (escape hatches in `scripts/ci-parity-config.json`).
`check:security` is `composer audit` and needs the network: offline it
fails, so `check:all` cannot pass offline. Run `composer check:all` before
every commit. `phpunit.xml` sets `memory_limit=1G` for the suite.

## Before you finish

1. File remaining work as GitHub issues; update the affected parity
   fragment's open items.
2. Run `composer check:all`; verify `git status` is clean.
3. Push only when the user asks.

## Releases

Use the `/release` slash command (`.claude/commands/release.md`):
patch-default bump of `src/Version.php`, roll `CHANGELOG.md` `[Unreleased]`
into a dated `## [X.Y.Z]` section, update this file and `README.md` if the
surface changed, commit. Pushing `main` runs the version-gated release
workflow, which tags `vX.Y.Z` when the version is untagged and the newest
CHANGELOG heading matches; Packagist reads the tag. See
[`RUNBOOK.md`](RUNBOOK.md) for the full release / triage / rollback
procedure.
