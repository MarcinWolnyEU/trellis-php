# Parity: compare + store + history (upstream `src/compare/`, `src/store/`, `src/history/`)

Package: baseline comparison and failure policies over saved §6.4 report
artifacts, the append-only SQLite audit history, and the `trellis report`
history dashboard. Upstream: trellis @ `5dc9442` (0.3.0). Paths:
`src/Compare/**`, `src/Store/**` (incl. `migrations/`), `src/History/**`,
`tests/Compare/**`, `tests/Store/**`, `tests/History/**`, this file. Design
authority: upstream `SPEC.md` §3.5, §9, §10, §11, §16.3, §16.6 and
`docs/hotspot-identity.md`; PHP semantics: `docs/porting/conventions.md`.

Upstream rules kept unchanged: per-basis compatibility (scored basis gates
score/metric/finding deltas and fails closed; evidence basis per provider,
independent in both directions); every compatibility code and message,
including the historical-schema handling (1.0.0 ↔ 1.1.0 `schema-span`
caveat, any pairing with 1.2.0 refused, unreadable versions a defensive
refusal with no evidence) and the analyzer/scoring-version refusals;
conservative finding matching (scoped identities pair 1:1 only, ambiguity
and unknown identity versions never pair, kind+path fallback for
historical findings, n:m groups stay resolved+new); the five policy
families with their reason codes, independence and baseline blockers; the
provider-evidence routes (never a fabricated zero, longest provider-id
match); history selection reusing the scored-basis verdict over the stored
JSON (foreign/corrupt rows never compatible); the dashboard projection and
both renderers. Load/config/store failures are operational errors (exit 1
class); policy failures are structured results.

## 1. File map

| upstream | trellis-php |
|---|---|
| `src/compare/index.ts`, `src/store/index.ts`, `src/history/index.ts` | — (barrels; autoload) |
| `src/compare/load.ts` | `src/Compare/Load.php` (`loadReportArtifact`), `src/Compare/ReportArtifactError.php` |
| `src/compare/compare.ts` | `src/Compare/Compare.php` (`compareReports`) |
| `src/compare/compatibility.ts` | `src/Compare/Compatibility.php` (`assessScoredBasis`, `ISSUE_CODES`) |
| `src/compare/diff.ts` | `src/Compare/Diff.php` (`metricSide`, `compareFindings`, `compareMetricRecords`, `compareMetricValues`, `compareMetrics`) |
| `src/compare/evidence.ts` | `src/Compare/Evidence.php` (`compareEvidence`, `producerSemanticsDifferences`, `ISSUE_CODES`, `PROVIDER_STATUSES`) |
| `src/compare/policy.ts` | `src/Compare/Policy.php` (`assessPolicy`, `POLICY_KINDS`, `REASON_CODES`) |
| `src/compare/policy-evidence.ts` | `src/Compare/PolicyEvidence.php` (`supportedProviderAnalysisIds`, `isProviderEvidenceId`, `assessEvidenceRequirement`, `assessProviderEvidenceBudget`, `assessProviderNewFindings`, `locationsMessage`, `REASON_CODES`) |
| `src/compare/run.ts` | `src/Compare/Run.php` (`runComparison`) |
| `src/compare/fixtures.ts` (test-only) | `tests/Compare/Fixtures/CompareFixtures.php` (+ `rooted`, `delta`, `provider` helpers) |
| `src/store/store.ts` | `src/Store/Store.php` (`openStore`, `resolveDbPath`, `assertSqliteAvailable`, `close`, delegating history methods), `src/Store/StoreError.php` (new) |
| `src/store/migrate.ts` | `src/Store/Migrate.php` (`migrate`), `src/Store/MigrationError.php` |
| `src/store/migrations/0002-audit-runs.sql` | `src/Store/migrations/0002-audit-runs.sql` (verbatim copy) |
| `src/store/audit-store.ts` | `src/Store/AuditStore.php` (`auditStore`, `repoIdentity`, `storedAuditReport`, the instance history operations; `report_json` via `Trellis\Report\AuditJson::renderAuditJson()`) |
| `src/store/compatible-runs.ts` | `src/Store/CompatibleRuns.php` (`decodedStoredReport`, `scoredBasisCompatible`) |
| `src/history/dashboard.ts` | `src/History/Dashboard.php` (`buildHistory`) |
| `src/history/render.ts` | `src/History/Render.php` (`renderHistoryTerminal`, `renderHistoryMarkdown`) |
| `src/history/run.ts` | `src/History/Run.php` (`buildReport`) |
| `src/compare/compare.test.ts` | `tests/Compare/CompareTest.php` |
| `src/compare/compatibility.test.ts` | `tests/Compare/CompatibilityTest.php` |
| `src/compare/evidence.test.ts` | `tests/Compare/EvidenceTest.php` |
| `src/compare/hotspot-identity.test.ts` | `tests/Compare/HotspotIdentityTest.php` |
| `src/compare/load.test.ts` | `tests/Compare/LoadTest.php` |
| `src/compare/policy.test.ts` | `tests/Compare/PolicyTest.php` |
| `src/compare/policy-evidence.test.ts` | `tests/Compare/PolicyEvidenceTest.php` |
| `src/compare/run.test.ts` | `tests/Compare/RunTest.php` |
| (local `baseReport`/`finding`/`config`/`policy` of compare/policy tests) | `tests/Compare/Fixtures/LegacyReports.php` |
| (`report/audit-fixtures.ts` `auditFixture("clean"/"sloppy")`) | `tests/Compare/Fixtures/ArtifactFixtures.php` (schema-validated stand-ins, see §4) |
| `src/store/store.test.ts` | `tests/Store/StoreTest.php` |
| `src/store/repo-identity.test.ts` | `tests/Store/RepoIdentityTest.php` |
| `src/store/audit-store.test.ts` | `tests/Store/AuditStoreTest.php` |
| `src/store/audit-history.test.ts` | `tests/Store/AuditHistoryTest.php` |
| `src/store/audit-history-storage.test.ts` | `tests/Store/AuditHistoryStorageTest.php` |
| (local `makeAuditReport` / raw-row inserts of store + history tests) | `tests/Store/Fixtures/StoreFixtures.php` |
| `src/history/dashboard.test.ts` | `tests/History/DashboardTest.php` |
| `src/history/render.test.ts` + `__snapshots__/render.test.ts.snap` | `tests/History/RenderTest.php` + `tests/History/__golden__/render-terminal.txt`, `render-markdown.md` |

### Public API (PHP)

- `Load::loadReportArtifact(string $path): array` — parsed §6.4 report; throws `ReportArtifactError` (`->path`, message `<path>: <reason>`).
- `Compare::compareReports(array $baseline, array $current, array $options = []): array` — `ReportComparison`: `{compatibility, evidence}` or `{compatibility, evidence, score, metrics, findings}`; `$options` = `{baselineConfig?, currentConfig?}`.
- `Compatibility::assessScoredBasis(...)` → `{comparable, issues, caveats}`; `Evidence::compareEvidence(...)` → `{providers: [{providerId, status, baseline: {state, scoring}, current, reasons, caveats, metrics?, findings?}]}`.
- `Diff::compareFindings(list, list)` → `{new, resolved, persistent: [{baseline, current, lineShift}]}`; `Diff::compareMetrics(report, report)` → `[{id, baseline: {state, value?}|null, current, delta?}]`.
- `Policy::assessPolicy(array $report, array $policy, array $options = []): array` — `{failed, results: [{policy, subject?, status, reasons: [{code, message}]}]}`; `$options` = `{baseline?, compare?}`.
- `Run::runComparison(string $baselinePath, string $currentPath, array $opts = []): array` — `{baseline, current, comparison, policy|null}`; `$opts` = `{config?, configPath?}` (at most one).
- `Store::openStore(?string $dbPath = null): Store`, `Store::resolveDbPath(?string)`, `$store->insertAuditRun(report): int`, `latestAuditRun(identity): ?array`, `auditRuns(identity, ?since): list`, `compatibleAuditRuns(identity, reference, ?since)`, `latestCompatibleRun(identity, reference)`, `sloppinessTrend(identity, reference, ?since)`, `auditRepos(): list<string>`, `close()`.
- `AuditStore::repoIdentity(string $root, ?string $declared = null): string`, `AuditStore::storedAuditReport(array $run): array`, `CompatibleRuns::decodedStoredReport(array $run): ?array`.
- `Dashboard::buildHistory(Store $store, array $opts = []): array` (`HistoryReport` `{scope: {repo, since}, audits: {snapshot, repos}}`), `Render::renderHistoryTerminal/Markdown(array): string`, `History\Run::buildReport(array $opts = []): array` (`{db?, repo?, since?}`).

## 2. Behavioural differences

- **Shapes.** Every TS interface (`ReportComparison`, `MetricDelta`,
  `EvidenceProviderComparison`, `PolicyResult`, `StoredAuditRun`,
  `HistoryReport`, …) is a plain array with upstream's key names and key
  order, documented in the class docblocks. Optional members are absent
  keys (`score`/`metrics`/`findings` on an incompatible comparison,
  `subject`, `delta`, `value`), `null` only where upstream uses `null`
  (`MetricSide|null`, `scoring: null`, `indexDelta`, `policy`, scope
  values). A baseline blocker reused for a `failOnNew` kind keeps
  upstream's spread order `{policy, status, reasons, subject}`, so the JSON
  is byte-identical. String unions became class constants
  (`ISSUE_CODES`, `PROVIDER_STATUSES`, `REASON_CODES`, `POLICY_KINDS`).
- **String ordering** (conventions §3): upstream's `localeCompare` (finding
  order kind/path, coverage-scope fingerprint, analyses order in the
  fixtures, longest-provider-id tie-break) and default `.sort()` are
  `strcmp`. For lowercase ASCII ids this is identical.
- **Mixed-case path order differs from upstream — deliberately.** `strcmp`
  is byte (code-unit) order, while upstream's `localeCompare` uses ICU
  collation (case-insensitive first). Findings in mixed-case paths can
  therefore be listed in a different order than upstream's: `src/Foo.php`
  sorts before `src/bar.php` here, after it upstream. This is a deliberate
  choice: byte order is deterministic and independent of the ICU version and
  locale of the machine. It affects only the order of `new`/`resolved`/
  `persistent` lists (and the first five locations named in a
  `new-finding` message), never which findings are new, resolved or
  persistent.
- **JSON comparisons** (`JSON.stringify(a) === JSON.stringify(b)`) use
  `Json::encode` (compact, unescaped slashes/unicode — the same text);
  option labels normalize integral floats so `50.0` prints `50` as in JS.
  Maps that may arrive as `stdClass` are read as arrays.
- **Numbers in messages** (`index rose 3 points (20 → 23)`, budget values,
  history cells) print via `Num::jsString` (JS `String(number)`).
- **Load errors** keep upstream's wording; the parenthesised cause is PHP's:
  `cannot read report artifact (no such file or directory | illegal
  operation on a directory | permission denied)` instead of Node's
  `ENOENT: …, open '…'`, and `not a JSON document (Syntax error)` (PHP's
  `JsonException` text) instead of V8's `Unexpected token …`.
  `ReportArtifactError` is a `RuntimeException` with a readonly `$path`.
- **`runComparison`** loads the two artifacts sequentially (baseline first)
  instead of `Promise.all` — the same error wins in practice. Passing both
  `config` and `configPath` throws `InvalidArgumentException` (upstream: a
  plain `Error`, same message). Config failures are `ConfigError`.
- **Provider ids and phase 1** (conventions §6.7): requirements, budgets and
  the "supported:" lists use `dead-code-detector, deptrac, jscpd, sonarphp`
  (sorted). No adapter is delivered in phase 1, so every capability records
  `requestState: unsupported`: a **required provider the report does not
  carry fails with `requirement-evidence-unsupported`** citing
  `Capabilities::PHASE1_REASON` (upstream's delivered jscpd /
  dependency-cruiser / knip read `requirement-analysis-unrequested`), and a
  provider budget's missing-value cause reads "not carried by this report —
  its capability resolves to unsupported (…)". The `unrequested` route for a
  not-carried delivered provider is kept and becomes live when an adapter
  flips to `delivered`. The `sonarphp` decision note cites
  `docs/parity/contract.md`, `trellis-db3e`, `trellis-7f5d`. A carried
  `unrequested` entry still reads `requirement-analysis-unrequested`.
- **Storage engine.** `bun:sqlite` → PDO SQLite with `ERRMODE_EXCEPTION`
  and `PRAGMA foreign_keys = ON`; same SQL, same append-only migration
  (`0002-audit-runs.sql` verbatim), same `user_version` gating, one
  transaction per migrate (a failure rolls back and rethrows the driver
  `PDOException`, as bun rethrows its SQLite error). Every SELECT is
  consumed with `fetchAll()` and its cursor closed (bun's `.get()` resets
  the statement), so no read lock lingers to block another writer. The
  index is bound as JS number text into the REAL column (PHP's float→string
  would cut to 14 digits) and read back normalized (`27.0` → `27`); `id` is
  `int`, `partial` a `bool`.
- **Location** (conventions §6.8): `~/.trellis-php/trellis.db` (`HOME`,
  else `USERPROFILE`; neither set ⇒ `StoreError` naming both and
  `TRELLIS_DB`), override env var `TRELLIS_DB` kept (trimmed; blank ignored),
  explicit argument wins, an explicit empty string selects the default
  (upstream's `explicit ?? env` + truthiness), `:memory:` passes through.
  Parent directories are created (`StoreError` if that fails).
- **Missing `ext-pdo_sqlite`** — no upstream peer: `Store::openStore()` calls
  `Store::assertSqliteAvailable()`, which throws an actionable `StoreError`
  ("run history needs the PHP pdo_sqlite extension … enable
  `extension=pdo_sqlite` … or run without --history"). Nothing else in
  these packages touches PDO, so compare/policy work without the extension.
- **Store shape.** Upstream's `AuditStore` interface + `auditStore(db)`
  factory + spread into `Store` became `final class AuditStore` (built by
  `AuditStore::auditStore(PDO)`) and `final class Store` owning the PDO
  handle and delegating the seven history methods; `close()` releases the
  handle (the temp-dir tests prove it on Windows) and a closed store throws
  `LogicException`.
- **`repoIdentity`** hashes the canonical root in POSIX form
  (`Path::resolve` + `realpath`, backslashes → `/`), so one checkout keeps
  one identity across `\`/`/` spellings, symlinks and Windows junctions. On
  Windows the hashed string is `C:/…` where Node hashes `C:\…`, so
  identities differ from upstream's there (POSIX: identical). trellis-php
  keeps its own database directory, so no shared history is affected.
- **`renderAuditJson`**: `insertAuditRun` serializes `report_json` through
  the report package's `Trellis\Report\AuditJson::renderAuditJson()` (the
  port of src/report/audit-json.ts), exactly as upstream; the tests compare
  stored bytes against the same renderer.
- **History rendering** counts column widths in UTF-16 code units (the `Δ`
  header is 1 unit, 2 UTF-8 bytes) and prints numbers as JS; the golden
  files are byte-identical to upstream's snapshot bodies. Scope truthiness
  is JS's (`null`/`""` absent; PHP's falsy `"0"` is a value).
  `History\Run::buildReport()` drops empty `repo`/`since` like upstream's
  truthy spreads.

### Complexity refactor (2026-11-27, sloppiness < 10)

Behaviour unchanged (statuses, reason codes, messages and their order):

- `PolicyEvidence::assessProviderEvidenceBudget()` → private
  `emittedMetric()`, `budgetVerdict()` and `missingValueResult()`.
- `Evidence::compareProvider()` → `absentResult()` and `stateGapIssues()`;
  `Evidence::producerSemanticsDifferences()` → `providerIdentityDiffers()`.
- `Policy::assessRegression()` → `regressionReasons()`;
  `Policy::assessBaselinePolicies()` → `assessFailOnNew()`.

### Security hardening (2026-12, untrusted pull requests audited in CI)

Deliberate deviations from upstream; the threat is a stranger's pull
request audited in CI.

- **A budget over an unmeasured metric fails closed.** Upstream's
  `assessBudget` marks a budget over a metric without a value `skipped`,
  which never fails: one file that exhausts the duplication work cap made
  every `duplication.*.production` metric `incomplete` and disabled every
  budget over them (a gate bypass). `Policy::assessBudget()` now fails with
  `budget-metric-unevaluable` ("… the budget fails closed") when the metric
  is `incomplete` or `unsupported`; a `not-applicable` metric (nothing in
  scope to measure) is still `skipped`. Tests: `PolicyTest` "fails closed
  on a budget over an incomplete metric without a value" and its neighbours.
- **`repoIdentity` no longer reads the audited manifest.** Upstream labels
  the identity `<package name>#<hash>`; a pull request that renamed the
  package started a new history with no baseline. The identity is now
  `<canonical root basename>#<sha256(canonical root)[:12]>` and
  `repoIdentity()` takes the root only. Migration `0003-repo-identity-label.sql`
  relabels the rows written before (label = basename of the stored
  `repo_root`, hash kept), so existing histories keep their baseline; a
  checkout first recorded through a symlinked spelling whose basename
  differs from the real directory's starts a new series. Tests:
  `AuditStoreTest` "a pull request renaming the package keeps its
  baseline", `AuditHistoryStorageTest` (a 0002-era database migrates to 3).
- **The history directory is created `0700`** (upstream: default mode), as
  the database holds full reports.
- **History Markdown** renders the repository identity as a code span
  fenced longer than its longest backtick run (`Untrusted::codeSpan()`;
  upstream wraps it in single backticks and escapes only `|`), and both
  history views pass every string through `Untrusted::visible()`.

## 3. No direct peer

- TypeScript types/interfaces and `index.ts` barrels — documented array
  shapes and autoload.
- `bun:sqlite` `Database`/statements — PDO. `StoreError` and
  `Store::assertSqliteAvailable()` are new (ext-pdo_sqlite is optional in
  PHP, conventions §6.8).
- `resolveAbsence`/`resolveGaps` (evidence.ts) are inlined in
  `Evidence::compareProvider()` with identical branches; the bounded
  new-finding message formatting duplicated in policy.ts and
  policy-evidence.ts is one public `PolicyEvidence::locationsMessage()`.
- `Promise`-based I/O is synchronous.

## 4. Tests

Every upstream test of `compare/*.test.ts`, `store/*.test.ts` and
`history/*.test.ts` is ported (`vendor/bin/pest tests/Compare tests/Store
tests/History`: 172 passed). Fixture content is PHP (`src/A.php`,
`src/CycA.php`, parser `trellis.php-parser` 5.9.0, diagnostics "php parser
unavailable"), provider ids are trellis-php's (`unavailableKnip` →
an unavailable `dead-code-detector` entry). Adapted:

- **load.test / run.test** audit upstream's clean/sloppy render fixtures
  through the audit core (another package). They use
  `ArtifactFixtures::clean()/sloppy()`: schema-1.2.0 reports with the same
  native analyzer set over different workspaces (index 0 vs 37, an
  `import-cycle` and an identified `complexity.hotspot`), saved through the
  canonical renderer — every assertion is kept.
- **hotspot-identity.test** — the three pure cases are direct ports; the six
  audit-backed controls (shifted alpha/beta, added gamma, replacement,
  `B::run` vs `A::run`, CC increase, anonymous callbacks) audit real PHP
  sources through the audit core (`Audit::auditWorkspace` over a temp
  `a.php`: `function alpha(int $n)`, `class A { public function run(…) }`,
  `array_map(function ($n) {…}, $values)` — conventions §6.2) and assert
  upstream's counts, the `[1, 1]` hotspot line shifts, the CC delta of 1 and
  the `ambiguous`/`anonymous` identity. PHP's duplication engine also reports
  the identical alpha/beta (A/B) bodies as a clone group; as upstream, only
  `complexity.hotspot` entries are counted.
- **policy-evidence.test** — phase-1 capability adaptations (§2): the
  delivered-knip case is replaced by a carried-`unrequested` entry (code
  `requirement-analysis-unrequested`) plus a not-carried
  `dead-code-detector` (`requirement-evidence-unsupported` with the phase-1
  reason); `sonarjs` → `sonarphp`; the pre-provider `knip` case → `deptrac`
  (unsupported); "required + missing budget" expects
  `requirement-evidence-unsupported` beside `budget-evidence-missing`. The
  three exit-contract cases run through the audit service as upstream
  (`Audit\Run::runWorkspaceAudit` over the clean render fixture with a
  `--config` file: unmet `requireEvidence: [jscpd]` ⇒ index 0, policy failed,
  `requirement-evidence-unsupported`; invalid `requireEvidence` ⇒
  `ConfigError` naming `policy.requireEvidence`, an operational class;
  `maxIndex` only ⇒ clean, results `[max-index]`), each beside the exit
  status of the same `php bin/trellis audit --config` process (2 / 1 / 0);
  and again through `Run::runComparison()` with the same configs.
- **audit-store.test** "the audit core runs with no store at all, and its
  report persists only on demand" — ported whole: the real core audits a
  seeded `fixture/nopersist` workspace with no store and leaves its bytes
  unchanged (`Snapshot::files`); a store the caller opens records nothing
  until the explicit insert, and the stored report round-trips equal.
- **store.test** default-path assertion reads `.trellis-php/trellis.db`.
- **repo-identity.test** symlink case: falls back to a directory junction
  (`mklink /J`) when an unprivileged Windows user cannot create symlinks;
  skipped only if neither is possible.
- **render.test** snapshots → golden files (`TRELLIS_UPDATE_HISTORY_GOLDEN=1`
  rewrites them); reviewed byte-for-byte against
  `__snapshots__/render.test.ts.snap` before committing.

Additions: exact-message assertions (compatibility, evidence, policy,
load), the defensive unreadable-schema refusal, budget ordering, longest
provider-id routing, a preloaded `config` in `runComparison` (parsed, and
raw: a plain array is validated and defaulted like the same `trellis.yaml`,
an invalid one is a `ConfigError` — integration fix, see audit.md §4), directory
artifact path, `TRELLIS_DB` trimming/blank/explicit-empty, HOME/USERPROFILE
resolution, missing-pdo_sqlite error, parent-directory creation, closed
store, user_version = 2, fractional index round-trip, invalid report
rejected before writing, `StoredAuditRun`/trend/run-point key order,
`buildReport` wiring and handle release, scope line/trend collapsing and
markdown pipe escaping.

## 5. Open items

- **Audit-backed integration**: done (§4) — the hotspot-identity controls,
  the audit-service exit contract and the stateless-audit test run on the
  real core. `load.test`/`run.test` still read the schema-1.2.0
  `ArtifactFixtures` stand-ins rather than `auditFixture` reports (every
  assertion holds either way; switching them is optional).
- **Renderers**: the comparison renderers (`src/Report`) consume
  `Compare::compareReports()` / `Run::runComparison()` output in the shapes
  above.
- **CLI wiring** (`trellis compare`, `trellis report`, `--history`): map
  `ReportArtifactError`, `ConfigError`, `StoreError`, `MigrationError` and
  `PDOException` to exit 1; a failed policy or an incomparable pair to
  exit 2.
- When a provider adapter is delivered (capabilities flip to `delivered`),
  restore upstream's `requirement-analysis-unrequested` expectations for
  that provider in `PolicyEvidenceTest`.
