# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed

- `check:agents` no longer fails on a fresh clone: `AGENTS.md` references
  `LOOSE_ENDS.md`, which is git-ignored on purpose (agent-local backlog), so it
  is now on the validator's `--known-missing` allowlist.
- The hostile-name tests no longer assume every POSIX file system can hold a
  name with a byte that is not UTF-8: APFS (macOS) refuses it like NTFS, so
  `UnrepresentableNamesTest` and `RepoPathsTest` gate those names on a
  file-system probe (`TempDir::holdsInvalidUtf8Names()`) instead of the OS.
- The perf ladders tolerate scheduler noise on loaded CI runners: a rung may
  exceed 2.3 times its predecessor by an absolute 0.5 s, and a cache-reading
  run at or over its 2 s bound is decided by the least of three runs.

## [1.0.0] - 2026-12-04

Initial release: a PHP port of TypeScript
[trellis](https://github.com/jayminwest/trellis) 0.3.0 (ported at `5dc9442`,
synced with upstream `main` through `9647202`). It keeps upstream's report
contract (schema 1.2.0), scoring formula (`0.2.0-provisional`), exit codes and
CLI. See [TypeScript ⇄ PHP parity](docs/ts-php-parity.md) for the differences.

### Added

- Offline, deterministic audit of PHP workspaces with a 0–100 sloppiness index
  (lower is better), traceable score contributions and ranked hotspots.
- Metrics for complexity, structural erosion, duplication and dependency
  cycles.
- Non-scoring inspection of safeguard configuration: hooks, quality tools and
  CI pipelines on GitHub Actions, GitLab CI, CircleCI, Travis CI, Semaphore and
  Jenkins.
- Terminal, JSON and Markdown reports.
- Baseline comparison and declarative failure policies in `trellis.yaml`.
- Opt-in SQLite run history, multi-repository fleet audits, canonical
  configuration drift and brand checks, and a bundled cleanup guide.
- CLI (`trellis`) and PHP SDK (`Trellis\Client\Client`) over one core.
- PHP runtime advisory in the terminal report, from bundled CVE and lifetime
  data.

### Security

- Audited repositories are treated as untrusted: their PHP is never executed or
  autoloaded, reads stay inside the workspace and are size-bounded, and report
  text is escaped for terminals, CI logs and Markdown. See
  [SECURITY.md](SECURITY.md).
