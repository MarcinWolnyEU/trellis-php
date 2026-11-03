# Parity: tooling (upstream `scripts/`, `package.json` scripts, `.github/`, `.claude/commands/`, root tool configs)

Package: trellis-php's own quality gates and repo hygiene — the peer of
upstream trellis's Bun scripts, `package.json` scripts, Biome / `tsc` /
knip / jscpd configuration, GitHub workflows and Claude commands (trellis @
`5dc9442`). Paths: `composer.json` (`require-dev`, `scripts`,
`scripts-descriptions`), `scripts/**`, `tests/Scripts/**`, `.github/**`,
`.claude/commands/**`, root tool configs, `.gitattributes`, `.gitignore`,
this file. Product rule: plain `php` CLI and `composer` only — no Bun or Node
anywhere in the product or its gates; Pest for tests.

## 1. File map

### Root tool configuration

| upstream | trellis-php |
|---|---|
| `biome.json` (lint + format) | `.php-cs-fixer.dist.php` (canonical, byte-equal to `src/Standards/canonical/.php-cs-fixer.dist.php.canon`) + `.php-cs-fixer.php` (repo scope: excludes `corpus/`, appends `bin/trellis`; rules untouched) |
| `tsconfig.base.json` + `tsconfig.json` (`tsc --noEmit`) | `phpstan.neon.dist` (canonical) + `phpstan.neon` (repo deltas: level 8, adds `scripts/`, the spaze/phpstan-disallowed-calls SPEC §1 rules) |
| (none) | `rector.php` (Rector's dead-code set over `src/` and `scripts/`, for `check:rector`); `tests/ArchTest.php` (the Pest arch rules of the layering) with `tests/Support/ArchRules.php`, `tests/ArchCanaryTest.php` and `tests/Fixtures/Arch/` |
| `bunfig.toml` | `phpunit.xml.dist` (canonical) + `phpunit.xml` (unchanged repo settings: suite `trellis`, `memory_limit=1G`, `error_reporting=-1`; PHPUnit/Pest read it in preference) |
| `knip.json` (`knip --dependencies`) | `composer-unused.php` (`icanhazstring/composer-unused`) |
| `.jscpd.json` (`bunx jscpd`) | `.jscpd.json` (canonical PHP form; inert — no gate runs jscpd, see `check:dups`) + `trellis.yaml` `policy.budgets` |
| `trellis.yaml` | `trellis.yaml` (adds `policy.maxIndex: 9` and `policy.budgets`: `duplication.density.production` ≤ 0.03, `erosion.eroded-count.production` ≤ 0, `import-cycle.groups` ≤ 1, `duplication.groups.production` ≤ 1) |
| `.gitattributes`, `.gitignore` | unchanged (already PHP-adapted: `vendor/`, `build/`, `coverage/`, `test-results/`, `.php-cs-fixer.cache`, `.phpunit.cache/`; `eol=lf`) |
| `package.json` `devDependencies` | `composer.json` `require-dev`: `pestphp/pest`, `friendsofphp/php-cs-fixer`, `phpstan/phpstan`, `icanhazstring/composer-unused`, `rector/rector`, `spaze/phpstan-disallowed-calls` |

### `package.json` scripts → `composer.json` scripts

| upstream | trellis-php |
|---|---|
| `test` | `test` (`pest`) |
| `test:coverage` | `test:coverage` (`pest --coverage`) |
| `test:ci` (lcov + JUnit) | `test:ci` (`pest --coverage-clover coverage/clover.xml --log-junit test-results/junit.xml`) |
| `lint` / `lint:fix` (Biome) | `lint` (`php-cs-fixer check --diff`) / `lint:fix` (`php-cs-fixer fix`) |
| `typecheck` (`tsc --noEmit`) | `analyse` (`phpstan analyse`) |
| `check:agents` | `check:agents` (`scripts/validate-agents-md.php` + known-missing list) |
| `check:dups` (`bunx jscpd`) | `check:dups` (`@php -d memory_limit=1G bin/trellis audit . --json --out build/self-audit.json`) |
| `check:deps` (`knip --dependencies`) | `check:deps` (`composer-unused --no-progress`) |
| `check:size`, `check:debt`, `check:coverage`, `check:ci-parity`, `check:all`, `verify` | same names, `@php scripts/<x>.php` |
| `report:test-timing`, `report:quality-metrics` | same names |
| (none) | `check:security` (`@composer audit --locked --abandoned=fail`), `check:rector` (`rector process --dry-run --no-progress-bar`), `check:perf` (`@php scripts/validate-corpus.php`): conditional gates of `check:all` |
| `prepare` (`git config core.hooksPath scripts/hooks`) | `hooks:install` (`scripts/install-hooks.php`), run by `post-install-cmd` / `post-update-cmd` |
| `smoke:package`, `smoke:provider-tools` | no peer yet (§5) |

Long-running scripts (`test*`, `check:coverage`, `check:all`) start with
`Composer\Config::disableProcessTimeout` (Composer kills scripts after 300 s
by default).

### `scripts/`

| upstream | trellis-php |
|---|---|
| `check-all.ts` / `.test.ts` | `scripts/check-all.php` (`CheckAll`) / `tests/Scripts/CheckAllTest.php` |
| `check-ci-parity.ts` / `.test.ts`, `ci-parity-config.json` | `scripts/check-ci-parity.php` (`CheckCiParity`), `scripts/ci-parity-config.json` / `tests/Scripts/CheckCiParityTest.php` |
| `check-coverage.ts` / `.test.ts`, `coverage-budgets.json` | `scripts/check-coverage.php` (`CheckCoverage`), `scripts/coverage-budgets.json` / `tests/Scripts/CheckCoverageTest.php` |
| `check-debt-markers.ts` / `.test.ts`, `debt-markers-budget.json` | `scripts/check-debt-markers.php` (`CheckDebtMarkers`), `scripts/debt-markers-budget.json` / `tests/Scripts/CheckDebtMarkersTest.php` |
| `check-file-sizes.ts` / `.test.ts`, `file-size-budgets.json` | `scripts/check-file-sizes.php` (`CheckFileSizes`), `scripts/file-size-budgets.json` / `tests/Scripts/CheckFileSizesTest.php` |
| `validate-agents-md.ts` / `.test.ts` | `scripts/validate-agents-md.php` (`ValidateAgentsMd`) / `tests/Scripts/ValidateAgentsMdTest.php` |
| `report-test-timing.ts` / `.test.ts` | `scripts/report-test-timing.php` (`ReportTestTiming`) / `tests/Scripts/ReportTestTimingTest.php` |
| `report-quality-metrics.ts` / `.test.ts` | `scripts/report-quality-metrics.php` (`ReportQualityMetrics`) / `tests/Scripts/ReportQualityMetricsTest.php` |
| `validate-corpus.ts`, `corpus-report.ts` (+ tests) | `scripts/validate-corpus.php`, `scripts/corpus-report.php` (+ `tests/Scripts/ValidateCorpusTest.php`, `CorpusReportTest.php`) — ported in a sub-task of this package; run against `Trellis\Audit\Run` over `corpus/manifest.json` |
| `hooks/pre-commit` | `scripts/hooks/pre-commit` (canonical, byte-equal; `composer lint` + `composer analyse`) |
| `prepare` one-liner | `scripts/install-hooks.php` (`InstallHooks`) / `tests/Scripts/InstallHooksTest.php` |
| (per-script copies of `walk`, `parseArgs`, …) | `scripts/lib/ScriptSupport.php` / `tests/Scripts/ScriptSupportTest.php`; `tests/Scripts/Support/ScriptRunner.php` (spawns a script, peer of `Bun.spawn`) |
| `smoke-package.ts`, `smoke-provider-tools.ts`, `provider-acceptance.ts`, `spike-maintainability.ts`, `spike-slop.ts` | no peer (§3) |

### `.github/` and `.claude/commands/`

| upstream | trellis-php |
|---|---|
| `workflows/ci.yml` (setup-bun) | `.github/workflows/ci.yml` — byte-equal to the canonical PHP CI (`shivammathur/setup-php` 8.3 + pcov, `composer validate --strict`, `composer install`, `composer check:all`, `composer test:ci`, JUnit + Clover uploads) |
| `workflows/publish.yml` (npm) | `.github/workflows/publish.yml` "Release" — lint/analyse/test, version from `src/Version.php`, skip when `vX.Y.Z` is tagged, gate against CHANGELOG.md's newest `## [X.Y.Z]`, push tag, GitHub release from the CHANGELOG section; Packagist picks the tag up |
| `workflows/auto-merge.yml`, `workflows/sync-labels.yml`, `labels.yml` | same files; logic unchanged, comments de-os-eco'd, label descriptions say composer / static analysis |
| `dependabot.yml` (npm + actions) | canonical (composer + github-actions, cooldowns). Upstream deleted its own root copy at `9647202` but still bundles the canonical one; trellis-php keeps its root copy on purpose, because it is the canonical file that drift checks ([upstream sync](../ts-php-parity.md#upstream-sync)) |
| `ISSUE_TEMPLATE/*`, `pull_request_template.md` | same; Bun version → PHP version, `bun run` → `composer`, discussions link → trellis-php |
| `CODEOWNERS` | not created (owner decides) |
| `.claude/commands/{issue-reviews,pr-reviews,prioritize,release}.md` | same names; composer gates, PHP conventions, `src/Version.php` + CHANGELOG release flow; Seeds steps removed |

## 2. Behavioural differences

### Canonical set dogfooding

`Trellis\Standards\Drift::driftRepo()` on this repo: **7 match, 1 missing**
(`AGENTS.md`, written by the docs wave). Every other canonical file is a real
repo file in its canonical form; repo-specific deltas live only in the
override files the canon names (`.php-cs-fixer.php`, `phpstan.neon`,
`phpunit.xml`).

Canon gaps reported rather than diverged from (the canon is owned by the
Standards package):

- the canonical `ci.yml` omits upstream canon's *Test timing summary* /
  *Code-quality metrics summary* steps (`composer report:test-timing`,
  `composer report:quality-metrics`); `ci-parity-config.json` keeps both in
  `ciOnly`, so a canon bump that adds them needs no further change;
- the canonical `ci.yml` does not list `extensions: pdo_sqlite`; it relies on
  setup-php's default extension set (which includes pdo_sqlite on Ubuntu).
- the canonical PHPStan level is 9; trellis-php itself passes 8 (below).

### Gate tools

- **Lint** — PHP-CS-Fixer with the canonical PER-CS + risky ruleset. The
  first run reformatted 180 files (`fn(` spacing, single-line empty bodies,
  global-namespace imports, import order, CRLF → LF in 13 files);
  formatting only, every suite re-run green.
- **Static analysis** — PHPStan 2 at **level 8** over `src/` + `scripts/`
  with **no baseline, no ignores, no excluded paths**. 71 level-8 findings
  in `src/` were fixed (PHPDoc corrections plus three provably
  behaviour-identical one-liners in `Compare/Policy.php`,
  `Standards/Drift.php`, `Store/Store.php`). `scripts/` is clean at level
  10. Level 9 currently reports ~900 `mixed` findings (plain-array JSON
  boundaries) — the next ratchet. `tests/` is not analysed (canonical scope
  is `src`; upstream's `tsc` covered tests).
- **Dependency check** — `icanhazstring/composer-unused` (declared but
  unused packages: knip's core `--dependencies` signal).
  `maglnet/composer-require-checker` (the undeclared-dependency direction)
  was the first choice but is not installable as a project dev dependency
  on PHP 8.3 next to `nikic/php-parser` ^5 (4.18–4.20 need `ext-sodium` via
  `azjezz/psl`, 4.16–4.17 conflict on `webmozart/assert`, 4.21+ need PHP
  8.4). No filters: `symfony/console` became used when `src/Cli` landed
  (a temporary filter was dropped then).
- **Duplication** — `check:dups` dogfoods the native duplication analysis
  instead of jscpd: the self-audit exits 2 when a `trellis.yaml`
  `policy.budgets` entry is exceeded. Budget
  `duplication.density.production ≤ 0.03` mirrors the canonical jscpd
  `threshold: 3` (%) and, like jscpd's config, scopes production code only.
  Measured: 0.0064 (scripts were de-duplicated through `ScriptSupport` to
  get there); `composer check:dups` passes end to end via `bin/trellis`. `-d memory_limit=1G` is added because the
  self-audit peaks at ~260 MB (XAMPP's CLI default is 128 MB). It is also the
  **code-quality** gate: the `policy` block of `trellis.yaml` accepts
  `maxIndex` (0–100), `budgets` (`{metric id: {max}}` over any metric id of
  the report, or a provider's `provider.<id>.<metric>`; an id the report does
  not carry fails closed), `regression` (`maxIncrease`,
  `maxIncreasePercent`, against `--baseline`), `failOnNew` (finding kinds,
  against `--baseline`) and `requireEvidence`. Those are evaluated in the
  same self-audit run. Since 2026-11-28 trellis-php budgets itself:
  `maxIndex: 9` (the index stays below 10) and three ratchets at the
  post-refactor values, `erosion.eroded-count.production ≤ 0` (no production
  function over CC 10), `import-cycle.groups ≤ 1` (the `Contract\Schema`
  cycle `Schema` ⇄ `DefaultSchema`) and `duplication.groups.production ≤ 1`
  (the `NumberSchema` aliases); measured: index 3, 0, 1 and 1. With
  `maxIndex: 2` the audit exits 2 with `trellis: policy max-index failed:
  sloppiness index 3 exceeds the configured maximum 2 (lower is better)`.
- **Architecture** — Pest arch rules in `tests/ArchTest.php`, run by the test
  gate (and the compat legs' `vendor/bin/pest`): the core never uses
  `Trellis\Cli` or `Trellis\Client`, the two surfaces do not use each other,
  `Support` uses no other module, only `Cli` uses symfony/console, only
  `Syntax` and `Metrics` use nikic/php-parser, `Scoring` uses only
  `Contract` and `Support`, `Contract` only `Support` and `Version`, the
  measurement pass (`Analysis`, `Discovery`, `Syntax`, `Metrics`,
  `Safeguards`, `Scoring`) uses none of `Audit`, `Compare`, `Config`,
  `Fleet`, `History`, `Report`, `Standards`, `Store`, and discovery →
  parsing → metrics → analyzer registry runs one way. The module lists are
  read from `src/`. Every rule is `ArchRules::forbid()`: one subject
  namespace per `expect($subject)->not->toUse([...])`, after a check that
  each namespace it names has a PHP file (a rule over an empty namespace
  passes without checking anything). `tests/ArchCanaryTest.php` plants a
  violation under `tests/Fixtures/Arch/` (a user namespace, a vendor
  namespace, a target that is not the first) that this form must flag, and
  pins three spellings that **pass with the violation in place** (pestphp/pest
  4.7.8, pest-plugin-arch 4.0.2):
  - `expect([A, B])->not->toUse(T)`: a bug of Pest's
    `OppositeExpectation::toUse()`, which splits the targets into one
    expectation each but keeps the subjects together, so the negation of
    "every subject uses T" passes as soon as one subject does not
    ([pestphp/pest#1751](https://github.com/pestphp/pest/issues/1751),
    fixed in Pest 5.3.7 by #1933, not in 4.x; Pest 5 needs PHP 8.4);
  - `->ignoring(T)`: documented semantics, `ignoring()` takes "targets or
    dependencies" and drops `T` from what every class uses;
  - a target with no Composer PSR-4 directory (`PDO`, an extension or
    classmap class, a typo): the plugin builds the target layer from those
    directories, so it is empty and `not->toUse` cannot fail.
- **Security** — `check:security` is `composer audit --locked
  --abandoned=fail` (the lock had no abandoned package on 2026-11-27); it
  needs the network and fails closed offline (exit 100). spaze/phpstan-disallowed-calls
  in `phpstan.neon` turns SPEC §1 into `analyse` errors (no process, no
  call of a network function or class: `curl_*`, sockets, `stream_socket_*`,
  `stream_context_create`, the DNS lookups, `ftp_*`, `mail`, `SoapClient`,
  Guzzle and Symfony HttpClient; `scripts/` may `proc_open`, and
  `scripts/security/lib/HttpFetch.php` alone may build a stream context), so
  it also runs on the compat legs. What it cannot see statically: a URL
  handed to a filesystem function (`file_get_contents`, `fopen`, `file`,
  `copy` of `https://…`, opened by `allow_url_fopen`) and a PDO network DSN
  (`mysql:host=…`; `src/Store` opens SQLite only). `ReflectionFunction` stays
  allowed: `src/Metrics/GraphResolver.php` uses it to tell internal
  functions apart.
- **Dead code** — `check:rector` runs Rector's dead-code set (`rector.php`)
  as a dry run; it exits 2 when a rule would change a file and applies
  nothing (`vendor/bin/rector process` applies). Applied on 2026-11-28
  (Rector 2.9.2), each hunk reviewed: a change stays only when it holds on
  native types or on values provably of the type, never on a PHPDoc type
  alone. Skipped in `rector.php`, with the reason beside each:
  `RemoveNonExistingVarAnnotationRector` (PHPStan reads an inline `@var`
  above a `return`), `RemoveUnusedPublicMethodParameterRector` (public
  signatures are upstream ports) and `RecastingRemovalRector` for
  `src/Safeguards/Re2Syntax.php` (`mb_ord()` can return `false`). In
  `scripts/`: casts of `realpath(…) ?: <string>` (`CheckCiParity`,
  `CheckCoverage`, `SmokePackage`) and of `ini_get('memory_limit')`
  (`ValidateCorpus`) removed, and the temporary variable of
  `ValidatePhpSecurityData::validate()` inlined; the `src/` changes are in
  the touched modules' fragments.
- **Performance** — `check:perf` runs `scripts/validate-corpus.php` with
  the manifest's 3 runs: the budgets of `corpus/manifest.json` (see
  `docs/parity/corpus.md` for the re-baselining).

### Scripts

- **Entry points** — `php scripts/<name>.php`; no shebang (an included
  file would echo it). Each script defines one `Trellis\Scripts\*` class
  (upstream function names kept) and runs `main()` only when it is the
  entry script (`ScriptSupport::isMain()`, peer of `import.meta.main`).
  Scripts are not autoloaded (autoload is outside this package); tests
  `require_once` them. Every include uses the literal
  `__DIR__ . '/relative/path.php'` form (`require_once __DIR__ .
  '/../vendor/autoload.php'` for the autoloader): the dependency graph
  resolves only literal includes (conventions §6.5), and a computed path
  made trellis-php's own self-audit `partial`. Keep this for new scripts.
- **Script-reference grammar** — CI steps, composer.json bodies and
  AGENTS.md shell blocks are parsed with the product's own
  `Trellis\Safeguards\Shell::extractRunReferences()` (`@name`,
  `composer <name>`, `composer run[-script] <name>`; Composer built-ins such
  as `install`/`validate` are never scripts — the peer of upstream ignoring
  `bun run scripts/x.ts`). Composer script bodies may be arrays; each
  command is parsed separately.
- **check-all** — `typecheck` gate renamed `analyse`; gates run as
  `composer run-script --no-interaction <gate>` through `COMPOSER_BINARY`
  (exported by Composer to its scripts) or `composer` on PATH; failure
  signatures match Pest (`FAILED`, `⨯`), PHPStan (`[ERROR]`,
  `file.php:N:`), PHP-CS-Fixer's and Rector's numbered file lists,
  `composer audit`'s `Found N …` line, PHP fatals, the ratchet messages and
  the policy lines of trellis's own audit (`over the budgeted max`,
  `exceeds the configured maximum`, `budgeted metric … is absent`, which the
  upstream `\bbudget\b` pattern missed). trellis-php adds three conditional
  gates to the canonical list: `check:security` and `check:rector` after
  `check:security-data`, `check:perf` just before `check:coverage`.
- **check-coverage** — runs `pest --coverage-clover` and reads Clover
  project totals instead of Bun's text table: functions = covered methods /
  methods, where PHPUnit counts a method covered only when **all** of its
  lines ran (stricter than Bun's any-hit count — why the functions floor is
  lower than the lines floor). Per-package floors average per-file rows as
  upstream. `--parse` takes a Clover XML file. It always writes
  `coverage/summary.json` (upstream's opt-in `writeSummary`).
- **check-debt-markers / check-file-sizes** — scan `.php` under `src/`,
  `scripts/` **and `tests/`** (upstream's tests were co-located in `src/`),
  skipping `vendor/`, `__golden__/` and `Fixtures/`. Tracker patterns are
  PCRE bodies; upstream's `mx-XXXX` pattern is dropped (mulch expertise
  record ids — mulch is not part of trellis-php).
- **validate-agents-md** — composer-script references instead of
  `bun run`; path-like extensions add `php`, `neon`, `xml`, `dist` and drop
  `ts`/`tsx`/`js`. Known-missing: `__golden__`, `targets.yaml`,
  `coverage/clover.xml`, `test-results/junit.xml` (both exist only after
  `composer test:ci`, which AGENTS.md names, so a fresh clone has neither;
  `docs/check-all-standard.md` was dropped: AGENTS.md never names it).
- **report-test-timing** — PHPUnit's `<testsuites>` root has no totals (the
  upstream fallback sums apply); Pest's per-case `file` is `path::name`, so
  the suffix is dropped and separators normalized; attribute entities are
  decoded.
- **report-quality-metrics** — reads `coverage/summary.json` or
  `coverage/clover.xml` (`--clover`, peer of `--lcov`); the Biome
  complexity-override rows have no PHP peer and are dropped.
- **Complexity refactor (2026-11-27, sloppiness < 10)** — every `scripts/`
  function now has CC ≤ 10; behaviour, output, messages and exit codes
  unchanged (checked by diffing each gate's output before and after, plus an
  old-vs-new run of the classes on the same inputs). New shared
  `ScriptSupport` helpers: `phpFiles()` (the ratchet scripts' file walk, now
  used by `CheckDebtMarkers::scan()` and `CheckFileSizes::scan()`; the debt
  scanner's private `hasPrefix()` moved here as public `hasPrefix()`),
  `isJsonObject()` (the "must be an object" test of the file-size and coverage
  budgets) and `writeIfChanged()` (the write-and-verdict step both data
  updaters ran inline). Private helpers split out: `ScriptSupport::parseArgs()`
  → `appendTo()`; `CheckDebtMarkers::loadBudget()` → `loadTrackerRegexes()`,
  `loadAllowlist()`, `allowlistEntry()`; `scan()` → `scannedFiles()`,
  `markersWithoutTracker()`, `staleEntries()`; `CheckFileSizes::loadBudgets()` →
  `isPositiveInt()`; `scan()` → `sizeFailure()`; `CheckCoverage::loadBudgets()`
  → `parsePackageBudgets()`; `CheckCiParity::extractCiInvocations()` →
  `parseWorkflow()`, `arrayMember()` (also used by `loadParityConfig()`);
  `ReportTestTiming::parseJUnit()` → `parseCases()`, `suitesByFile()`,
  `rootTotals()`; `ValidateAgentsMd::extractBacktickedPaths()` →
  `isNonPathToken()`; `validate()` → `missingScripts()`, `missingPaths()`
  (one document's failures of each kind). `JsonSchema`: every keyword
  validator takes a `JsonSchemaScope` (new `final class` in
  `scripts/security/lib/`, loaded by `validate-php-security-data.php`)
  holding the schema being applied, the instance's JSON pointer, the root
  schema and the error list; it also builds member pointers (was
  `escape()`) and renders `<pointer>: <message>` (was `at()`), and its
  `isolated()` scopes replace `validateAt()`'s fresh list (now
  `violations()`). `check()` → `apply()`, the original keyword `match` with
  each multi-keyword arm's list named (`OBJECT_KEYWORDS`, `ARRAY_KEYWORDS`,
  `STRING_KEYWORDS`, `NUMBER_KEYWORDS`, `COMBINATORS`); `object()` through
  one helper per keyword; `array()` / `string()` through `arrayProblem()`
  (with `hasDuplicates()`) / `stringProblem()`; `isType()` through
  `isNumber()` / `isInteger()`. `PhpCveParsers::normalizeRange()` → `parseRanges()`,
  `byMinor()`; `splitByMinor()` → `firstOperator()`;
  `UpdatePhpCveDb::mergeAdvisory()` → `advisoryEntry()`, `advisoryScore()`,
  `advisoryAffected()`; `mergeChangelog()` → `changelogSubjects()`,
  `changelogPairs()`, `changelogEntry()`; `finish()` → `applyScore()`,
  `applyCuration()`, `typeAndClassification()`, `ordered()`; `main()` → `loadCuration()`;
  `UpdatePhpLifetimes::main()` → `fetchSnapshots()`;
  `ValidatePhpSecurityData::cveRules()` → `duplicateIdRules()`,
  `isOutOfOrder()`; `rangeRules()` → `oneRangeRules()`, `emptyRangeBounds()`.

### Budgets (recomputed for this repo)

| file | value | basis |
|---|---|---|
| `coverage-budgets.json` | functions 83 / lines 95 | floor(observed 83.41 / 95.99) on the full suite (pcov) over every module except the just-started `src/Cli` + `src/Fleet` (0 % — no tests yet; with them the total is 75.15 / 87.51) |
| `file-size-budgets.json` | threshold 650, no grandfathered files | toolkit rule ceil(565/50)·50+50; max = `src/Standards/Drift.php` |
| `debt-markers-budget.json` | allowlist `[]` | no untracked markers in `src/`, `scripts/`, `tests/` |
| `trellis.yaml` `policy.budgets` | `duplication.density.production` ≤ 0.03 | canonical jscpd threshold |

### Security hardening (2026-12, untrusted pull requests audited in CI)

- `publish.yml` is two jobs: `verify` (`contents: read`, no persisted
  checkout credentials) installs and runs lint/analyse/test; `release`
  (`needs: verify`, `contents: write`) installs nothing and runs no PHP:
  VERSION is read from `src/Version.php` with `sed` and must match
  `^[0-9]+\.[0-9]+\.[0-9]+$`, `${{ }}` values reach scripts through `env:`,
  and `GH_TOKEN` is set only on the tag push (an `http.extraheader` for that
  one `git push`) and the `gh release create` step.
- Every action is pinned to a full commit SHA with its version as a comment
  (Dependabot's `github-actions` entry keeps them current); `ci.yml` has
  `permissions: contents: read`, `auto-merge.yml` `permissions: {}` (it acts
  through the App token), `update-php-security-data.yml` `contents: read`
  (the PR is pushed by create-pull-request with the App token, which sets
  its own credential), and every checkout has `persist-credentials: false`.
- `update-php-security-data.yml` writes the summary to `$GITHUB_OUTPUT` after
  validation, under a random heredoc delimiter; `update-php-cve-db.php`
  refuses any added/needs-curation id that is not a schema CVE/GHSA id
  before writing or printing, refuses a pagination link outside
  `https://api.github.com/`, and `HttpFetch` sends `Authorization` only to
  `https://api.github.com/` and follows no redirect with a credential header.

Tests: `tests/Scripts/WorkflowSecurityTest.php`, `UpdatePhpCveDbTest`.

## 3. No direct peer

- `smoke-provider-tools.ts`, `provider-acceptance.ts` — optional providers
  are phase 2 (conventions §6.7: every provider resolves to `unsupported`).
- `spike-maintainability.ts`, `spike-slop.ts` — research spikes.
- `smoke-package.ts` (`bun pm pack` + run the packed CLI) — needs the CLI;
  the PHP peer would be `composer archive` + run `bin/trellis` from the
  archive. Pending the CLI wave.
- Biome complexity overrides (`report-quality-metrics` rows) — no
  PHP-CS-Fixer equivalent; complexity is measured by trellis-php itself.
- `.mulch/`, `.seeds/`, `.warren/`, canopy steps in the Claude commands —
  excluded by the owner.

## 4. Tests

Every upstream `scripts/*.test.ts` for a ported script has a Pest peer in
`tests/Scripts/` with the same cases; CLI-integration cases spawn the script
with `PHP_BINARY`. Adapted cases: Bun `(fail)`/`error TS` signature fixtures →
Pest `FAILED`/`⨯`, PHPStan and PHP-CS-Fixer lines; Bun coverage-table
fixtures → Clover documents; lcov fixtures → Clover project metrics;
`bun run scripts/foo.ts` exclusion → Composer built-in commands. Dropped:
`countComplexityOverrides` cases (no peer). Added: repo self-checks (CI
parity of the real workflows, no untracked debt markers, every core gate
defined), `mx-` no longer a tracker, invalid tracker regex,
`COMPOSER_BINARY` command selection, `install-hooks` (temp `git init`), the
canonical pre-commit hook, and `ScriptSupport` helpers.

## 5. Open items

- `check:agents` fails until `AGENTS.md` exists (docs wave); review the
  known-missing list then.
- `lint` / `analyse` currently fail only on the CLI/SDK/fleet wave's
  in-progress files (`tests/Cli/Support/Cli.php`; PHPStan level 8 in
  `src/Cli`, `src/Client`, `src/Fleet`) — that wave owns the fix.
- Ratchet PHPStan to level 9 (canonical) — ~900 `mixed` findings, mostly
  Contract / Compare / Metrics / Report.
- `scripts/hooks/pre-commit` must be committed executable
  (`git add --chmod=+x scripts/hooks/pre-commit`; Windows cannot set the bit
  on disk).
- Canon follow-ups for the Standards package: summary steps and explicit
  `pdo_sqlite` in `ci.yml` (§2).
- The release workflow tags the first push to `main` whose VERSION
  (`1.0.0`) is untagged and matches the newest CHANGELOG.md release
  heading.
- The coverage floors were set while the CLI/SDK/fleet wave was starting;
  new untested code there will trip `check:coverage` (by design).
- `smoke:package` port after the CLI lands.
