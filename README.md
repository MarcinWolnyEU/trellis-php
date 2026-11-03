# trellis-php

[![Packagist](https://img.shields.io/packagist/v/marcinwolnyeu/trellis-php)](https://packagist.org/packages/marcinwolnyeu/trellis-php)
[![Latest tag](https://img.shields.io/github/v/tag/MarcinWolnyEU/trellis-php?sort=semver)](https://github.com/MarcinWolnyEU/trellis-php/tags)
[![CI](https://github.com/MarcinWolnyEU/trellis-php/actions/workflows/ci.yml/badge.svg)](https://github.com/MarcinWolnyEU/trellis-php/actions/workflows/ci.yml)
[![PHP 8.3 | 8.4 | 8.5](https://img.shields.io/badge/PHP-8.3%20%7C%208.4%20%7C%208.5-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![PHPStan: level 8](https://img.shields.io/badge/PHPStan-level%208-brightgreen)](https://phpstan.org/)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

**Keep growing PHP codebases maintainable.**

Trellis-php measures structural debt in PHP codebases. It finds complex functions, duplicated code, and dependency cycles between classes, shows where they accumulate, and tracks what changes between audits.

Run it against a local directory. Get a sloppiness index, ranked hotspots, the measurements behind every score contribution and warnings about CVEs in your PHP version. Audits run offline, without LLM calls, project setup, or `composer install` in the target.

Trellis-php is a PHP port of TypeScript [trellis](https://github.com/jayminwest/trellis). It keeps upstream's report contract, scoring formula, exit codes and CLI

<p align="center">
  <img src="docs/assets/terminal-report.svg" alt="trellis-php auditing its own repository in a terminal: sloppiness index 3/100, source coverage, score contributions, top hotspots and safeguards" width="900">
</p>

## When the code gets harder to change

A refactor spans more files than expected? Similar logic starts appearing in several places? Classes depend on each other in both directions? The codebase still passes its tests, but working in it takes more effort?

trellis-php gives you a repeatable way to locate that *structural* debt and see whether a change improves it. Use it before a refactor, during review, or in CI to enforce the limits your project chooses.

It works on files as they exist on disk, including uncommitted changes and directories outside Git.

## What trellis-php measures

- **Complexity:** functions and methods with many decision paths or deeply nested logic.
- **Structural erosion:** how much function mass is concentrated in complex functions.
- **Duplication:** repeated code, including copies with renamed identifiers and literals.
- **Dependency cycles:** groups of PHP files that reference each other in a circle, built from resolved class, function and constant references and literal includes. The metrics keep upstream's `import-cycle` names.
- **Safeguards:** how hooks and quality checks (Composer scripts, PHPStan, PHP-CS-Fixer, Pest/PHPUnit, CaptainHook, GrumPHP, CI pipelines on GitHub Actions, GitLab CI, CircleCI, Travis CI, Semaphore and Jenkins, Deptrac, `composer audit`, Rector, PHPBench, …) are configured and connected, reported separately from the score.

The headline is a **0–100 sloppiness index. Lower is better.** Each contribution traces back to raw measurements. Findings include file locations so you can inspect the code behind them.

The index measures production code. Test code is analyzed separately, and safeguard configuration never offsets structural debt.

The terminal report ends with an advisory about the PHP binary running the audit: known CVEs, the release to update to, and end-of-life warnings, from bundled offline data. It describes your machine, not the audited project, so it never appears in `--json` or `--md` output. `--php-version <x.y.z>` checks another version; `--php-version off` skips it.

Optional provider evidence (jscpd, deptrac, dead-code-detector, SonarPHP) has its contract and configuration in place, but no adapter ships yet: every request is reported as `unsupported`. See the [quality-evidence guide](docs/quality-evidence.md) and to learn more about how trellis-php differs from the 
View jayminwest's full-sized avatar
Jaymin West's typescript original - the [TypeScript ⇄ PHP parity document](docs/ts-php-parity.md).

## Quickstart

Requires **PHP 8.3** or later (CLI; 8.3, 8.4 and 8.5 are tested) with the `json`, `mbstring` and `tokenizer` extensions, and Composer 2. Run history also needs `pdo_sqlite`.

Add it to a project:

```bash
composer require --dev marcinwolnyeu/trellis-php
vendor/bin/trellis audit .
```

Or run it from source:

```bash
git clone https://github.com/MarcinWolnyEU/trellis-php
cd trellis-php
composer install
php bin/trellis audit /path/to/project
```

The audited project needs no configuration, credentials, Git repository, or installed dependencies. Its `vendor/` directory is never read. A default audit prints its report and writes nothing.

Choose JSON or Markdown when you need to keep or share the result:

```bash
vendor/bin/trellis audit . --json --out report.json
vendor/bin/trellis audit . --md --out report.md
```

`--out` writes the report to the file instead of stdout. A confirmation goes to stderr; add `--quiet` to suppress it.

The examples below write `trellis` for `vendor/bin/trellis` (or `php bin/trellis` in a checkout).

## What a report looks like

The terminal report has six parts. The header gives the index and whether every scoring dimension was fully measured. Source coverage shows what was analyzed and what was skipped. Score contributions tie each point of the index to named metrics, and the metrics section lists the raw measurements. Hotspots list the findings behind them, with file and line ranges. Safeguards describe check wiring and never change the score.

On its own repository (625 files, about 77,000 lines of code), a full audit
takes about 17 seconds.

<details>
<summary>Sample report</summary>

```text
trellis audit · marcinwolnyeu/trellis-php
sloppiness index 3/100 · lower is better · scoring 0.2.0-provisional
completeness: complete
audited 2026-12-02T19:57:33.198Z · 16972ms

source coverage
  production   343 files · 37942 sloc
  test         282 files · 39541 sloc
  excluded     389 files · build outputs and config-excluded paths — not analyzed
  unsupported  1 file · non-PHP sources, not analyzed

score contributions (traceable to raw metrics)
  complexity-erosion    0 pts · erosion.eroded-count.production, erosion.eroded-share.production
  duplication           1 pts · duplication.density.production, duplication.groups.production
  import-cycle          2 pts · import-cycle.density, import-cycle.groups

metrics
  complexity.cc.max.production             10 cc
  complexity.cc.p90.production             8 cc
  duplication.density.production           0.0007 ratio (27/37942)
  import-cycle.groups                      1
  …

hotspots (top 10 of 249)
  complexity.hotspot       tests/Metrics/Support/DuplicationOracle.php:82-185 · CC 18, mass 179.098, nesting 5, SLOC 99
  complexity.hotspot       tests/Compare/Fixtures/CompareFixtures.php:263-316 · CC 15, mass 108.167, nesting 2, SLOC 52
  duplication.clone-group  tests/Analysis/NativeTest.php:123-138 · 2 copies of 134 normalized tokens
  …

safeguards (configuration evidence — never folded into the score)
  pre-commit-hook     absent
  typecheck-script    structurally-wired · composer.json:77 · referenced from CI (.github/workflows/ci.yml: analyse)
  coverage-budget     configured · scripts/coverage-budgets.json · no CI-reachable check references the budget
  security-check      structurally-wired · composer.json:100 · composer audit: script 'check:security' runs it and is reached from CI (.github/workflows/ci.yml: check:security)
  …
```

</details>

## How it works

```mermaid
flowchart TD
    cli["trellis audit<br/>#lt;path#gt;<br/>(thin CLI)"] --> discovery
    sdk["Client::audit($path)<br/>(thin SDK)"] --> discovery

    subgraph core["Shared audit core"]
        discovery["Discovery<br/>source sets: production, test, ..."]
        parse["Shared parse layer<br/>nikic/php-parser<br/>one AST per file, NameResolver"]
        metrics["Metrics<br/>complexity, erosion, duplication, dependency cycles"]
        scoring["Scoring<br/>pure formula"]
        safeguards["Safeguard inspection<br/>reported, never scored"]
        report["Report<br/>terminal, JSON, Markdown"]
        policy["Policy from trellis.yaml"]

        discovery --> parse --> metrics --> scoring --> report
        discovery --> safeguards
        safeguards --> report
        report --> policy
    end

    policy --> result["Pass or fail<br/>CLI exit code 0 or 2"]
```

Discovery classifies every file into a source set before anything is parsed. Each `.php` file is parsed once with the host PHP's grammar, and every metric reads that shared syntax inventory. Scoring is a pure function of the raw metrics, so the same metrics always give the same index. The CLI and the SDK call the same core; neither holds measurement or policy logic of its own.

## Compare changes

Capture a baseline, make your changes, then audit again:

```bash
trellis audit . --json --out /tmp/before.json

# Make your changes.

trellis audit . --json --baseline /tmp/before.json
```

A supplied baseline enables score-regression and new-finding policy checks.
To inspect index changes, metric deltas, and new/resolved/persistent
findings, save the current report and compare the artifacts:

```bash
trellis audit . --json --out /tmp/after.json
trellis compare /tmp/before.json /tmp/after.json
```

Named hotspots keep their identity across comment and line shifts.
Replacing a method, or adding a method of the same name in another class,
creates a new hotspot. Unbound closures and duplicate identities remain
conservative new/resolved pairs. A different analyzer or scoring version is
an incompatible comparison, and a report parsed under another PHP minor
version is a different measurement; capture a fresh baseline instead. See
the [identity and compatibility rules](docs/hotspot-identity.md).

## Set your project's limits

Add an optional `trellis.yaml` to declare the conditions that fail an audit:

```yaml
policy:
  maxIndex: 40
  regression:
    maxIncrease: 2
  failOnNew:
    - import-cycle
```

With a baseline, this policy also rejects an index increase above two points
or a new dependency cycle.

trellis-php exits `0` when policy passes, `2` when policy fails, and `1` when
it cannot run. A policy failure still emits the report, so CI retains the
evidence behind the failed check.

Policies set acceptance limits. The scoring formula stays consistent across
projects.

## Run it in CI

```yaml
# .github/workflows/trellis.yml
name: trellis
on: [pull_request]
jobs:
  audit:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v7
      - uses: shivammathur/setup-php@v2
        with:
          php-version: "8.3"
          coverage: none
      - run: composer install --no-interaction --no-progress
      - run: vendor/bin/trellis audit . --json --out trellis-report.json
      - uses: actions/upload-artifact@v7
        if: always()
        with:
          name: trellis-report
          path: trellis-report.json
```

The audit step fails when a policy in `trellis.yaml` trips (exit 2) and
when trellis-php cannot run (exit 1). The report is uploaded either way.

**Untrusted pull requests.** `trellis.yaml` is read from the audited
workspace, so a pull request can edit its own policy. When CI audits pull
requests from people you do not trust, check out the base branch's
`trellis.yaml` separately and pass it with `--config` (see the
[CLI reference](docs/cli-reference.md#auditing-untrusted-pull-requests)).
Give `trellis compare` and `--baseline` only artifacts produced by your own
trusted jobs, never an artifact a pull request can write.
Pin the trellis-php version in `composer.lock` so reports stay comparable.
The [CLI reference](docs/cli-reference.md#ci--pre-release-gate-policy-failure--operational-error)
has a longer workflow that reports the two failures separately and adds a
baseline comparison.

## Track a repository or a fleet

Keep local history when you want to follow a codebase over time:

```bash
trellis audit . --history
trellis report
```

History lives centrally in `~/.trellis-php/trellis.db` (`TRELLIS_DB` or
`--db` overrides it) and needs the `pdo_sqlite` extension.

For multiple repositories, declare targets and run the same audit across
all of them:

```bash
cp targets.yaml.example targets.yaml
trellis fleet --history
```

Each target keeps its own report and policy result. Canonical configuration
drift is available as a separate inspection (`trellis drift`).

## Use it from PHP

The SDK calls the same audit core as the CLI:

```php
use Trellis\Client\Client;

$result = Client::audit('/path/to/project');

echo json_encode($result['report'], JSON_PRETTY_PRINT), "\n";
if ($result['policy']['failed']) {
    exit(2);
}
```

`Client` also exposes `compare`, `fleet`, `report`, `drift`, `brand`,
`guide`, `assessPolicy` and `assessFleet`. Results are the core's plain
arrays. Local audits, SDK calls, fleet runs, and CI use the same measurement
and policy logic.

## Guide an agent through cleanup

Ask your agent: **Run `trellis guide cleanup` and follow it until no clearly justified improvements remain.** The bundled guide describes the cleanup workflow; repository-specific constraints stay in your repository instructions.

```bash
trellis guide cleanup
```

Reading the guide writes nothing and starts no audit or agent. The same content is available as `Client::guide('cleanup')` from the SDK, or as `{ name, content }` with `trellis guide cleanup --json`. Markdown output uses `--md`. The maintained source is [src/Guides/Cleanup.php](src/Guides/Cleanup.php); workflow documentation should reference it rather than copy its instructions.

## When not to use it

- **Finding bugs or type errors:** trellis-php measures structure, not
  correctness. Use PHPStan or Psalm for that, and let trellis-php report
  whether they are wired into your checks.
- **Templates and other languages:** Blade, Twig, `.phtml`, `.inc`, `.phpt`
  and non-PHP sources are counted as coverage boundaries and never analyzed.
- **Container-heavy dependency wiring:** cycles that exist only through
  `class_alias()`, class names in strings or container lookups are invisible
  to the static graph, so the cycle metrics understate them.
- **Proving that checks pass:** safeguard findings describe configuration
  and wiring. trellis-php never runs your tests, linters or CI.
- **Grading code quality in absolute terms:** the index is a provisional,
  weighted measure of structural debt, best read as a trend for one
  codebase rather than a cross-project grade.

## What it reads and writes

An audit reads the target's `.php` files and the configuration files that
safeguard inspection looks at. It never reads `vendor/`, and it never
includes, evaluates or autoloads the target's PHP (executable configs such
as `.php-cs-fixer.dist.php` are compared as text). It runs none of the
project's Composer scripts, tests or hooks, and parses YAML without object
deserialization.

Audits make no network calls: no telemetry, no update check, no model. The
PHP runtime advisory uses data bundled with the package.

A default audit writes nothing. `--out` writes one report file, and
`--history` writes to the SQLite database at `~/.trellis-php/trellis.db`
(or `TRELLIS_DB` / `--db`), never inside the audited repository. Report
vulnerabilities through the process in [SECURITY.md](SECURITY.md).

## Scope and limits

Parsing follows the host PHP version, which is recorded in every report.
Parse failures and analysis limits stay visible in the report. An
incomplete required scoring dimension receives its full score contribution
and marks the headline partial.

A class name declared in several files stays unresolved instead of being
guessed. The other blind spots of the static dependency graph are listed
under [When not to use it](#when-not-to-use-it).

The scoring formula is provisional and carried over from upstream
unchanged. The index is a weighted measure of structural debt, not a
percentage of bad code. Compare reports only when their analyzer, scoring,
PHP-version and configuration identities match.

## Troubleshooting

| Symptom | Cause and fix |
|---|---|
| `trellis: cannot read directory <path>`, exit 1 | The audit path does not exist or is not readable. Check the path; it is reported with forward slashes. |
| Exit 1 with `--out` before any audit runs | The parent directory of the `--out` file must already exist. |
| `--db` is rejected | `--db` only applies to history. Add `--history`. |
| `--history` or `trellis report` fails | The `pdo_sqlite` extension is missing, or the database path is unusable. Enable the extension or point `TRELLIS_DB` / `--db` elsewhere. |
| `--json` and `--md` together fail | Pick one format per run; both at once is a usage error. |
| Exit 2, but the report is printed | A policy tripped. The reasons are on stderr as `trellis: <reason>`; the report stays on stdout so CI keeps the evidence. |
| `trellis compare` exits 2 as incompatible | The reports come from different analyzer or scoring versions, or were parsed under different PHP minor versions. Capture a fresh baseline with the same setup. |
| The headline says it is partial | A required scoring dimension could not be fully measured (parse failures or analysis limits). The report lists what is incomplete; that dimension gets its full contribution until it is fixed. |
| A long list of CVEs at the end of the terminal report | That advisory is about the PHP binary running trellis, not your project. Update PHP, or pass `--php-version off`. |
| Out of memory on a large codebase | The CLI raises `memory_limit` to `2G` by default. Set `TRELLIS_MEMORY_LIMIT` (for example `4G` or `-1`). |
| A dependency cycle you expected is missing | The edge goes through `class_alias()`, a class name in a string, a container lookup, or a class declared in several files. See [Scope and limits](#scope-and-limits). |

The full list of flags, environment variables and exit codes is in the
[CLI reference](docs/cli-reference.md).

## Documentation

- [CLI reference, configuration, and CI workflows](docs/cli-reference.md)
- [Metrics, scoring, and known limitations](docs/metrics-and-scoring.md)
- [TypeScript ⇄ PHP parity](docs/ts-php-parity.md)
- [Product contract and configuration](SPEC.md)
- [Architecture](docs/architecture.md)
- [Hotspot identity](docs/hotspot-identity.md)
- [Optional quality evidence](docs/quality-evidence.md)
- [Corpus validation](docs/corpus-validation.md)
- [Scoring calibration](docs/count-calibration.md)
- [Release acceptance and known limitations](docs/release-acceptance.md)
- [CLI brand standard](docs/brand-standard.md)
- [Release and operations runbook](RUNBOOK.md)
- [Contributing](CONTRIBUTING.md)
- [Security](SECURITY.md)

## Development

You need PHP 8.3, Composer 2 plus optionally: `pdo_sqlite` for history and pcov or Xdebug for coverage.

```bash
git clone https://github.com/MarcinWolnyEU/trellis-php
cd trellis-php
composer install          # also points core.hooksPath at scripts/hooks
php bin/trellis --help
```

The quality gates:

```bash
composer lint             # PHP-CS-Fixer, PER-CS
composer analyse          # PHPStan 2, level 8, no baseline
composer test             # Pest 4, including the architecture rules
composer check:all        # every gate, in canonical order
```

`composer check:all` runs lint, static analysis, the agent-guide check, the self-audit against the budgets in `trellis.yaml`, unused dependencies, file size and debt-marker checks, the security data check, `composer audit`, the Rector dead-code dry run, the corpus performance check, the coverage ratchet and the CI parity check. `composer audit` needs the network, so `check:all` cannot pass offline.

trellis-php audits itself on every `check:all` run, and a regression in its own sloppiness index fails the build. Tests use real temporary directories and SQLite databases rather than mocks, and run offline.

Start with [AGENTS.md](AGENTS.md) if you work on the code with a coding agent, and with [docs/porting/conventions.md](docs/porting/conventions.md) before changing anything that affects measurement.

## Contributing

Read [CONTRIBUTING.md](CONTRIBUTING.md) first. In short: keep each pull
request to one concern, ship tests with every fix and feature, and run
`composer check:all` before opening it. trellis-php is a port, so a change
to measured behaviour also updates the package's parity fragment under
[docs/parity/](docs/parity/). Describe what the change does and why.

Pull requests are reviewed personally and answered within 2 weeks.

## Feedback and bug reports

Report bugs and request features through
[Issues](https://github.com/MarcinWolnyEU/trellis-php/issues). Include the
output of `trellis --version`, your PHP version and OS, the command you ran,
and the JSON report (`--json --out report.json`) if the audit completed.

For security vulnerabilities, use a
[private security advisory](https://github.com/MarcinWolnyEU/trellis-php/security/advisories/new),
not a public issue. See [SECURITY.md](SECURITY.md) for scope. Problems in
the original TypeScript trellis belong to
[its own issue tracker](https://github.com/jayminwest/trellis/issues).

Issues are answered within 2 weeks, security advisories within 48 hours.

## Status

Version 1.0.0 is the first release. It tracks upstream trellis 0.3.0 (ported
at `5dc9442`, synced with upstream `main` through `9647202`). The
deterministic audit, baseline comparison, declarative policies, optional
history, fleet workflows and canonical drift are implemented. trellis-php
audits its own codebase.

Optional provider adapters are phase 2. The scoring formula remains
provisional while calibration continues.

## License

[MIT](LICENSE). Copyright Jaymin West (original TypeScript trellis) and
Marcin Wolny (PHP port).
