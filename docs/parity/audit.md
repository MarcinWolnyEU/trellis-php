# Parity: analysis registry + audit core (the deterministic pipeline)

Package: the native analyzer registry with its provenance wrappers (peer of
upstream `src/analysis/`) and the deterministic audit core, its report
assembly, progress events, phase-1 provider seam and the audit run service
(peer of upstream `src/audit/`), plus the render-fixture repositories
(peer of `src/report/audit-fixtures.ts`). Upstream: trellis @ `5dc9442`
(0.3.0). Paths: `src/Analysis/**`, `src/Audit/**`, `tests/Analysis/**`,
`tests/Audit/**` (incl. `tests/Audit/Fixtures/`), this file. Design
authority: upstream `SPEC.md` §1, §3, §4, §6.4, §7, §8, §9, §10, §12 (the
"Landed, trellis-9a88" note), §16.2–§16.5; PHP semantics:
`docs/porting/conventions.md`.

## 1. File map

| upstream | trellis-php |
|---|---|
| `src/analysis/index.ts`, `src/audit/index.ts` | — (barrels; autoload) |
| `src/analysis/provenance.ts` | `src/Analysis/Provenance.php` (`MEASURED_SOURCE_SETS`, `ALL_SOURCE_SETS`, `SHARED_PARSE_ENGINE`, new `PHP_VERSION_OPTION`, `nativeAnalyzerIdentity`, `contentFingerprint`, `nativeScope`, `nativeAnalysisIdentity`), `src/Analysis/NativeScope.php` (the `NativeScope`/`NativeScopeOutcome` pair) |
| `src/analysis/registry.ts` | `src/Analysis/Registry.php` (`buildNativeRegistry`, `scoringCatalogMetricIds`, `requiredForScoring`), `src/Analysis/NativeRegistry.php` (the `NativeRegistry` interface: `analyzers`, `get`, `has`, `ordered`) |
| `src/analysis/native.ts` | `src/Analysis/Native.php` (`NATIVE_ANALYZER_IDS`, `DUPLICATION_NATIVE_OPTIONS`, `nativeRegistry()` = `NATIVE_REGISTRY`, `nativeScoringRequiredIds`, `runComplexityAnalysis`, `runDuplicationAnalysis`, `runDependencyGraphAnalysis`, `runImportCycleAnalysis`, `runSafeguardInspection`), `src/Analysis/NativeAnalysisRun.php`, `src/Analysis/NativeInspectionRun.php` |
| `src/analysis/result.ts` | `src/Analysis/Result.php` (`toContractResult`; product shapes documented) |
| `src/audit/audit.ts` | `src/Audit/Audit.php` (`auditWorkspace`, `measureAnalyses`, `selectedMeasuredAnalyzers`, `measuredAnalysisEvidence`) |
| `src/audit/assemble.ts` | `src/Audit/Assemble.php` (`collectMetrics`, `orderFindings`, `reportCoverage`, `assembleReport`) |
| `src/audit/progress.ts` | `src/Audit/Progress.php` (`ANALYZER_IDS`, new `PHASES`, `analyzerProgressId`; event shapes documented) |
| `src/audit/providers.ts` | `src/Audit/Providers.php` (`providerExecutionPlan`, `measuredSelection`, `undeliveredProviderEvidence`, `runProviderAnalyses`) |
| `src/audit/run.ts` | `src/Audit/Run.php` (`runWorkspaceAudit`), `src/Audit/AuditRunError.php` |
| `src/audit/provider-fixtures.ts` | `tests/Audit/Fixtures/ProviderFixtures.php` (phase-1 subset, see §3) |
| `src/report/audit-fixtures.ts` | `tests/Audit/Fixtures/AuditFixtures.php`, `tests/Audit/Fixtures/FixtureReport.php` |
| (local `fakeSource`/`fakeFile`/`fakeSyntax`/`metric`/`finding`/`requiredMetrics` of the assemble tests) | `tests/Audit/Fixtures/Fakes.php` |
| (local `tree()` of `audit.test.ts`, `snapshot()` of `offline.test.ts`) | `tests/Audit/Fixtures/Snapshot.php` |
| `src/analysis/registry.test.ts` | `tests/Analysis/RegistryTest.php` |
| `src/analysis/native.test.ts` | `tests/Analysis/NativeTest.php` |
| `src/analysis/result.test.ts` | `tests/Analysis/ResultTest.php` |
| `src/audit/assemble.test.ts` | `tests/Audit/AssembleTest.php` |
| `src/audit/assemble-evidence.test.ts` | `tests/Audit/AssembleEvidenceTest.php` |
| `src/audit/audit.test.ts` | `tests/Audit/AuditTest.php` |
| `src/audit/orchestration.test.ts` | `tests/Audit/OrchestrationTest.php` |
| `src/audit/offline.test.ts` | `tests/Audit/OfflineTest.php` |
| `src/audit/run.test.ts` | `tests/Audit/RunTest.php` |
| `src/audit/providers.test.ts` | `tests/Audit/ProvidersTest.php` (phase-1 cases) |
| `src/audit/provider-policy.test.ts` | `tests/Audit/ProviderPolicyTest.php` (phase-1 cases) |
| — | `tests/Audit/AuditFixturesTest.php` (pins the five render fixtures) |
| `src/audit/cross-provider.test.ts`, `src/audit/providers-knip.test.ts` | deferred (§4) |

### Public API (PHP)

- `Run::runWorkspaceAudit(string $root, array $opts = []): array` — options
  `{config?, configPath?, baselinePath?, history?: bool, db?: string,
  duplicationBudget?: {maxTokens, maxMatchWork}, onProgress?: callable(array):
  void, now?: DateTimeInterface}`; result `{report, policy: {failed,
  results}, baseline?, historyRunId?: int}`. Order: config (`config`, else
  `configPath`, else root `trellis.yaml`) → explicit baseline loaded up front
  → core → opt-in history (latest compatible stored run read *before* insert)
  → `Policy::assessPolicy(report, config.policy, {baseline?, compare:
  {currentConfig}})`. Throws `AuditRunError` (`db` without `history`; both
  `config` and `configPath`), `ConfigError`, `ReportArtifactError`,
  `StoreError`/`PDOException`; a failed policy is a result.
- `Audit::auditWorkspace(string $root, array $options = []): array` — options
  `{config?, duplicationBudget?, onProgress?, now?}`; returns the
  schema-validated §6.4 report (schema `1.2.0`).
  `Audit::measureAnalyses(SourceInventory, SyntaxInventory, {duplicationBudget?, onProgress?}): list<NativeAnalysisRun>`,
  `Audit::selectedMeasuredAnalyzers(): list<registration>`,
  `Audit::measuredAnalysisEvidence(list<NativeAnalysisRun>): list<MeasuredAnalysisEvidence>`.
- `Assemble::collectMetrics`, `orderFindings`, `reportCoverage(SourceInventory, SyntaxInventory)`,
  `assembleReport({source, syntax, analyses, providers?, safeguards}, SloppinessScore, {auditedAt?, durationMs?})`.
- Progress events (plain arrays): `{type: phase, phase}`, `{type:
  source-discovered, files, packages, excluded, unsupported}`, `{type:
  syntax-built, files, functions, diagnostics}`, `{type: analyzer, id,
  index, total}`, `{type: measured, metrics, findings}`, `{type:
  safeguards-inspected, results, findings}`, `{type: scored, index,
  partial}` — 16 events per run regardless of repository size.
- Provider seam: `Providers::providerExecutionPlan(config)` → entries sorted
  by id (`{providerId: dead-code-detector|deptrac, request}`, `{providerId:
  jscpd, mode}`, `{providerId: sonarphp}`);
  `Providers::runProviderAnalyses(root, SourceInventory, config)` → `[]` for
  the default plan, else one `undeliveredProviderEvidence(id)` per entry:
  `{provider: {kind: external, id, toolVersion: 0.0.0, adapterVersion:
  0.0.0, mode: capability-request, options: {}}, state: unsupported, reason:
  <capability reason>[ (deferred by …)]}`.

## 2. Behavioural differences

- **Parser identity.** Native analysis identities record `parser: {engine:
  "trellis.php-parser", version: <installed nikic/php-parser version>}`
  (aligned with `tests/Contract/Fixtures/ReportFixtures`); upstream records
  `trellis.typescript` + `ts.version`. The contract's `version` is a plain
  SemVer, so the PHP grammar the shared parse targeted (host `major.minor`,
  `SyntaxInventory::$phpVersion`; conventions §6.2 "record `PhpVersion` in
  provenance") is appended to every native analysis identity's options as
  `"php-version": "8.3"`. Consequence (intended, the peer of a `ts.version`
  change): a run parsed under another PHP minor version is a different
  measurement — history never selects it as a baseline and evidence
  comparison reports `analysis-options`. A non-SemVer parser version
  (Composer metadata absent) is recorded as `0.0.0-unknown`.
- **Fingerprints** hash the file's exact bytes as read by the shared parse
  (upstream hashes the UTF-8 decoded JS string; identical for valid UTF-8).
- **Registry.** Registrations are plain arrays `{identity, capabilities,
  metrics, requires}`; `NativeRegistry` is a readonly value object whose
  `get()` returns `null` for unknown ids. `NATIVE_REGISTRY` is
  `Native::nativeRegistry()` (validated once, memoized — PHP constants cannot
  hold objects). Declaration errors are `InvalidArgumentException` with
  upstream's messages; core-bug guards (duplicate metric id, unwired measured
  analyzer, unregistered run, unknown progress id, missing graph
  prerequisite, drifted capability table) are `LogicException`. Two PHP-only
  guards of the same kind exist because the Metrics products are partly
  untyped maps: `collectMetrics` rejects a metric without string
  `id`/`state`/`unit` (or with a non-numeric value/numerator/denominator,
  non-string reason, non-map detail), and the duplication wrapper rejects a
  scope without a clone-group list. `NativeAnalysisRun` /
  `NativeInspectionRun` carry a PHPStan `@template-covariant TProduct` (the
  peer of upstream's generic), so the cycle wrapper is typed to take a
  dependency-graph run.
- **Key order.** Results are built in upstream's spread order; the report
  schema rebuilds objects in shape order (zod behaviour, contract parity
  §2), so tests compare parsed values with `toEqual` (as upstream).
- **Clock.** `now` is a `DateTimeInterface`; `run.auditedAt` is
  `toISOString()`-shaped (UTC, milliseconds, `Z`) from any time zone.
  `run.durationMs` is an integer from `hrtime`.
- **Duplication budget order.** With `{maxTokens: 1, maxMatchWork: 1}` the
  PHP engine trips the token ceiling first ("token budget of 1 exceeded (at
  least 2 observed tokens in production, phase input)"); upstream trips
  match-work first because its AST descent is charged before the first leaf
  token. PHP reads php-parser's flat token list (conventions §6.4,
  duplication parity §2). `maxMatchWork: 1` alone yields upstream's
  "match-work budget of 1 exceeded in input". Both are pinned in
  `AuditTest`.
- **Providers (phase 1, conventions §6.7).** No adapter is delivered, so
  every requested PHP provider id — `jscpd`, `deptrac`,
  `dead-code-detector`, `sonarphp` — resolves to the located `unsupported`
  evidence upstream reserves for `sonarjs`, with
  `Capabilities::PHASE1_REASON` (plus the deferral note for `sonarphp`).
  Nothing is staged, launched or written even for a requested provider.
  Requested providers make the evidence area `incomplete` (gap state) without
  touching the score, completeness or `partial`. A provider the capability
  table records as `delivered` while no adapter is wired throws
  `LogicException` (drift).
- **Requirements over provider evidence** (via `Policy`): an unrequested
  required provider fails with `requirement-evidence-unsupported` (its
  capability cannot be requested in phase 1), not upstream's
  `requirement-analysis-unrequested`.
- **Run service.** `AuditRunError` is a `RuntimeException`; a `null` option
  is treated as absent (`db: null` is not an error). The default history DB
  is `~/.trellis-php/trellis.db` (`TRELLIS_DB` override unchanged, store
  parity).
- **Render fixtures.** PHP seed workspaces: `composer.json`
  (`fixture/<kind>` names, PSR-4 `Fixture\` → `src/`), one `final class` per
  `src/*.php` file, imports → static calls (runtime edges), the colocated
  test → `tests/AlphaTest.php`, `.d.ts` → interface in `src/Value.stub.php`,
  the syntax error → `const NOPE = ;`. Report identities are therefore
  `fixture/clean` etc. (upstream `fixture-clean`). The sloppy fixture scores
  54/100 like upstream, with complexity-erosion 26 (as upstream) and
  duplication 17 / import-cycle 11 (two whole-file clones and a 2-of-5-file
  cycle measured over PHP files and lines). "Unresolved import" peers: a literal `require __DIR__ .
  '/Missing.php'` (no manifest) or a missing class under the PSR-4 prefix.
- Complexity refactor (2026-11-27, sloppiness < 10): `Run::runWorkspaceAudit()`
  → private `historyEnabled()` (the `db`-without-history usage error, still
  raised before the configuration is read), `coreOptions()` and
  `policyOptions()`; `Assemble::metricValue()` → `checkOptionalFields()`.
  Behaviour unchanged.

## 3. No direct peer

- `AbortSignal` / `signal` (audit and provider cancellation), staging,
  owned scratch, pinned-tool resolution (`ProviderAnalysisOptions.resolve`)
  and the delivered jscpd / dependency-cruiser / knip adapters: dropped for
  phase 1 (PHP runs synchronously; no provider process exists to cancel).
  `measuredSelection` is kept for the adapters a later phase delivers.
- `provider-fixtures.ts`: `TOOL_AVAILABLE`, `KNIP_TOOL_AVAILABLE`, `TINY_FN`
  have no phase-1 consumer; `CLONE_FN` is `AuditFixtures::cloneClass()`;
  `stagedScratchCount` is kept (always 0 in phase 1).
- Object reference identity (`expect(cycles.result.analysis).toBe(graph…)`):
  PHP arrays are values. Replaced by a doctored-graph-run test proving the
  cycle wrapper copies the run's provenance instead of re-deriving it.
- TypeScript types (`AuditEvent` union, `NativeAnalysisRun<T>` generics,
  `satisfies`): documented array shapes / readonly value objects.

## 4. Tests

Ported: every case of `registry.test.ts`, `native.test.ts`,
`result.test.ts`, `assemble.test.ts`, `assemble-evidence.test.ts`,
`audit.test.ts`, `orchestration.test.ts`, `run.test.ts`, plus the phase-1
cases of `providers.test.ts` and `provider-policy.test.ts`. PHP additions:
parser identity + `php-version` option, all-source-set graph selection,
UTC clock pinning, TypeScript-as-unsupported, PSR-4 unresolved reference,
directory without PHP, provider entries folded by assembly, every PHP
provider id unsupported, drift guard, `measuredSelection`, PHP-grammar
history fragmentation, explicit `--config` priority, progress pass-through,
and `AuditFixturesTest` (the five render fixtures).

Adapted:
- `offline.test.ts` — each guarded child is a PHP process with
  process/network/DNS functions removed (`disable_functions`),
  `allow_url_fopen=0`, empty `PATH`, and HOME/USERPROFILE/TMP/TEMP/TMPDIR/
  TRELLIS_DB inside the snapshotted work dir; hostile `trellis.config.php`,
  composer scripts and a Git hook leave markers if executed. Upstream's
  CLI/SDK/fleet case is ported: `php bin/trellis audit <root> --json`, an SDK
  runner (`Client::audit` + `Client::fleet` over a targets file) and
  `php bin/trellis fleet --targets … --json` all exit 0 with empty stderr,
  measure the same payload, carry no history row, and leave the work dir
  byte-identical. The service-level cases stay: zero footprint for a default
  and a provider-requesting `Run::runWorkspaceAudit`; with `history` the only
  new file is the requested DB; a self-check proves the guard is live.
- `orchestration.test.ts` "stays one code path across core, service and
  CLI" — core, service and a real `php bin/trellis audit --json` process, as
  upstream, plus the SDK (`Client::audit`) and fleet (`Client::fleet`) legs.
- `provider-policy.test.ts` — see §2 (unsupported instead of incomplete /
  unrequested).

Integration fix (a clear bug, no upstream peer — TypeScript callers are
type-checked): `Run::runWorkspaceAudit` used the `config` option verbatim, so
a raw PHP array (e.g. `Client::audit($repo, ['config' => ['policy' => […]]])`)
died with a `TypeError` (absent `source`/`policy` keys). The option now goes
through `Config\Load::parseAuditConfig()` (the same `Config::auditConfig()`
validation and defaults as a loaded `trellis.yaml`; idempotent for a parsed
config) and an invalid one is a `ConfigError` (`invalid config option: <key>:
…`, exit-1 class). `Compare\Run::runComparison` had the same defect and gets
the same fix. Tests: `RunTest` (raw array ≡ the same `--config` file, `[]` ≡
defaults, parsed re-parse, invalid ⇒ `ConfigError`), `ClientTest` (raw SDK
config ⇒ the CLI `--config` run's report, exit 2 and reason) and
`Compare/RunTest`.

Deferred (no delivered adapter):
- `providers.test.ts`: real-binary jscpd (advisory entry, deterministic
  fold, below-threshold incomplete), unresolvable / incompatible pin,
  staging failure, cancellation, real-binary dependency-cruiser and its
  unresolvable pin — no delivered adapter.
- `provider-policy.test.ts` "a required jscpd analysis that runs
  incomplete" — real binary.
- `providers-knip.test.ts`, `cross-provider.test.ts` — knip /
  cross-provider adapters (dead-code-detector, deptrac, jscpd) not
  delivered.

Result: `vendor/bin/pest tests/Analysis tests/Audit` — 134 passed (633
assertions). PHPStan 2.3 at the repo's level 8 over `src/Analysis`
and `src/Audit`: no errors (level 9: 59 `mixed` findings, like the rest of
the repo).

### End-to-end (this machine: Windows 11, XAMPP PHP 8.3, php-parser 5.9.0)

`runWorkspaceAudit` + `AuditTerminal::renderAuditTerminal`, one PHP process
per target; ms = wall clock of the run, MB = `memory_get_peak_usage(true)`.

| target | prod/test files | index | completeness | ms | MB |
|---|---|---|---|---|---|
| onnxruntime-php | 12 / 5 | 35 | complete | 365 | 18 |
| slop-scoring/php | 43 / 19 | 30 | complete | 1169 | 46 |
| trellis-php (excl. `corpus/**`, 60 files) | 172 / 130 | 49 | complete | 6427 | 258 |
| corpus clean-small | 2 / 1 | 0 | complete | 99 | 8 |
| corpus clone-base → clone-removed | | 16 → 0 | complete | ~100 | 8 |
| corpus branch-base → branch-grown | | 0 → 26 | complete | ~100 | 8 |
| corpus acyclic → cyclic | | 0 → 12 | complete | ~95 | 8 |
| corpus dilution-base → dilution-grown | | 42 → 42 | complete | ~120 | 8–10 |
| corpus test-separation | | 0 | complete | 124 | 8 |
| corpus incomplete-parse | | 100 | incomplete (partial) | 94 | 8 |

Self-audit phase split: parse 2.8 s, complexity 1.2 s, duplication 1.1 s,
discover 0.7 s, graph 0.5 s. Every `corpus/manifest.json` check holds
(clean-small 0/complete; test-separation; incomplete-parse partial, 100,
`complexity.functions.production` incomplete) and every pair moves in the
expected direction with its index delta in range; all runs are within the
manifest budgets.

## 5. Open items

- **CLI/SDK wave:** done — the CLI and SDK fold `Run::runWorkspaceAudit`,
  and `OfflineTest`/`OrchestrationTest` cover the CLI, SDK and fleet paths.
- **Report package:** done — `tests/Report` reads `AuditFixtures::auditFixture()`
  reports (see report.md §4).
- **Compare/store package:** done — the audit-backed integration runs on the
  real core (see compare-store-history.md §4).
- **Tooling:** `phpstan.neon` (not owned here) temporarily excludes
  `src/Audit` and `src/Analysis`; both now pass level 8, so the exclusion
  can be dropped. A precise `DuplicationScope` return type in
  `AnalyzeDuplication` (Metrics) would make the wrapper's scope-group guard
  redundant.
- **Provider adapters:** when one ships, flip its `Capabilities` entry to
  `delivered`, wire it in `Providers::runPlannedEntry()` (staging over
  `measuredSelection`, owned scratch, pinned resolution), and port the
  deferred real-binary, cancellation, knip and cross-provider tests.
