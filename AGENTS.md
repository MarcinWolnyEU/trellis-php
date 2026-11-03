# AGENTS.md

This file is the canonical entry point for AI coding agents working in
`trellis-php`, following the [agents.md](https://agents.md) convention. For
the full design record see [`SPEC.md`](SPEC.md); for the binding porting
rules see [`docs/porting/conventions.md`](docs/porting/conventions.md); for
tool-specific conventions see [`CLAUDE.md`](CLAUDE.md).

## Mission

`trellis-php` — a **deterministic, offline-by-default sloppiness audit** for
PHP workspaces, ported from TypeScript trellis (upstream `5dc9442`, 0.3.0;
synced with upstream `main` through `9647202`). It parses PHP with
nikic/php-parser and measures structural debt — **complexity,
structural erosion, duplication, and dependency cycles** —
plus a separate, non-scoring inspection of safeguard configuration (hooks
and check wiring). Each run emits a versioned report with a **0–100
sloppiness index where lower is better** (not a percentage of bad code;
infrastructure cannot offset it), raw metrics, traceable score
contributions, ranked hotspots, and safeguard evidence.

Three invariants define the product (SPEC §1):

1. **No-model execution.** No audit path — CLI, SDK, fleet, or CI — spawns
   an agent, calls a model, or consumes model-derived grading.
2. **Offline and zero-footprint by default.** The first audit needs
   neither Git nor credentials, a database, network, or installed project
   dependencies; it never reads the target's `vendor/`, never runs its
   Composer scripts, and writes nothing unless the operator asks.
3. **One core, every surface.** Local, fleet, and CI runs exercise the same
   deterministic core; CLI and SDK are thin pass-throughs.

trellis-php keeps upstream's report contract, scoring formula, exit codes
and command set. Where PHP differs from TypeScript, the PHP rule is fixed in
[`docs/porting/conventions.md`](docs/porting/conventions.md) §6 and recorded
per package under [`docs/parity/`](docs/parity/); the overview is
[`docs/ts-php-parity.md`](docs/ts-php-parity.md).

> **Optional quality-evidence providers (SPEC §16).** Phase 1 ports the
> seams only: contracts, `trellis.yaml` blocks, `requireEvidence` policy,
> comparison and report areas. The provider ids are `jscpd`, `deptrac`,
> `dead-code-detector` and the gated `sonarphp`; every request resolves to
> located `unsupported` evidence. Native analysis is the only scoring
> basis. See [`docs/quality-evidence.md`](docs/quality-evidence.md).

## Commands

All commands run from the repo root unless noted. PHP 8.3 or later (CLI; 8.3,
8.4 and 8.5 are tested) with `json`, `mbstring`, `tokenizer` (`pdo_sqlite` for
history tests) and Composer 2 must be on PATH. No Bun or Node is used anywhere.

```bash
composer install              # install dependencies (also points core.hooksPath at scripts/hooks)
composer test                 # run all tests (Pest)
vendor/bin/pest tests/Metrics # run one module's suites
composer lint                 # php-cs-fixer check --diff (no writes)
composer lint:fix             # php-cs-fixer fix (apply the coding standard)
composer analyse              # phpstan analyse (phpstan.neon over phpstan.neon.dist)
composer check:all            # full quality-gate suite (see below)
composer verify               # alias for check:all
composer check:coverage       # tests + coverage ratchet (needs pcov or Xdebug)
composer data:php             # refresh the bundled PHP CVE + version-lifetime datasets (network; docs/php-security.md)
composer test:ci              # tests with JUnit + Clover reporters
```

trellis-php ships a CLI (`bin/trellis`; Composer links it into a consuming
project's `vendor/bin/`).
The deterministic surface (SPEC §12) includes optional fleet/history and
separate canonical standards/drift inspection:

```bash
php bin/trellis --help                  # CLI top-level help
php bin/trellis audit <path>            # measure + score one workspace; print the report
                                        #   [--json|--md] [--out <file>] [--baseline <report.json>]
                                        #   [--config <file>] [--provider <id[:mode]>]
                                        #   [--history] [--db <path>] [--quiet|--verbose]
php bin/trellis compare <a> <b>         # compare two saved report artifacts (no audit)
php bin/trellis fleet                   # audit every target in targets.yaml through the same core
php bin/trellis report                  # sloppiness history from SQLite
php bin/trellis drift <repo-path>       # canonical-config drift only (separate, unscored)
php bin/trellis standards               # show canonical manifest + versions
php bin/trellis brand <repo-path>       # static CLI brand check (docs/brand-standard.md)
php bin/trellis guide cleanup           # print bundled, read-only cleanup guidance
```

`--json` / `--md` switch terminal output to machine/report shapes. The
default `audit` run is **stateless** — no database, no report files —
unless `--history` / `--out` ask.

### Exit codes (SPEC §9)

Every command exits `0` clean, `2` when a policy trips (the report is still
emitted to stdout; the reason goes to stderr), or `1` on an operational
error (the command could not run). The policy is **declarative**: the
`policy` block of the workspace's `trellis.yaml` gates `audit` and `compare`,
and an incompatible `compare` pair fails closed. The codes live in
`src/Cli/ExitCodes.php`; the assessment is core (`Policy::assessPolicy` in
`src/Compare/Policy.php`), so CLI and SDK gate identically. `fleet` gates on
each target's own policy result plus per-target operational failures
(`Assess::assessFleet` in `src/Fleet/Assess.php`); canonical drift rides
along and never gates. `drift` keeps `--fail-on drift|none`.

### Programmatic SDK (`src/Client/`)

`src/Client/Client.php` exposes `audit` / `compare` / `fleet` / `report` /
`drift` / `brand` / `guide` plus the `assessPolicy` / `assessFleet` exit-code
rules as static methods. Each is a direct call to the core service the CLI
folds (`Audit\Run::runWorkspaceAudit`, `Compare\Run::runComparison`,
`Fleet\Run::runFleetTargets`, `History\Run::buildReport`,
`Standards\Drift::driftRepo`) — **no logic beyond shaping**. Request and
response shapes are the core's plain arrays, documented as PHPStan aliases.
The parity tests in `tests/Client/` prove CLI and SDK are one code path.

### Quality gates

`composer check:all` (alias `composer verify`) runs `scripts/check-all.php`,
the quiet canonical runner. It runs the core gates in canonical order and
reports only failure signatures (`CHECK_ALL_VERBOSE=1` streams output,
`--bail` stops early):

- `lint` — `php-cs-fixer check` against `.php-cs-fixer.dist.php` (+ `.php-cs-fixer.php`)
- `analyse` — PHPStan 2 at level 8 over `src/` and `scripts/` (canonical level 9 is the next ratchet),
  with spaze/phpstan-disallowed-calls enforcing SPEC §1 in `phpstan.neon`: no process execution
  (`exec`, `shell_exec` and backticks, `system`, `passthru`, `proc_open`, `popen`) and no call of a
  network function or class (`curl_*`, `fsockopen`, `socket_*`, `stream_socket_*`, `stream_context_create`,
  the DNS lookups, `SoapClient`, …); only `scripts/` may `proc_open`, and only
  `scripts/security/lib/HttpFetch.php` may build a stream context. The rules cannot see a URL handed
  to a filesystem function (`file_get_contents`, `fopen` of `https://…`) or a PDO network DSN
- `check:agents` — `scripts/validate-agents-md.php` (this file's references)
- `check:dups` — trellis-php's own audit against the `trellis.yaml` `policy` (`maxIndex` and
  `budgets` over metric ids of the report): the code-quality gate, with the duplication and
  sloppiness budgets (index at most 9, no production function over CC 10, ratchets on the known
  import cycle and clone group)
- `check:deps` — `composer-unused` (declared but unused packages)
- `check:size` — `scripts/check-file-sizes.php` (line-count ratchet)
- `check:debt` — `scripts/check-debt-markers.php` (tracker-pinned TODOs)
- `check:security-data` — `scripts/security/validate-php-security-data.php` (JSON Schemas +
  cross-field rules for `src/PhpSecurity/data/*.json`; conditional gate, runs where defined)
- `check:security` — `composer audit --locked --abandoned=fail` (security advisories and
  abandoned packages in `composer.lock`; conditional). It needs the network: offline it fails
  closed (exit 100), so `check:all` cannot pass offline
- `check:rector` — `rector process --dry-run` with the dead-code set of `rector.php` over `src/`
  and `scripts/` (conditional); it fails when a rule would change a file and applies nothing
- `check:perf` — `scripts/validate-corpus.php` (conditional): the corpus audits against the
  runtime and peak-memory budgets of `corpus/manifest.json`, plus its checks and pair expectations
- `check:coverage` — `scripts/check-coverage.php` (Clover floors); the suite it runs holds the
  Pest arch rules of the layering (`tests/ArchTest.php`, canaries in `tests/ArchCanaryTest.php`)
- `check:ci-parity` — `scripts/check-ci-parity.php` (CI ⇄ check:all parity;
  escape hatches in `scripts/ci-parity-config.json`)

The ratchet scripts and their JSON budgets live under `scripts/`. Budgets
ratchet in one direction only (file-size and debt markers tighten downward;
coverage tightens upward). Do not loosen a budget without filing a tracker
issue and noting it in the commit body.

## Conventions

### Filenames & directories

- PSR-4: `Trellis\` → `src/`, `Trellis\Tests\` → `tests/`. One `final class`
  (or interface) per file, named in PascalCase after the type it declares.
- An upstream module `src/<kebab>/` maps to `src/<Pascal>/`; an upstream
  file `kebab-case.ts` maps to a PascalCase `.php` file; exported functions become
  `public static` methods with the same camelCase name.
- Tests are `<Name>Test.php` under `tests/<Module>/`, fixtures under
  `tests/<Module>/Fixtures/`, golden files under `tests/<Module>/__golden__/`.
  Regenerate goldens only via their documented update gate, never by hand.
- YAML / JSON config keys (`trellis.yaml`, `targets.yaml`) keep the schema's
  casing.

### Identifiers

- `camelCase` for methods, functions, variables, properties.
- `PascalCase` for classes, interfaces, traits, enums.
- `SCREAMING_SNAKE_CASE` for class constants that are true constants
  (`Version::VERSION`).
- Booleans read as predicates: `isOperational`, `hasFailingDrift`.

### PHP

- `declare(strict_types=1);` in every file.
- Native types on every parameter, return and property; PHPDoc array
  shapes where a plain array crosses the JSON boundary.
- `final` classes and `readonly` properties by default.
- PER Coding Style, 4-space indentation, 120-column soft limit
  (PHP-CS-Fixer enforces).
- JSON-boundary data (report, metrics, findings, config, comparison, fleet,
  history rows) is plain associative arrays with upstream's key names and
  key order; an absent optional value is an absent key, never `null`.
  Contract unions stay plain strings.
- Order strings with `strcmp` and explicit comparators; sort directory
  listings. Use `Num::roundHalfUp()` (never `round()`) where upstream used
  `Math.round`, and `Json::pretty()` for `JSON.stringify(x, null, 2)`.
- Report paths are repo-relative POSIX on every OS. Code and tests must pass
  on Windows and Linux.
- Every class docblock names its upstream source
  (`/** Port of src/metrics/cycles.ts (SPEC §5.4). … */`).

### Architecture discipline (api>cli>sdk, SPEC §13.1)

- All behavior lives in the **core** namespaces under `src/` (`Audit`,
  `Analysis`, `Config`, `Contract`, `Discovery`, `Syntax`, `Metrics`,
  `Safeguards`, `Scoring`, `Compare`, `Standards`, `Fleet`, `Store`,
  `History`, `Report`, `Providers`, `Guides`; see SPEC §4).
  `Audit::auditWorkspace()` runs discover → parse → measure → safeguards →
  score → assemble and returns the versioned §6.4 report, with no model,
  network, project-command, Git or database access.
  `Run::runWorkspaceAudit()` is the service the surfaces fold: configuration,
  the pure pass, baseline resolution, policy assessment and opt-in history
  around the measurement — never inside it.
- `src/Cli/` is a **thin** symfony/console pass-through; `src/Client/` is the
  SDK. Both call the same core functions. Process tuning (`memory_limit`,
  cycle collector) belongs to the CLI entry point only.
- The analysis seam: deterministic analyzers over one shared syntax
  inventory; scoring is a pure function of raw metrics; safeguards never
  enter the score. The provider seam (SPEC §16) keeps native analyzers
  authoritative; provider evidence is unscored and namespaced.

### Provider evidence contract (SPEC §16)

- **Native is default and authoritative.** Provider observations are
  unscored, namespaced evidence and never enter the index.
- **Phase 1 is seams only.** `Trellis\Providers\Capabilities` records
  `jscpd`, `deptrac` and `dead-code-detector` as adapter-pending and
  `sonarphp` as deferred; every request resolves to located `unsupported`
  evidence with the reason "adapter not delivered in trellis-php phase 1".
  Nothing is staged, launched or written for a requested provider.
- **Failure semantics.** A required provider that is not delivered fails
  policy (exit `2`, `requirement-evidence-unsupported`); invalid provider
  configuration stays operational (exit `1`).
- **Sonar gate.** `sonarphp` inherits upstream's SonarJS deferral; the
  decision record is [`docs/parity/contract.md`](docs/parity/contract.md) §6.
- An adapter that ships flips its capability to `delivered` and owns its
  staging, pinned resolution and tests (see the parity doc's open items).

### Test naming

- `describe('<unitUnderTest>')` + `test('verb-led behaviour description')`.
- No `should`, no `it()`.
- No mocks for the filesystem or SQLite — use real temp dirs
  (`Trellis\Tests\Support\TempDir`) and `:memory:` / temp databases. Stub
  only true external process boundaries.
- Every upstream `*.test.ts` of a ported module has a behaviourally
  equivalent Pest file; skipped cases are listed with the reason in the
  package's parity fragment.

### Debt markers

Every `TODO` / `FIXME` / `HACK` / `XXX` on a source line must carry a
tracker reference on the same line. Accepted forms
(`scripts/debt-markers-budget.json`):

- `trellis-<hex id>` — repo-local tracker id
- `#NNN` — GitHub issue
- A URL (any http link) — external reference

`scripts/check-debt-markers.php` fails CI on bare markers in `src/`,
`scripts/` and `tests/`.

### Log scrubbing

CLI progress and errors write to stderr. Never include sensitive fields
(`token`, `api_key`, `password`, `secret`, `authorization`, `set-cookie`) in
diagnostics. Any future structured logger must redact those keys in the
same commit that introduces a new sensitive field.

## Agent Workflow

When an agent works in `trellis-php`, it should:

1. **Prime context.** Read this file, `SPEC.md` for the area under change,
   [`docs/porting/conventions.md`](docs/porting/conventions.md), the
   package's parity fragment under `docs/parity/`, and the most recent
   `CHANGELOG.md` entry.
2. **Find unblocked work.** Use the GitHub issue tracker (`gh issue list`)
   and the open-item sections of the parity fragments.
3. **Make focused changes.** One concern per commit. Preserve existing
   conventions — adapt, don't overwrite. Respect the api>cli>sdk seam. When
   porting, check the upstream source and tests first.
4. **Run gates locally.** `composer lint && composer analyse &&
   composer test && composer check:all` must all exit 0 before commit.
5. **Pin debt markers.** Any new `TODO` / `FIXME` must reference a tracker
   id created in the same change.
6. **Commit & sync.** Commit message follows `<area>: <summary>` (e.g.
   `metrics: count nullsafe property fetches`).
7. **Record insights.** Record a new PHP-semantics decision or behavioural
   difference in the package's parity fragment (and conventions §6 when it
   binds other packages) in the same change.

### Session completion protocol

Before ending a session:

1. File issues for remaining work.
2. Run `composer check:all`.
3. Close finished issues.
4. Update the affected parity fragment's open items.
5. Push only when the user requests it; otherwise leave commits local.
6. Verify `git status` is clean.

## Testing & Validation Guidance

### Per-change verification

After every code change (before commit):

```bash
composer lint
composer analyse
composer test
composer check:all
```

All must exit 0. CI runs `composer check:all` and `composer test:ci` —
local greens are the contract.

### Coverage discipline

`composer check:coverage` enforces `scripts/coverage-budgets.json` against
the Clover totals. The ratchet only goes **up**. Raising a floor when
coverage improves is encouraged; lowering one requires a tracker reference
in the commit body explaining what tests were removed and why.

### Tests live under `tests/`

`phpunit.xml` (over the canonical `phpunit.xml.dist`) sets the test root to
`tests` and `memory_limit=1G`. New tests mirror the class under test
(`src/Metrics/Cycles.php` → `tests/Metrics/CyclesTest.php`). Golden suites
read from `__golden__/` and must pass with no network. Corpus fixtures under
`corpus/fixtures/` are audit inputs, never trellis-php tests.

### CI parity

What each workflow under `.github/workflows/` runs:

- `.github/workflows/ci.yml`, job `ci` (ubuntu, PHP 8.3): `composer validate --strict`,
  `composer install`, `composer check:all` (the 13 gates above), then
  `composer check:security`, `composer check:rector`, `composer test:ci`,
  `composer report:test-timing`, `composer report:quality-metrics`, and uploads
  `test-results/junit.xml` and `coverage/clover.xml`.
- `.github/workflows/ci.yml`, job `compat`: `composer install`, `composer analyse` and
  `vendor/bin/pest` on PHP 8.4 and 8.5 (ubuntu) and on macOS (PHP 8.3), because
  those are the two gates whose verdict depends on the PHP version and the OS.
- `.github/workflows/publish.yml` (Release): job `verify` (read-only token) runs
  `composer install`, `composer lint`, `composer analyse`, `composer test`; job
  `release` (`needs: verify`, the only write token; no dependencies, no PHP) reads
  `src/Version.php` as text, verifies the version sync with `CHANGELOG.md`, tags
  the release and creates the GitHub release. Every action in every workflow is
  pinned to a commit SHA.
- `.github/workflows/update-php-security-data.yml` (scheduled): refreshes the CVE and
  version-lifetime data, runs `scripts/security/validate-php-security-data.php`,
  and opens a pull request when the data changed.
- `.github/workflows/auto-merge.yml` and `.github/workflows/sync-labels.yml`
  run no checks.

**Rule:** before handing over a large chunk of work (a multi-file change, a
refactor, or the end of a task), run `composer check:all` locally; it mirrors
CI. It needs the network (`check:security`), and `check:perf` is
timing-sensitive, so run it on a quiet machine. Local
`check:all` failures will break CI; do not push hoping CI will pass. The
`check:ci-parity` gate enforces this mechanically: every Composer script a CI
step invokes must be reachable from the `check:all` manifest or carry a
justified entry in `scripts/ci-parity-config.json`.

### Dogfood

trellis-php audits itself (SPEC §14): `php bin/trellis audit .` runs offline
with no model, using the repo's `trellis.yaml` (which excludes `corpus/**`).
A regression in trellis-php's own sloppiness index is a real failure.

### Review methods that found real defects

This is what a 23-round improve → adversarial-review loop on
`src/Safeguards/` (2026-11) showed. The first reviews read the code and
tried hand-written inputs. They found the obvious defects, such as a tool
name matched in any argument position, or a shell comment read as a command.
Each later jump in findings came from a method no earlier review had used.
Use all of them from the first review of any analyzer, cost model or reader
of untrusted repository files. They are listed by how much they found.

1. **Probe resource limits at the production memory limit, at the caps.**
   Run hostile inputs with `memory_limit=128M`, sized exactly at each
   documented cap (`MAX_*`), not just "large". This method found most of the
   HIGH findings: fatal errors from long lines, deep nesting, many commands
   and repeated YAML aliases. Watch for these traps:
   - A budget charged after the work it bounds protects nothing. Commands,
     composer scripts and one whole analysis pass were built in full before
     their cap was checked.
   - Vary the content. A memo hid quadratic cost from probes that repeated
     one line; distinct lines showed a several-fold slowdown.
   - Multiply across files, steps and jobs, not only within one value.
   - Every "linear" or "bounded" claim in the docs needs a probe that would
     fail if the claim were false. Several such claims were false.
2. **Compare against the real system on generated inputs.** Where code
   predicts what another program does, run that program. Examples are bash
   exit status under `-e` and `pipefail`, and symfony/yaml memory use. The
   tools are a frozen oracle of real-bash verdicts
   (`tests/Safeguards/Fixtures/bash-oracle/`, checked by
   `tests/Safeguards/BashOracleTest.php`) and a random script generator
   judged by real bash in Docker. Hand-written cases cover only what their
   author thought of. After fourteen rounds without the generator, it found
   long-standing false `structurally-wired` readings: `find -exec … \;`,
   `set -e` inside a subshell, and unreachable code. Likewise, a cost model
   fitted to the shapes it already prices is not sound. Test it against the
   real parser with shapes chosen to break it.
3. **Run a real corpus and diff the results between versions.** Running the
   inspector over a corpus (48 named real projects, and in rounds 16 to 21
   another 1,342 generated probe repositories) found what people actually
   write. One example is a Jenkins `try` whose `catch` swallows the failure,
   found in 3 of 45 sampled Jenkinsfiles. Keep the per-repository results,
   diff them on every change, and explain every level that moves; the diff
   also caught a regression in a real repository. Use the corpus to rank
   synthetic findings, too: a shape no real repository uses matters less.
4. **Test every dependency version the constraints allow, not just the
   lock.** Installing the lowest allowed versions, and a grid of versions
   around a fix, showed that `^7.3` let in symfony/yaml releases without the
   nesting limit, which made some inputs fatal. The grid also showed that no
   8.0.x release has the fix.
5. **Run the real CLI end to end with hostile names and bytes, on Linux.**
   A file name with a backslash or invalid UTF-8, or a YAML `!!binary` value
   copied into a note, made `trellis audit --json` exit 1 through the output
   contract. Control characters in a name broke the terminal output. Windows
   cannot create most of these names, so run them in Docker.
6. **Run the gates where a user would.** Run them from a fresh `git clone`,
   not the working tree. `check:agents` failed on a clone because this file
   named a build artifact that only existed locally. Also run them in a
   stock `php:8.3-cli` image with only the declared extensions, which showed
   that bcmath was used but never declared. Do not build copies with
   `git archive`: the export-ignore rules in `.gitattributes` drop the tests
   and scripts.
7. **Use a fresh reviewer for the final confirmation.** A reviewer who
   re-checks earlier findings anchors on them. After one review reported
   nothing left, a new reviewer with no earlier conclusions found 3 HIGH and
   6 MEDIUM. Give the last reviewer the code and the invariants, not the
   previous verdicts.
8. **Check that the tests can fail.** Mutation runs, which deliberately
   break a copy of the code, showed which rules no test pinned. A golden or
   oracle test that a refresh command can rewrite is not a ratchet. Pin the
   counts it asserts where the refresh cannot write, and make the refresh
   fail on any change unless the change is explicitly accepted. Pin the
   number of shapes the oracle reads as wired as well as the verdicts, because
   a zero-false-wired assertion also passes when nothing is read as wired: the
   oracle's helper never reset the per-process YAML budget, the oracle of
   round 21 outgrew it, every shape after the 8,386th read "not wired", and
   the assertion held for those shapes without testing anything (986 wired
   readings before the fix, 2,296 after).
9. **When every stronger generator finds a new hole, gate the model; do not
   patch it.** Rounds 16 to 19 modelled bash construct by construct, and the
   allow-list of round 19 still failed to a new generator (63 false
   `structurally-wired` in 6,000 scripts). Round 20 put one strict grammar in
   front of the model (`CreditGrammar`, an AND: it can only remove credit),
   sized from the real corpus (add a production only for a shape real
   repositories use) and enumerated by the oracle in real bash. A gate
   converges only if the grammar's own vocabularies are closed: the review of
   round 20 wrote a generator that composes the grammar's own productions,
   and found false passes in the words inside them (which `cd`, which
   builtins, which variables and paths are "the environment", which `if:`,
   which shell). Round 21 turned every such deny-list into an allow-list
   (anything not listed is outside the grammar and reads `configured`), added
   a shell mode (bash or POSIX `sh`, checked in dash and busybox ash), and
   gave the productions and the vocabularies families in the oracle. That
   was not a proof either: the review of round 21 seeded the same generator
   with the allow-lists themselves and found nine classes of false passes
   **inside the entries** (the arguments a runner admits, the spelling of a
   path, the type of a test). Closing a list is not a proof. In round 22
   every runner of the table got a grammar of its own (options by name and
   arity, and the values of a few options checked; most values, such as
   `docker --env-file`, `-w` and the `-f` of compose, still take anything), the
   open-ended vocabularies (who writes a file, who runs its arguments) are
   read by inversion (everything counts unless it is on a short list), and
   each shell-level rule has an oracle family that holds the neighbours of
   its repro, not only the repro. That was not a proof either. The review of
   round 22 composed those grammars and looked at what stands **around** a
   script and **between** its stages: a filter between an `echo` and the
   shell that runs its words, a `continue-on-error` that is always true, a
   `shell:` line that only parses, and the variables a GitLab file sets for
   its own `rules:` (found in real public CI by a code search, not in the
   corpus). It also showed that the "short lists" of inversion had entries
   that are not harmless whatever their arguments (`sed` with `e`, `tar
   --to-command`), and that many allow-list entries had no core in the
   oracle. Round 23 read each as a rule again, and ran the script runners
   (composer, npm, yarn, pnpm) and the shell templates **in the real tools**
   where the oracle only had stubs; it removed the runners those runs showed
   to be wrong and `ddev` and `lando`, which it could not run, and kept
   `pnpm --filter`, which a named repository needs although it failed the
   run, and `docker`, `podman` and `sudo`, which are still checked against
   stubs only. The review of round 23 found the same pattern one level out,
   in what the CI file means (`allow_failure: exit_codes:`, the predefined
   variables, the scoping of variables, how Travis builds its jobs), one
   class in a real project. Round 24 therefore gave the positions the
   walkers read a list of the keys they may hold, from the documentation of
   each CI, and made a key off its list cost the credit; it evaluated
   conditions over the worlds of their variables instead of atom by atom.
   Not every position got a list, and keys that can keep a job from running
   or let it fail were trusted without being evaluated (the rows marked
   `neutral (open)` in `docs/parity/safeguards-ci-keys.md`); the review of
   round 24 found rows of the table that the code does not read as they say.
   Round 25 checks each file against its CI's own schema where the docs or
   source give one; the positions still without a list are open items.
   Its own fuzz then found eight more classes in the same places
   (configurations the CI refuses, facts the CI fixes such as a tag
   pipeline having no branch, jobs that never start, a test in a script of
   a variable the start condition of the job fixes, a package file under
   `vendor/` that the tool's proxy includes), and a check of the key table
   against the code found keys the table said were read and the walkers
   did not read; each was closed as a rule. The claim is still "no false
   pass found by these generators", never "none exists".
10. **Search public code for the shapes you have declared synthetic.** A
   corpus of 48 repositories says little about a shape it does not hold.
   The review of round 22 took each open item of `LOOSE_ENDS.md` to a code
   search and found one of them in a real project's CI file within a few
   queries; the review of round 23 found `allow_failure: exit_codes: 8`
   over `php-cs-fixer fix --dry-run` the same way.

What did not work:
- **Fixing only the reviewer's exact reproduction.** The next review found
  the neighbouring shape.
- **Adding recognition to credit more cases.** In one round, 4 of the 7
  defects found came from that round's own additions. Fall back to the
  conservative answer instead.
- **Judging progress by the number of HIGH and MEDIUM labels.** The number
  mostly measured how strong each reviewer's method was. Judge it instead by
  crashes, false positives on the real corpus and on generated inputs, and
  whether the remaining shapes occur in real repositories.

## Further reading

- [`SPEC.md`](SPEC.md) — the deterministic product contract (authoritative)
- [`docs/ts-php-parity.md`](docs/ts-php-parity.md) — TypeScript ⇄ PHP parity
  overview, with links to every `docs/parity/` fragment
- [`docs/porting/conventions.md`](docs/porting/conventions.md) — binding
  porting rules and PHP semantics
- [`README.md`](README.md) — user-facing pitch + install
- [`CLAUDE.md`](CLAUDE.md) — tool-specific conventions for agents
- [`CHANGELOG.md`](CHANGELOG.md) — release history
- [`RUNBOOK.md`](RUNBOOK.md) — release / triage / rollback procedure
- [`docs/architecture.mmd`](docs/architecture.mmd) — module graph of the
  deterministic core (SPEC §4)
- [`docs/corpus-validation.md`](docs/corpus-validation.md) — the fixed-corpus
  validation record; corpus in [`corpus/`](corpus/README.md), harness in
  `scripts/validate-corpus.php`
- `scripts/` — ratchet scripts and pre-commit hook
- `.github/workflows/` — CI, release, auto-merge, label sync
