# Parity: CLI + SDK client + fleet (upstream `src/cli/`, `src/client/`, `src/fleet/`)

Package: the thin `trellis` command line on symfony/console, the typed
in-process SDK, and the multi-repo fleet layer, plus the `bin/trellis`
entrypoint and `targets.yaml.example`. Upstream: trellis @ `5dc9442` (0.3.0).
Paths: `src/Cli/**`, `src/Client/**`, `src/Fleet/**`, `bin/trellis`,
`tests/Cli/**`, `tests/Client/**`, `tests/Fleet/**`, `targets.yaml.example`,
this file. Design authority: upstream `SPEC.md` §9 (exit codes), §11 (fleet,
both "Landed" notes), §12 (CLI & SDK surface + landed notes), §13.1
(api>cli>sdk) and `docs/cli-reference.md`; PHP semantics:
`docs/porting/conventions.md`.

The CLI and the SDK are pass-throughs over one core: every command calls
exactly one core service (`Audit\Run::runWorkspaceAudit`,
`Compare\Run::runComparison`, `Fleet\Run::runFleetTargets`,
`History\Run::buildReport`, `Standards\Drift::driftRepo`,
`Standards\Manifest::loadManifest`, `Standards\Brand::checkBrand`,
`Guides\Guides::getGuide`) and only shapes its three output variants
(human / `--json` / `--md`); every SDK method is a direct call to the same
service. The parity suites prove CLI ⇄ SDK ⇄ core deep equality.

## 1. File map

| upstream | trellis-php |
|---|---|
| `src/cli/main.ts` | `src/Cli/Main.php` (`buildProgram`, `run`), `src/Cli/TrellisApplication.php` (the commander `program` peer) |
| `src/cli/output.ts` | `src/Cli/Output.php` (`resolveFormat`, `emit`, `renderFor`, `formatForPath`, `writeReportFile`, `renderError`), `src/Cli/CliError.php`, `src/Cli/FailOnExit.php`, `src/Cli/Rendered.php`, `src/Cli/ExitCodes.php` (`EXIT` + the operational-error mapping) |
| (`process.stdout` / `process.stderr`, `this.optsWithGlobals()`) | `src/Cli/Io.php`, `src/Cli/TrellisCommand.php` (shared command base) |
| `src/cli/audit.ts` | `src/Cli/AuditCommand.php` |
| `src/cli/compare.ts` | `src/Cli/CompareCommand.php` |
| `src/cli/fleet.ts` | `src/Cli/FleetCommand.php` |
| `src/cli/report.ts` | `src/Cli/ReportCommand.php` |
| `src/cli/standards.ts` | `src/Cli/StandardsCommand.php` |
| `src/cli/drift.ts` | `src/Cli/DriftCommand.php` |
| `src/cli/brand.ts` | `src/Cli/BrandCommand.php` |
| `src/cli/guide.ts` | `src/Cli/GuideCommand.php` |
| `src/cli/progress.ts` | `src/Cli/Progress.php` (`createProgressReporter`, `phaseLabel`), `src/Cli/ProgressReporter.php`, `src/Cli/ProgressState.php` |
| `src/cli/provider-flags.ts` | `src/Cli/ProviderFlags.php` (`providerSelectionFromFlags`, `supportedProviderIds`) |
| (no peer) | `src/Cli/Runtime.php` (memory limit, cycle collector) |
| `src/client/index.ts` | `src/Client/Client.php` |
| `src/fleet/targets.ts` | `src/Fleet/Targets.php` (`TARGETS_FILE`, `targetsSchema`, `loadFleet`, `targetDriftOptions`), `src/Fleet/TargetsError.php` (owns `TARGETS_FILE`) |
| `src/fleet/orchestrate.ts` | `src/Fleet/Orchestrate.php` (`runFleet`) |
| `src/fleet/assess.ts` | `src/Fleet/Assess.php` (`assessFleet`) |
| `src/fleet/report.ts` | `src/Fleet/Report.php` (`renderFleetTerminal`, `renderFleetMarkdown`, new `renderFleetJson`) |
| `src/fleet/run.ts` | `src/Fleet/Run.php` (`runFleetTargets`) |
| `src/fleet/index.ts` | — (barrel; autoload) |
| `targets.yaml.example` | `targets.yaml.example` (adapted, §2) |
| (bun shebang of `main.ts`) | `bin/trellis` |
| `src/cli/main.test.ts` | `tests/Cli/MainTest.php` |
| `src/cli/audit.test.ts` | `tests/Cli/AuditTest.php` |
| `src/cli/audit-providers.test.ts` | `tests/Cli/AuditProvidersTest.php` |
| `src/cli/compare.test.ts` | `tests/Cli/CompareTest.php` |
| `src/cli/exit-codes.test.ts` | `tests/Cli/ExitCodesTest.php` |
| `src/cli/fleet.test.ts` | `tests/Cli/FleetTest.php` |
| `src/cli/report.test.ts` | `tests/Cli/ReportTest.php` |
| `src/cli/brand.test.ts` | `tests/Cli/BrandTest.php` |
| `src/cli/guide.test.ts` (CLI half) | `tests/Cli/GuideTest.php` (core half: `tests/Guides/GuidesTest.php`) |
| `src/cli/output.test.ts` | `tests/Cli/OutputTest.php` |
| `src/cli/pipe.test.ts` | `tests/Cli/PipeTest.php` |
| `src/cli/progress.test.ts` | `tests/Cli/ProgressTest.php` |
| `src/cli/provider-flags.test.ts` | `tests/Cli/ProviderFlagsTest.php` |
| (local `runCli()` helpers) | `tests/Cli/Support/Cli.php` (`run` in-process, `spawn` real process) |
| — | `tests/Cli/RuntimeTest.php`, `tests/Cli/SurfaceTest.php` (PHP additions) |
| `src/client/index.test.ts` | `tests/Client/ClientTest.php` |
| `src/client/provider-parity.test.ts` | `tests/Client/ProviderParityTest.php` |
| `src/client/fleet-provider-parity.test.ts` | `tests/Client/FleetProviderParityTest.php` |
| `src/client/hotspot-parity.test.ts` | `tests/Client/HotspotParityTest.php` |
| `src/client/duplication-cutover.test.ts` | `tests/Client/DuplicationCutoverTest.php` |
| `src/client/cross-provider-surfaces.test.ts` | `tests/Client/CrossProviderSurfacesTest.php` |
| (local `withoutRun`/`comparableFleet`/…) | `tests/Client/Support/Parity.php` |
| `src/fleet/targets.test.ts` | `tests/Fleet/TargetsTest.php` |
| `src/fleet/assess.test.ts` | `tests/Fleet/AssessTest.php` |
| `src/fleet/orchestrate.test.ts` | `tests/Fleet/OrchestrateTest.php` |
| `src/fleet/providers.test.ts` | `tests/Fleet/ProvidersTest.php` |
| `src/fleet/report.test.ts` + `__snapshots__/report.test.ts.snap` | `tests/Fleet/ReportTest.php` + `tests/Fleet/__golden__/report-terminal.txt`, `report-markdown.md` (`.gitattributes`: `-text`) |

Commands use a `*Command` suffix (`audit.ts` → `AuditCommand.php`) so they do
not collide with the core classes they call (`Trellis\Audit\Audit`,
`Trellis\Compare\Compare`, …).

### Command and flag table (upstream → PHP)

Global options on every command: `--json` (machine-readable JSON), `--md`
(markdown report; both at once → exit 1 `choose at most one of --json or
--md`), `-h|--help`, `-V|--version`.

| upstream | trellis-php | notes |
|---|---|---|
| `trellis --version` | same | prints the bare `Trellis\Version::VERSION` |
| `trellis --help` | same (also `trellis`, `trellis list`) | the command list under the program description |
| `audit <path>` | `audit <path>` | |
| `  --out <file>` | `--out <file>` | `.json`/`.md` inferred, `--json`/`--md` override; parent dir checked before the audit; stderr `trellis: report written to <file>` unless `--quiet` |
| `  --baseline <report.json>` | same | unloadable artifact → exit 1 |
| `  --config <file>` | same | |
| `  --history` | same | opt-in persistence, `~/.trellis-php/trellis.db` |
| `  --db <path>` | same | requires `--history` (exit 1 otherwise) |
| `  --provider <id[:mode]>` (repeatable; `jscpd`, `dependency-cruiser`, `knip`, `sonarjs`) | `--provider <id[:mode]>` (repeatable; `jscpd`, `deptrac`, `dead-code-detector`, `sonarphp`) | jscpd needs `:exact\|normalized\|near`; phase 1 → located `unsupported` evidence |
| `  --quiet` / `--verbose` | same | progress on stderr only |
| `compare <baseline.json> <current.json>` | same | incomparable pair → exit 2, report still emitted |
| `  --config <file>` | same | its `policy` block gates the comparison |
| `fleet` | `fleet` | |
| `  --targets <file>` (default `targets.yaml`) | same | |
| `  --history` | same | |
| `  --db <path>` (hidden) | `--db <path>` (listed) | symfony/console 7.4 has no hidden options |
| `report` | `report` | |
| `  --repo <id>` / `--since <date>` | same | |
| `  --db <path>` (hidden) | `--db <path>` (listed) | |
| `drift <repo-path>` | same | default exits 2 when drift is detected |
| `  --canonical <v>` | same | unbundled version → exit 1 |
| `  --fail-on drift\|none` | same | other value → exit 1 `Allowed choices are drift, none.` |
| `standards` | same | |
| `brand <repo-path>` | same | findings reported, exit 0 |
| `  --fail-on findings\|none` | same | `findings` → exit 2 when findings exist |
| `guide <name>` | same | `cleanup`; `--json` → `{name, content}` |

Exit codes: `0` clean; `2` a tripped policy (audit/compare/fleet), an
incomparable compare pair, detected drift, or brand findings under
`--fail-on findings` — the report is on stdout and every reason goes to
stderr as `trellis: <reason>`; `1` operational (nothing on stdout).

### Public API (PHP)

- `Trellis\Cli\Main::run(list<string> $argv, ?Io $io = null): int` (argv[0] is the program name), `Main::buildProgram(Io): TrellisApplication`.
- `Trellis\Client\Client` — static: `audit(string $repoPath, array $opts = [])`
  (`{report, policy, baseline?, historyRunId?}`), `compare(string $baseline,
  string $current, array $opts = [])` (`{baseline, current, comparison,
  policy|null}`), `fleet(string $targetsPath = 'targets.yaml', array $opts =
  [])` (`FleetReport`), `report(array $query = [])` (`HistoryReport`),
  `drift(string $repoPath, array $opts = [])`, `brand(string $repoPath)`,
  `guide(string $name)` (`{name, content}`), `assessPolicy(report, policy,
  options = [])`, `assessFleet(FleetReport)`; constant `GUIDE_NAMES`.
  Request/response shapes are PHPStan aliases on the class
  (`AuditRequest`, `WorkspaceAuditResult`, `CompareRequest`,
  `CompareRunResult`, `FleetRequest`, `FleetReport`, `FleetAssessment`,
  `ReportQuery`, `DriftRequest`, `Guide`), each documented with the core
  service it mirrors (`@see`).
- `Trellis\Fleet\Targets::loadFleet(string $file = 'targets.yaml')` →
  `{defaults, targets: list<{spec, absPath, absConfigPath?}>, baseDir}`;
  `Targets::targetDriftOptions(target, defaults)`; `TargetsError` (`->where`).
- `Trellis\Fleet\Orchestrate::runFleet(fleet, deps = [])` with deps `{audit?,
  drift?, pathExists?, now?, history?, db?}`; `Run::runFleetTargets(path,
  {history?, db?, now?})`; `Assess::assessFleet(report)` → `{failed,
  reasons}`; `Report::renderFleetTerminal/Markdown/Json(report)`.
- `FleetReport` = `{auditedAt, entries, summary: {ok, error, policyFailed}}`;
  entries `{id, path, ok: true, report, policy, drift, driftError,
  previousIndex, indexDelta}` or `{id, path, ok: false, error}` (upstream key
  order).

## 2. Behavioural differences

- **symfony/console instead of commander.** The application's global
  definition is exactly commander's (`--json`, `--md`, `--help`,
  `--version`); symfony's own `--quiet`/`--verbose`/`--ansi`/
  `--no-interaction`/`--silent` globals are removed (a verbosity flag must
  never silence the report) and IO configuration ignores `SHELL_VERBOSITY`.
  Report text is written raw (`OUTPUT_RAW`), never parsed as console markup.
  `--help` without a command lists the commands. Option values render as
  `--out=OUT` in help; the upstream forms (`--provider <id[:mode]>`, …) are
  in the command help text.
- **Usage-error wording** is symfony's: `trellis: The "--x" option does not
  exist.`, `Not enough arguments (missing: "path").`, `Command "x" is not
  defined.` (commander: `error: unknown option '--x'`). Choice options
  (`--fail-on`) are validated by the command with commander's message
  (`option '--fail-on <mode>' argument 'x' is invalid. Allowed choices are
  drift, none.`). All usage errors are exit 1.
- **Help/version line endings**: symfony's `writeln` ends help and version
  lines with `PHP_EOL` (`\r\n` on Windows). Reports, errors and progress
  always use `\n`.
- **Operational-error mapping** (`ExitCodes::OPERATIONAL_ERRORS`):
  `AuditRunError`, `ConfigError`, `ReportArtifactError`, `StoreError`,
  `MigrationError`, `PDOException`, `DriftError`, `ManifestError`,
  `GuideError`, `SchemaError`, `TargetsError` → exit 1. `audit` and
  `compare` wrap every service failure (upstream's catch-all); `report`
  (upstream: no handling, a crash) maps a broken database to exit 1 in the
  caller's format. Any other throwable is `trellis: internal error
  (<class>): <message>`, exit 1 (upstream rethrows; Bun exits 1).
- **JSON error envelope** `{"error": {message, id?, file?}}` on stderr for
  `--json` callers, as upstream.
- **JSON encoding of `{}`.** PHP cannot tell an empty map from an empty
  list, so the audit report is emitted through `AuditJson::renderAuditJson`
  (contract `dump()`), fleet entry reports through the same contract
  (`Fleet\Report::renderFleetJson`, a PHP addition), and comparison findings
  (`new`/`resolved`/`persistent`, also inside provider evidence) through
  `Finding::finding()->dump()` so an empty `facts` map prints `{}`. Drift,
  manifest, brand, guide and history JSON have no empty maps and use
  `Json::pretty`.
- **Lazy variants.** `Rendered` accepts closures, so a run renders only the
  variant it emits (upstream renders all three).
- **Process tuning** (`Runtime`, no upstream peer): `bin/trellis` raises
  `memory_limit` to `2G` unless it is already higher or `-1`;
  `TRELLIS_MEMORY_LIMIT` overrides the value verbatim (an invalid value is
  ignored with a stderr warning). `audit` and `fleet` run their core call
  with the cycle collector disabled (`gc_disable()`, restored and collected
  afterwards). The SDK leaves process state alone. PHP's out-of-memory fatal
  error cannot be caught, so `bin/trellis` installs a shutdown handler
  (`Runtime::installMemoryExhaustionHandler()`) that turns it into an
  operational failure — `Error:`/`Hint:` on stderr (exclude generated/cached
  PHP via `source.exclude`, or raise `TRELLIS_MEMORY_LIMIT`) and exit 1,
  never PHP's 255. Other fatal errors are left untouched.
- **TTY detection**: `stream_isatty(STDERR)` (upstream
  `process.stderr.isTTY`). Progress glyphs (braille spinner, `…`) and the
  `\x1b[K` clear are unchanged.
- **Provider ids** (conventions §6.7): `dead-code-detector`, `deptrac`,
  `jscpd`, `sonarphp`. Every selection resolves to located `unsupported`
  evidence ("adapter not delivered in trellis-php phase 1"). A required but
  unrequested provider therefore fails `requirement-evidence-unsupported`
  ("is not carried and its capability resolves to unsupported"), where
  upstream's delivered jscpd reads `requirement-analysis-unrequested` ("the
  run did not request it"). Phase-1 evidence carries no request mode, so a
  flag overriding a `trellis.yaml` jscpd mode is only observable as the
  merged provider set.
- **Fleet**: `targets.yaml` is parsed with symfony/yaml (js-yaml upstream); a
  read or YAML parse failure is one `targets.yaml: source file not found or
  unreadable` error (as upstream's shared try). Schema issues name the first
  issue path (`targets.yaml [targets.0.path]: …`, `<root>` for the empty
  path). Paths resolve with `Support\Path` (absolute POSIX, `C:/…` on
  Windows). The missing-path guard is `is_dir && is_readable`. `now` is any
  `DateTimeInterface`; `auditedAt` is `toISOString()`-shaped UTC.
- **targets.yaml.example**: generic ids/paths (`billing-api`,
  `trellis-php`, `external-repo`), canonical set `1.0.1` (the shipped PHP
  canon), allowed deltas on `.php-cs-fixer.dist.php` (whole file) and
  `.jscpd.json` (`paths: ["threshold"]`).
- **Brand description** reads "static CLI brand check" (the PHP standard is
  not os-eco's).
- **Report identities** are `fixture/<kind>` (composer names) where upstream
  tests read `fixture-<kind>`.
- **Complexity refactor (2026-11-27, sloppiness < 10).** Behaviour
  unchanged. `CompareCommand::execute()` → private `incompatibilityReasons()`
  and `policyFailureReasons()` (same stderr lines, same order).
  `PhpSecurity\Advisory::adviceLines()` (no upstream peer) →
  `endOfLifeLines()`, `fixLine()` and `endOfSupportWarnings()`. The import
  cycle `Targets` ↔ `TargetsError` is broken at the constant's owner: the
  declaration filename every message names is `TargetsError::TARGETS_FILE`,
  and `Targets::TARGETS_FILE` stays public with the same value as its alias,
  so the dependency runs one way (`Targets` → `TargetsError`).
- **Rector dead-code pass (2026-11-28, `check:rector`).** Behaviour
  unchanged. `Runtime::raiseMemoryLimit()` and
  `installMemoryExhaustionHandler()` read `ini_get('memory_limit')` without
  a `(string)` (a core directive: never `false`), and `Runtime::bytes()`
  returns `ini_parse_quantity()` without an `(int)` (it returns `int`). The
  inline `@var` above the `return` of `ProviderFlags` stays: PHPStan reads it
  (`rector.php` skips that rule).

### Security hardening (2026-12, untrusted pull requests audited in CI)

- `targets.yaml` is at most `Targets::MAX_TARGETS_BYTES` (1 MiB) and is
  parsed with explicit limits (`MAX_YAML_NESTING` 32, `MAX_YAML_ALIASES`
  128); a deeper document is the usual "not found or unreadable" error.
- `Io::out()`/`err()` pass everything through `Untrusted::guardStream()`;
  policy reasons and error messages on stderr pass `Untrusted::visible()`
  (docs/parity/report.md). Fleet notes in Markdown are escaped.
- `audit --out` never writes through a symbolic link:
  `Output::writeReportFile()` refuses a target that is a link (dangling or
  not), and `AuditCommand` refuses, before the audit runs, a target named
  inside the audited workspace whose directory resolves outside it (a
  committed directory link). Upstream writes wherever the path leads.

## 3. No direct peer

- `commander`'s `exitOverride`, `CommanderError`, hidden options
  (`Option.hideHelp()`) — symfony exceptions mapped in `Main`; `--db` is
  listed in help.
- `import.meta.main` / the Bun shebang — `bin/trellis`: Composer autoload
  discovery (`$GLOBALS['_composer_autoload_path']` of Composer ≥ 2.2 bin
  proxies, the checkout's `vendor/autoload.php`, or
  `vendor/<vendor>/<pkg>/bin/../../../autoload.php`), then the memory
  raise, then `Main::run($argv)`. Works as `php bin/trellis` and through
  `vendor/bin/trellis` (verified with a simulated Composer proxy layout).
- TypeScript re-exports (`export { AuditRunError, GuideError, GUIDE_NAMES,
  assessPolicy, assessFleet }`, `export type {…}`) — PHP has no re-exports:
  the errors are the core classes, `Client::GUIDE_NAMES` aliases the core
  constant, `assessPolicy`/`assessFleet` delegate, and the types are PHPStan
  aliases.
- `Promise`/`async` — synchronous PHP.

## 4. Tests

`vendor/bin/pest tests/Cli tests/Client tests/Fleet`: 220 passed (1085
assertions); full suite 1749 passed, 3 skipped (the opt-in smoke-package
end-to-end case, two in other packages). CLI cases
run in-process (`Main::run` over buffered streams, env and cwd set and
restored) unless the property is process-level — exit statuses
(`ExitCodesTest`, part of `MainTest`), the guide's no-write guarantee with an
empty `PATH` and HOME (`GuideTest`), the slow-reader drain of a 1.5 MB report
(`PipeTest`), the memory limit (`RuntimeTest`) and the SDK ⇄ CLI parity
suites, which spawn `php bin/trellis` with `proc_open` (argument vector, no
shell; stdout/stderr through temp files).

Ported with adaptations:

- PHP fixtures throughout (render fixtures, `ProviderFixtures::seedClonePair`,
  `DuplicationFixtures::repeatedSource` — 229 tokens/27 lines per copy, 1080
  duplicated lines over 40 files; hotspots as PHP functions/methods/closures).
- `pipe.test`: 300 literal `require`s of missing files with 1500-character
  names (the peer of 300 unresolvable imports).
- `hotspot-parity` "identified and ambiguous provenance": states are read
  from `complexity.hotspot` findings only — PHP's duplication engine also
  reports the two identical bodies as a clone group.
- Phase-1 provider cases (`audit-providers`, `provider-parity`,
  `fleet-provider-parity`, `fleet/providers`, `cross-provider-surfaces`):
  upstream's complete-jscpd cases are ported with located `unsupported`
  evidence; required-evidence cases expect `requirement-evidence-unsupported`
  (§2). `cross-provider-surfaces` selects all four PHP providers.
- `fleet/report.test` snapshots → golden files, **byte-identical** to
  upstream's snapshot bodies (the PHP clean/sloppy fixtures score 0 and 54
  with 0 and 4 findings, like upstream).
- `main.test`/`drift` cases name `.php-cs-fixer.dist.php` (upstream
  `biome.json`); `brand` expects the Packagist badge wording.

Deferred (no adapter / pinned-tool resolver in phase 1):

- `audit-providers.test`: "adds complete advisory evidence", "the trellis.yaml
  providers block configures the same core path" (complete), "requests the
  delivered knip adapter", "a missing pinned tool is located unavailable
  evidence", "a required unavailable provider trips policy".
- `provider-parity.test`: "a missing pinned tool is located unavailable
  evidence through SDK and CLI alike" (copied install without the tool).
- `fleet-provider-parity.test`: "an unavailable pinned tool is located
  evidence per member" (copied install).
- `fleet/providers.test`: "a jscpd target keeps complete evidence and
  provenance".
- `cross-provider-surfaces.test`: the complete jscpd/knip/dependency-cruiser
  variant.

Integration additions: `ClientTest` "audit() takes a raw config array and
gates exactly like the CLI --config file" (the `Run::runWorkspaceAudit`
config-parsing fix, audit.md §4); the zero-footprint proof of
`tests/Audit/OfflineTest.php` now spawns `bin/trellis audit|fleet` and an SDK
runner (`Client::audit|fleet`) under the guard, and `OrchestrationTest`
checks CLI/SDK/fleet measurement parity (audit.md §4).

`scripts/smoke-package.ts` → `scripts/smoke-package.php` +
`tests/Scripts/SmokePackageTest.php`: stages the package's commit-shaped file
set (`git ls-files -co --exclude-standard`; fallback: the tree minus
`vendor/`, `.git/`, build output), installs it into a temp consumer project
through a mirrored, version-pinned Composer `path` repository
(`composer install --prefer-dist --no-plugins --no-scripts`, first with
`COMPOSER_DISABLE_NETWORK=1` from the warm cache, then — unless `--offline` —
with the network), verifies the installed `composer.json` (bin entry, runtime
requirements, no dev tools), the analyzer sources and `src/Standards/canonical/**`
+ `manifest.yaml` byte-identical to the checkout, then runs the consumer's
`vendor/bin/trellis --version` (1.0.0), `guide cleanup`, `standards`/`standards
--json` (every listed `<path>.canon` reachable in the install with the
manifest's sha256) and `audit corpus/fixtures/clean-small --json` (schema
1.2.0, analyzer 1.0.0, the corpus manifest's index 0). The end-to-end case is
skipped unless `TRELLIS_SMOKE=1` (here: 605 staged files, installed offline
from the cache, ~13 s); the verifier/staging/consumer-manifest/Composer-
command cases always run (17 tests). Not ported: upstream's
`EXCLUDED_OPTIONAL_TOOLS` (pinned provider tools) — phase 1 pins none; the
peer check rejects dev tools (`php-cs-fixer`, `phpstan`, `pest`,
`composer-unused`) in `require`.

PHP additions: JSON error envelope, `--fail-on` choice validation, missing
argument, in-process `--version`, internal-error mapping, broken history DB
(audit and report), compare JSON `{}` encoding, operational-class mapping,
`targets.yaml` issue locations, drift-option plumbing, fleet `--md`/default
`./targets.yaml`, `renderFleetJson`, `Runtime` (memory floor, override,
cycle collector), canonical `--json` artifact round-trip.

Gates: `composer lint`, `composer analyse` (PHPStan level 8) and
`composer check:size` pass over these paths; coverage of `src/Cli`,
`src/Client`, `src/Fleet` from these suites: methods 92%, lines 98%.

## 5. Open items

- **Provider adapters**: port the deferred cases above when an adapter ships
  (flip its `Capabilities` entry); the jscpd flag's request mode then becomes
  observable in evidence.
- **`scripts/smoke-package`**: ported (§4). No `smoke:package` composer
  script yet (composer.json is not owned here): add
  `"smoke:package": "@php scripts/smoke-package.php"` (run with
  `TRELLIS_SMOKE=1` in CI's release stage). The staged file set shows a
  published dist would ship `tests/`, `corpus/`, `docs/` and `.claude/`:
  `export-ignore` rules in `.gitattributes` would trim it.
- **OfflineTest CLI/SDK/fleet paths**: done (`tests/Audit/OfflineTest.php`).
- Brand on trellis-php itself still reports `bin-pair` (no short alias) and
  `commands` (no `prime`/`onboard`/`setup` agent commands — upstream trellis
  has none either). `readme-badges` passes now that README.md exists.
