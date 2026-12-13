# CLI and workflow reference

[Back to the README](../README.md)

## Usage

`symfony/console`-based; human-readable terminal output by default, `--json`
/ `--md` for machine/report output. `trellis` below is `vendor/bin/trellis`
when installed with Composer, or `php bin/trellis` in a checkout.

```bash
trellis audit <path>               # measure + score one workspace; print the sloppiness report
  [--json|--md] [--out <file>]     #   artifact: .json/.md inferred from the extension
  [--baseline <report.json>]       #   compare against a saved report (SPEC §9)
  [--config <file>]                #   explicit trellis.yaml (default: discovered at the root)
  [--provider <id[:mode]>]         #   optional evidence provider, repeatable (SPEC §16)
  [--history] [--db <path>]        #   opt-in persistence (default: stateless)
  [--quiet|--verbose]              #   progress on stderr: none / per analyzer
trellis compare <baseline.json> <current.json>   # compare two saved report artifacts (no audit)
  [--config <file>]                #   trellis.yaml whose policy block gates the comparison
trellis fleet                      # audit every target in targets.yaml through the same core
  [--targets <file>] [--history] [--db <path>]
trellis report                     # sloppiness history/dashboard from SQLite
  [--repo <identity>] [--since <date>] [--db <path>]
trellis drift <repo-path>          # inspect canonical-config drift (separate, unscored)
  [--canonical <version>] [--fail-on drift|none]
trellis standards                  # canonical-config manifest + versions (separate capability)
trellis brand <repo-path>          # static CLI brand check (findings, unscored)
  [--fail-on findings|none]        #   see brand-standard.md
trellis guide cleanup              # print bundled, read-only cleanup guidance
```

Global options on every command: `--json` (machine-readable JSON), `--md`
(Markdown report; both at once is a usage error), `-h` / `--help` (command
help; without a command, the command list), `-V` / `--version` (the bare
version). `trellis`, `trellis --help` and `trellis list` print the command
list.

### Command notes

- **`audit`** — `--out` writes the report to the file instead of stdout,
  including when policy fails; the parent directory must exist (checked
  before the audit). The confirmation `trellis: report written to <file>`
  goes to stderr unless `--quiet`. `--json` / `--md` override the
  extension's format. `--baseline` takes a saved JSON report; an unreadable
  or invalid artifact is exit 1. `--db` requires `--history`.
  The terminal report also prints a PHP runtime security advisory after the
  safeguards (CVEs affecting the running PHP, the release to update to, end-of-life
  warnings; bundled offline data). `--php-version <x.y.z>` checks another version,
  `--php-version off` skips it; `--json`/`--md` never contain it. See
  [`php-security.md`](php-security.md).
- **`compare`** — reads two saved JSON reports and runs no audit. An
  incompatible pair fails closed (exit 2, comparison still emitted). With
  `--config`, that file's `policy` block gates the comparison.
- **`fleet`** — reads `targets.yaml` from the working directory unless
  `--targets` names another file. Each target keeps its full report and its
  own policy verdict; canonical drift rides along and never gates.
- **`report`** — reads the history database. `--repo` takes a repository
  identity as the dashboard prints it (`<label>#<hash>`); `--since` takes an
  ISO-8601 date.
- **`drift`** — compares the repository against the bundled canonical set
  (`--canonical` pins a bundled version; an unbundled version is exit 1).
  By default detected drift exits 2; `--fail-on none` always exits 0.
- **`brand`** — reports findings and exits 0; `--fail-on findings` exits 2
  when findings exist.
- **`guide`** — `cleanup` is the only guide. `--json` prints
  `{ "name", "content" }`. Reading a guide needs no target and writes
  nothing.

### State, files and environment

The default `audit` run is **stateless** — no database, no report files —
unless `--history` / `--out` ask. History lives centrally at
`~/.trellis-php/trellis.db` (`HOME`, else `USERPROFILE`), never inside the
audited repo, and needs the `pdo_sqlite` extension.

| variable | effect |
| --- | --- |
| `TRELLIS_DB` | history database path (`--db` wins; blank is ignored) |
| `TRELLIS_MEMORY_LIMIT` | `memory_limit` for the CLI process (`-1`, or digits with an optional `K`/`M`/`G`). Default: raised to `2G` unless already higher or unlimited |

The CLI also disables PHP's cycle collector around `audit` and `fleet`
runs; the SDK leaves process settings to the caller.

### Optional evidence providers (`--provider`, SPEC §16)

`--provider <id[:mode]>` selects an optional quality-evidence provider —
repeatable, and advisory/unscored: it adds namespaced evidence alongside the
authoritative native measurement and never changes the sloppiness index.
The ids are `jscpd` (needs a match mode:
`--provider jscpd:exact|normalized|near`), `deptrac`, `dead-code-detector`
and `sonarphp`. A flag applies **per provider** over the `providers` block of
`trellis.yaml`: a flagged provider uses the flag's request, providers not
flagged keep their file entry.

In trellis-php phase 1 no adapter is delivered: every selection is reported
as located `unsupported` evidence, and nothing is staged, launched or
written. `policy.requireEvidence` in `trellis.yaml` turns a required
provider into exit `2`. See [quality-evidence.md](quality-evidence.md).

### Exit codes (SPEC §9)

- **`0`** — clean.
- **`2`** — a **policy** tripped (max index, a metric budget, score
  regression vs. the baseline, a `failOnNew` finding kind, or a required
  provider), a `compare` pair is incompatible, `drift` found drift, or
  `brand --fail-on findings` found findings. The report is still printed to
  stdout; the reasons go to stderr as `trellis: <reason>`, so you keep the
  scorecard *and* the red build.
- **`1`** — an **operational** error (bad flags, unreadable config or
  artifact, invalid `targets.yaml`, unavailable history database) — trellis
  could not run and nothing is printed to stdout. With `--json`, the error
  is a JSON envelope on stderr. Distinct from `2`, so CI can tell "the repo
  failed the bar" from "trellis broke".

Policy is **declarative**: it lives in the audited workspace's
`trellis.yaml` and gates `audit` and `compare` identically from CLI and SDK.
Policy never mutates scoring weights.

```yaml
# trellis.yaml (optional; sensible defaults without it)
source:
  exclude: ["src/Generated/**"]        # additions to the documented defaults
  classify:
    "tools/**": "test"                  # explicit source-set overrides
policy:                                 # failure policy only — never scoring input
  maxIndex: 40
  regression:                           # vs. the --baseline report
    maxIncrease: 2                      # absolute tolerance, index points
    maxIncreasePercent: 10              # relative tolerance, % of baseline index
  budgets:
    duplication.density.production: { max: 0.05 }
  failOnNew: [import-cycle, complexity.hotspot]
```

The full schema, including the `providers` block, is in
[SPEC §6.5](../SPEC.md#65-audit-configuration-declarative). The fleet
declaration format is documented in `targets.yaml.example`.

## Examples

Every example below runs fully offline against the same CLI — no hosted
service, no credentials, no Git requirement, no `composer install` in the
audited project.

### Local refactor review

Save a report before the refactor, audit again after, and compare the two
artifacts (or just pass `--baseline`):

```bash
trellis audit . --json --out /tmp/before.json --quiet
# ... refactor ...
trellis audit . --json --baseline /tmp/before.json --out /tmp/after.json
# or, from saved artifacts only — no audit:
trellis compare /tmp/before.json /tmp/after.json
```

The comparison reports the index move, per-metric deltas, and findings
classified as new / resolved / persistent. With a `policy` block in
`trellis.yaml`, a regression beyond tolerance exits `2` with the reasons on
stderr. Reports must come from compatible analyzer, scoring and PHP
versions.

### Optional fleet and history

Audits are stateless by default. Opt in to a central history and to
multi-repo runs:

```bash
trellis audit . --history                 # append this run to ~/.trellis-php/trellis.db
trellis report                            # dashboard: latest index + compatible-run deltas
trellis report --since 2026-01-01 --md

cp targets.yaml.example targets.yaml      # declare the fleet, then:
trellis fleet --history                   # every target through the same core
```

Fleet entries preserve each target's full report and its own declarative
policy verdict; canonical-config drift rides along as separate, non-scoring
evidence.

### CI — pre-release gate (policy failure ≠ operational error)

Pin the analyzer version (report comparability is versioned, SPEC §3.5),
for example with `composer require --dev marcinwolnyeu/trellis-php:1.0.1`
committed to `composer.lock`. Retain the report artifact, and branch on the
exit code so a policy failure and an operational failure page differently:

```yaml
# .github/workflows/sloppiness.yml
name: sloppiness
on:
  pull_request:
  schedule: [cron: "0 6 * * 1"]      # weekly trend run on the default branch

jobs:
  audit:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v7
      - uses: shivammathur/setup-php@v2
        with:
          php-version: "8.3"
          coverage: none
          tools: composer:v2
      - run: composer install --no-interaction --no-progress --prefer-dist

      - name: Audit (never fails this step)
        id: audit
        run: |
          set +e
          vendor/bin/trellis audit . --json --out trellis-report.json --quiet
          code=$?
          echo "exit=$code" >> "$GITHUB_OUTPUT"
          exit 0                       # classification happens below

      - uses: actions/upload-artifact@v7   # retain the artifact for compare/triage
        with:
          name: trellis-report
          path: trellis-report.json

      - name: Operational failure (trellis could not run)
        if: steps.audit.outputs.exit == '1'
        run: |
          echo "::error::trellis failed operationally — inspect the audit step log"
          exit 1

      - name: Policy failure (the repo tripped the declared bar)
        if: steps.audit.outputs.exit == '2'
        run: |
          echo "::error::sloppiness policy tripped — see trellis-report.json and stderr above"
          exit 1
```

`composer install` is for the workflow's own tooling; the audit itself
never reads `vendor/` or loads project code. For a regression gate,
download the previous release's artifact and add
`--baseline trellis-report-baseline.json` to the audit (or run
`vendor/bin/trellis compare baseline.json current.json --config trellis.yaml`
as a separate step — same policy, no re-audit).

### Auditing untrusted pull requests

trellis-php reads the audited workspace as data only: it never runs or
autoloads its code, never follows a symlink out of it, never writes `--out`
through a symlink, and shows every string from it as inert text in the
terminal, the CI log and Markdown. Two inputs are still the operator's
responsibility:

- **The policy.** The default `trellis.yaml` is the workspace's own file,
  which a pull request can edit (raise `maxIndex`, drop a budget). On
  pull requests from untrusted authors, check out the base branch's copy
  next to the workspace and pass it explicitly:

  ```yaml
  - uses: actions/checkout@v7          # the pull request
    with:
      persist-credentials: false
  - uses: actions/checkout@v7          # the trusted policy
    with:
      ref: ${{ github.base_ref }}
      path: .trusted
      sparse-checkout: trellis.yaml
      sparse-checkout-cone-mode: false
      persist-credentials: false
  - run: vendor/bin/trellis audit . --config .trusted/trellis.yaml --json --out trellis-report.json
  ```

  Run the job with `permissions: contents: read` and without secrets.
  Discovery ignores dot directories, so `.trusted/` is never audited.
- **Comparison inputs.** `trellis compare` and `--baseline` trust the
  artifacts they are given. Use only reports produced by your own trusted
  jobs (a release or default-branch run), never an artifact uploaded by the
  pull request's job.

A budget over a metric the audit could not measure (for example a file that
exhausts the duplication work cap) fails closed with
`budget-metric-unevaluable`; it never silently passes.

### Programmatic SDK (`Trellis\Client\Client`)

The same core is exposed as an in-process SDK — a CLI audit and an SDK
audit run **one code path**, so their reports are deep-equal.

```php
use Trellis\Client\Client;

$result = Client::audit('/path/to/workspace');           // ['report' => …, 'policy' => …]
if ($result['policy']['failed']) {
    exit(2);                                              // the declarative §9 verdict
}
$report = $result['report'];                             // the §6.4 report array

$diff = Client::compare('/tmp/before.json', '/tmp/after.json');
$fleetReport = Client::fleet('targets.yaml');
$history = Client::report(['since' => '2026-01-01']);
$guide = Client::guide('cleanup');                       // ['name' => …, 'content' => …]
```

Options mirror the CLI: `audit` takes `configPath`, `config` (a
configuration parsed with `Trellis\Contract\Config::auditConfig()`),
`baselinePath`, `history`, `db`; `compare` takes `configPath` or `config`;
`fleet` takes `history` and `db`. Operational failures throw the core's
exception classes (the ones the CLI maps to exit 1), and
`Client::assessPolicy()` / `Client::assessFleet()` apply the CLI's exit
rules.
