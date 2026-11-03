# Security Policy

## Supported Versions

| Version | Supported |
|---------|-----------|
| 1.x     | Yes       |

Only the latest release on the current major version line receives security
updates.

## Reporting a Vulnerability

**Do not open a public issue for security vulnerabilities.**

Please report vulnerabilities privately through
[GitHub Security Advisories](https://github.com/MarcinWolnyEU/trellis-php/security/advisories).

1. Go to the [Security Advisories page](https://github.com/MarcinWolnyEU/trellis-php/security/advisories).
2. Click **"New draft security advisory"**.
3. Fill in a description of the vulnerability, including steps to reproduce if
   possible.

Reports are acknowledged and triaged in the advisory thread, which also
carries progress until a fix or mitigation is released.

Vulnerabilities in the original TypeScript trellis belong to
[its own advisory page](https://github.com/jayminwest/trellis/security/advisories).

## Scope

trellis-php audits other repositories, so its most sensitive surfaces are:

- **Reading untrusted repositories.** `trellis audit`, `drift`, `brand` and
  `fleet` read arbitrary target repositories and their configuration. The
  design never includes, evaluates or autoloads a target's PHP files
  (executable configs such as `.php-cs-fixer.dist.php` are compared as
  text), never reads its `vendor/`, never runs its Composer scripts, tests
  or hooks, and parses YAML without object deserialization. Report any path
  traversal, any execution of code from an audited repository, or any
  command injection through repository contents.
- **Credential hygiene in output and artifacts.** trellis-php runs no agent,
  calls no model and needs no credentials. Report any path that leaks a
  credential or secret from an audited repository or the environment into
  stderr diagnostics, the SQLite history database, or a rendered report.
- **The bundled canonical set and `targets.yaml`.** Report tampering or
  injection vectors in how canonical files (`src/Standards/canonical/`,
  `manifest.yaml`) or fleet targets are loaded.
- **Local history.** The opt-in database lives at
  `~/.trellis-php/trellis.db` (or `TRELLIS_DB` / `--db`). Report any way an
  audit writes outside the requested output file or database.

Optional provider adapters (SPEC §16) are not delivered; no provider
process is ever started in this release line.

## Running trellis-php on untrusted pull requests

- `trellis.yaml` is read from the audited workspace, so a pull request can
  change its own policy. In CI on untrusted pull requests, pass `--config`
  pointing at a trusted copy from the base branch
  ([CLI reference](docs/cli-reference.md#auditing-untrusted-pull-requests)).
- `trellis compare` and `--baseline` must only be given artifacts produced
  by trusted jobs; they are inputs, not measurements.
- The audit never reads outside the workspace (a `trellis.yaml`,
  `composer.json` or source file that links outside it is refused), never
  writes `--out` through a symlink, caps the size of what it reads and
  parses, shows workspace text in terminal, log and Markdown output as
  inert text, and fails a budget closed when its metric could not be
  measured. Report any way around these.
- The pull request also controls its own file layout. A `composer.json`
  `config.vendor-dir` can no longer hide a package's autoloaded sources, but
  moving code into `third_party/`, `generated/`, a build-output or dot
  directory, or a directory holding a Composer install still takes it out
  of the score (shown as vendored, generated or excluded coverage, or
  ignored). Review such moves in an untrusted pull request as policy
  changes.
