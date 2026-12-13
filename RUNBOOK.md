# RUNBOOK.md

Operational procedures for `trellis-php`. For day-to-day development
conventions see [`AGENTS.md`](AGENTS.md); for architecture see
[`docs/architecture.mmd`](docs/architecture.mmd) and [`SPEC.md`](SPEC.md).

This runbook covers:

1. Cutting a release.
2. Triaging a failed release run.
3. Rolling back a bad release.

Key facts:

- **Package:** `marcinwolnyeu/trellis-php` on Packagist
- **Repository:** `https://github.com/MarcinWolnyEU/trellis-php`
- **Primary branch:** `main`
- **Release workflow:** `.github/workflows/publish.yml` ("Release",
  version-gated)
- **Version source (the only one):** `src/Version.php`
  `Trellis\Version::VERSION`. `composer.json` carries no `"version"` field;
  Packagist reads versions from Git tags.
- **Changelog:** `CHANGELOG.md` (Keep a Changelog)
- **Distribution:** a `vX.Y.Z` tag. There is no registry upload; Packagist
  picks the tag up through its GitHub integration.
- **Package smoke test:** none yet (the `smoke-package` peer is an open
  item in [`docs/ts-php-parity.md`](docs/ts-php-parity.md)); §1.6 is the
  manual install check.

## Pre-flight (do once per machine)

- `php --version` ≥ 8.3 and `composer --version` ≥ 2.
- `gh auth status` → authenticated, with `repo` + `workflow` scopes.
- `git remote -v` shows the canonical origin.
- The Packagist package page lists the GitHub repository and shows
  automatic updates enabled (GitHub hook).
- Local working tree on `main`, fully up to date, `git status` clean.

## 1. Release procedure

Cut releases from `main` only. Never tag a feature branch. The `/release`
slash command (`.claude/commands/release.md`) automates §1.1–§1.3.

### 1.1 Decide the version

Follow [SemVer](https://semver.org): breaking changes go in MAJOR, additive
changes in MINOR and fixes in PATCH.

Version 1.0.1 tracks upstream trellis 0.3.0 (ported at `5dc9442`, synced
with upstream `main` through `9647202`). If a release deliberately tracks a
newer upstream version, say so in its CHANGELOG entry and in
`docs/ts-php-parity.md` (its "Upstream sync" section records every sync).

### 1.2 Update the version

Edit `src/Version.php`:

```php
public const VERSION = 'X.Y.Z';
```

`Trellis\Contract\Version::ANALYZER_VERSION` aliases this constant, so the
analyzer version in every report moves with it. Confirm with `git diff`.

### 1.3 Update the changelog

`CHANGELOG.md` must have a dated entry for the new version as its **first**
release heading, with items moved out of `[Unreleased]`:

```markdown
## [X.Y.Z] — YYYY-MM-DD

### Added
- ...

### Changed
- ...

### Fixed
- ...
```

Group under standard headings (Added / Changed / Fixed / Deprecated /
Removed / Security). Link entries to GitHub issues (`#NNN`). Commit the
version and changelog together:

```bash
git add src/Version.php CHANGELOG.md
git commit -m "release: trellis-php X.Y.Z"
```

A dated `## [X.Y.Z]` heading that matches `VERSION` is the release trigger:
the first push to `main` that carries it tags the release. Keep work under
`## [Unreleased]` until the release is ready.

### 1.4 Final gate check

```bash
composer install
composer validate --strict
composer lint
composer analyse
composer test
composer check:all
```

All must exit 0. If any fails, **stop** — fix locally and re-run.

### 1.5 Push to main

```bash
git push origin main
```

Pushing triggers `.github/workflows/publish.yml`, which:

1. In the read-only `verify` job, installs dependencies with
   `shivammathur/setup-php` (PHP 8.3) and re-runs `composer lint`,
   `composer analyse` and `composer test`.
2. In the `release` job (`needs: verify`, the only one with
   `contents: write`; it installs nothing and runs no PHP), reads `VERSION`
   from `src/Version.php` as text, requires it to be `X.Y.Z`, and skips the
   release when the tag `vX.Y.Z` already exists.
3. Requires `CHANGELOG.md`'s newest `## [X.Y.Z]` heading to equal `VERSION`
   (no `CHANGELOG.md` at all is a notice, not a failure).
4. Pushes the tag `vX.Y.Z`.
5. Creates a GitHub release whose body is that CHANGELOG section (or
   generated notes when the section is empty).

Packagist then publishes `X.Y.Z` from the tag. Watch the run live:

```bash
gh run watch
```

### 1.6 Post-release sanity

```bash
git pull --tags
git tag --list | tail -5                         # confirm vX.Y.Z is present
gh release view vX.Y.Z                           # confirm the release page renders
composer show --all marcinwolnyeu/trellis-php    # confirm Packagist lists X.Y.Z
```

Smoke-install in a clean directory and run a real audit — the published
package must measure a workspace, not just boot:

```bash
mkdir /tmp/trellis-smoke && cd /tmp/trellis-smoke
composer init --no-interaction --name smoke/trellis
composer require --dev marcinwolnyeu/trellis-php:X.Y.Z
mkdir -p fixture/src
printf '<?php\n\nfunction one(): int\n{\n    return 1;\n}\n' > fixture/src/one.php
vendor/bin/trellis --version
vendor/bin/trellis audit fixture --json | head -20
```

The audit must exit `0` and print a §6.4 report whose `analyzerVersion`
matches the release. The audit is offline and stateless — no Git, network
or database needed — so a clean-directory run is a faithful install check.

## 2. Triage of a failed release run

When `.github/workflows/publish.yml` exits non-zero:

### 2.1 Read the log

```bash
gh run view --log-failed
```

| Symptom | Likely cause | Fix |
|---------|--------------|-----|
| `Version mismatch! src/Version.php=X.Y.Z CHANGELOG.md newest release=A.B.C` | `VERSION` and the newest CHANGELOG heading disagree | Sync them, push a fix commit. |
| Notice `CHANGELOG.md has no release heading yet — not releasing X.Y.Z` | `CHANGELOG.md` has only `## [Unreleased]` while `vX.Y.Z` is untagged | Expected until the first release entry exists; nothing is tagged. Add the dated entry when the release is ready (§1.3). |
| `Version mismatch! … newest release=A.B.C` | The newest `## [A.B.C]` heading names a different version than `src/Version.php` | Bump one of them so they agree (§1.3). |
| `composer lint` / `composer analyse` / `composer test` failure | Local greens diverged from CI | Reproduce with `composer check:all`; do **not** force-push to `main`. |
| `git push origin vX.Y.Z` rejected | The tag exists remotely but not in the checkout the version check saw | Fetch tags; if the tag is correct, only the release step is missing (§2.3). |
| `gh release create … already exists` | A prior run left a release for the tag | Delete the orphan release in the UI or keep it; re-run. |
| Tag and release exist, Packagist lacks the version | GitHub hook missing or Packagist update failed | Trigger "Update" on the Packagist package page; check the hook in the repository settings. |

### 2.2 Re-run the workflow

After the fix commit lands on `main`:

```bash
gh workflow run publish.yml --ref main
```

Or push a no-op commit (`git commit --allow-empty -m "release: retry"`).

### 2.3 If the release half-succeeded

If the tag was pushed but `gh release create` failed (or the reverse), **do
not delete the tag**. Instead:

- Create the missing GitHub release manually:
  ```bash
  gh release create vX.Y.Z --notes-file <(awk '/^## \[X.Y.Z\]/{f=1;next} f&&/^## \[/{exit} f' CHANGELOG.md)
  ```
- Or, if the release exists but the tag is missing:
  ```bash
  git tag vX.Y.Z && git push origin vX.Y.Z
  ```

Record the deviation in a GitHub issue.

## 3. Rollback

A rollback never means deleting a tag: Composer lock files pin the tag's
commit, and Packagist removes a version whose tag disappears. Rollback means
**publishing a corrective version**.

### 3.1 Decide the severity

- **Critical** (data loss, security, total breakage): cut a new patch
  reverting the change, under 30 minutes.
- **High** (regression on a common path): cut a patch within the day.
- **Medium/Low**: fix forward on the next planned release.

### 3.2 Revert the offending commits

```bash
git checkout main && git pull
git log --oneline -10
git revert <bad-sha>           # new commit, preserves history
```

### 3.3 Cut a follow-up release

Follow §1.1–§1.5. Note the rollback explicitly in `CHANGELOG.md`:

```markdown
## [X.Y.(Z+1)] — YYYY-MM-DD

### Fixed
- Reverted <bad-commit-summary> from X.Y.Z which caused <symptom>.
  Tracking in #NNN.
```

### 3.4 Flag a dangerous version

Composer has no per-version deprecation. For a security-relevant release,
publish a GitHub security advisory for the affected version range;
`composer audit` reports it once the advisory database carries it.

### 3.5 Communicate

- Add a banner to the GitHub release notes for `vX.Y.Z`:
  `> This release contains a regression. Use vX.Y.(Z+1) or later.`
- File a GitHub issue with root cause and remediation links.

## Appendix — Common commands

```bash
# Inspect recent releases
git tag --sort=-creatordate | head -5
gh release list --limit 5

# Inspect a failing workflow run
gh run list --workflow=publish.yml --limit 5
gh run view <run-id> --log-failed
gh run rerun <run-id> --failed
```

## Appendix — Pre-release checklist (copy into the release PR body)

- [ ] `src/Version.php` updated to X.Y.Z.
- [ ] `CHANGELOG.md` has a dated `[X.Y.Z]` section as its first release heading.
- [ ] `composer check:all` exits 0 locally.
- [ ] `gh run watch` confirmed the release workflow succeeded.
- [ ] `composer show --all marcinwolnyeu/trellis-php` lists X.Y.Z.
- [ ] Smoke install in a clean directory succeeds.
- [ ] GitHub release page renders the changelog section correctly.

## Provider evidence

No provider adapter ships in this release line (SPEC §16; phase 1 is seams
only), so there is no tool preparation or provider acceptance step. When an
adapter lands, its preparation, pinned digests and acceptance procedure are
added here.
