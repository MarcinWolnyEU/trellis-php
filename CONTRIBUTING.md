# Contributing to trellis-php

Thanks for your interest in contributing to trellis-php! This guide covers
everything you need to get started. If you are an AI coding agent, read
[`AGENTS.md`](AGENTS.md) first — it is the canonical agent guide.

trellis-php is a port. Changes that touch measured behaviour must follow
the binding rules in [`docs/porting/conventions.md`](docs/porting/conventions.md)
and be recorded in the package's parity fragment under
[`docs/parity/`](docs/parity/).

## Getting Started

1. **Fork** the repository on GitHub.
2. **Clone** your fork locally:
   ```bash
   git clone https://github.com/<your-username>/trellis-php.git
   cd trellis-php
   ```
3. **Install** dependencies (PHP ≥ 8.3 CLI, Composer 2):
   ```bash
   composer install
   ```
   This also points `core.hooksPath` at `scripts/hooks`, so the pre-commit
   hook runs `composer lint` and `composer analyse`.
4. **Run the CLI** from the checkout:
   ```bash
   php bin/trellis --help
   ```
5. **Create a branch** for your work:
   ```bash
   git checkout -b feat/description-of-change
   ```

Tests that use history need the `pdo_sqlite` extension; `composer
check:coverage` and `composer test:ci` need pcov or Xdebug.

## Branch Naming

Use descriptive branch names with a category prefix:

- `fix/` — Bug fixes
- `feat/` — New features
- `docs/` — Documentation changes
- `refactor/` — Code refactoring
- `test/` — Test additions or fixes

## Build & Test Commands

```bash
composer test                          # run all tests
vendor/bin/pest tests/Scoring          # run one module's suites
composer lint                          # php-cs-fixer check --diff
composer lint:fix                      # php-cs-fixer fix
composer analyse                       # phpstan analyse
composer check:all                     # all quality gates
```

Always run `composer check:all` before submitting a PR.

## Architecture Discipline (api>cli>sdk)

trellis-php keeps **all behavior in one surface-agnostic domain core**
(`src/` namespaces); the CLI (`src/Cli/`) and SDK (`src/Client/`) are thin
pass-throughs (SPEC §13.1). When you add behavior:

- Put the logic in the appropriate core namespace, never in `Cli/` or
  `Client/`.
- Native metrics consume the shared syntax inventory in `Metrics/`; scoring
  stays a pure function of raw metrics. Safeguards and optional provider
  evidence never enter the score (SPEC §5, §7, §16).
- SDK request and response shapes mirror the core's plain arrays.
- The use of sqlite must remain limited to the history feature, while the use of pcov / Xdebug must remain limited to the coverage feature.

## PHP Conventions

- `declare(strict_types=1);` in every file; PSR-4, one `final class` per
  `PascalCase.php`.
- Native types everywhere; PHPDoc array shapes for plain arrays at the JSON
  boundary. PHPStan runs at level 8 with no baseline.
- PER Coding Style, 4-space indentation, 120-column soft limit
  (PHP-CS-Fixer enforces).
- JSON-boundary data keeps upstream's key names and order; an absent
  optional value is an absent key.
- Sort with `strcmp` and explicit comparators; use `Trellis\Support\Num`
  and `Json` where output must match upstream byte for byte.
- Code and tests must pass on Windows and Linux; report paths are
  repo-relative POSIX.

## Testing Conventions

- **No mocks for filesystem or SQLite.** Use real temp dirs
  (`Trellis\Tests\Support\TempDir`) and `:memory:`/temp-file databases.
- Stub only true external process boundaries. Exercise the layers above
  them through real code and fixtures. Tests must run offline; regenerate
  goldens only via their documented update gate.
- Tests live under `tests/<Module>/<Class>Test.php`.
- `describe('<unitUnderTest>')` + `test('verb-led behaviour')` — no
  `should`, no `it()`.
- When porting, every upstream `*.test.ts` gets a behaviourally equivalent
  Pest file; list skipped cases with the reason in the parity fragment.

History renderer goldens are rewritten with
`TRELLIS_UPDATE_HISTORY_GOLDEN=1 vendor/bin/pest tests/History` after
reviewing the intended output change.

## Adding Native Analysis

1. Define versioned metrics and findings in `src/Contract/` (SPEC §6).
2. Implement the analyzer in `src/Metrics/` over the shared syntax
   inventory.
3. Register it in `src/Analysis/` and wire it into `src/Audit/`; represent
   incomplete measurement explicitly.
4. Add fixture tests for measured values, coverage and deterministic output.
5. Update metric documentation and review analyzer/scoring compatibility.
   A change of measurement semantics needs an analyzer version change and a
   corpus re-run ([`docs/corpus-validation.md`](docs/corpus-validation.md)).

Optional tool adapters belong in `src/Providers/` under the controlled
execution contract (SPEC §16). Audits never run target scripts or models.

## Commit Message Style

Use concise, descriptive messages prefixed by area:

```
metrics: count nullsafe property fetches as decisions
safeguards: recognize grumphp.yaml.dist
docs: document declarative policy budgets
```

`fix:` / `feat:` / `docs:` prefixes are also fine when the category is clear.
One concern per commit.

## Pull Request Expectations

- **One concern per PR.** A bug fix, a feature, or a refactor — not all
  three.
- **Tests required.** New features and bug fixes ship with tests.
- **Passing CI.** All PRs must pass `composer check:all` (lint + static
  analysis + tests + ratchets) before merge.
- **Parity recorded.** A change to measured behaviour updates the package's
  parity fragment and, where it binds other packages, the conventions.
- **Description.** Explain what the PR does and why; link relevant GitHub
  issues.

## Reporting Issues

Use [GitHub Issues](https://github.com/MarcinWolnyEU/trellis-php/issues) for
bug reports and feature requests. For security vulnerabilities, see
[`SECURITY.md`](SECURITY.md) — do **not** open a public issue.

## License

By contributing, you agree that your contributions will be licensed under the
[MIT License](LICENSE).
