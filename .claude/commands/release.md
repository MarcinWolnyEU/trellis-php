---
name: release
---

## body

Analyze all changes since the last release and prepare a new version.

Steps:

1. Find the last release tag: `git describe --tags --abbrev=0 2>/dev/null || echo "none"`
2. If there's a previous tag, review changes: `git log <tag>..HEAD --oneline` and `git diff <tag>..HEAD`
3. Determine the version bump level. Follow SemVer: patch for fixes, minor for additive changes, major for breaking changes. **Ask the user before a major bump.**
4. Bump the version in `src/Version.php` (`public const VERSION = 'X.Y.Z';`) by editing the file directly. It is the only version source: `composer.json` carries no `"version"` field (Packagist reads the Git tags), and there is no version-bump script. The report goldens embed it as `analyzerVersion`, so regenerate `tests/Report/__golden__` through the recipe in `docs/parity/report.md` §4 (needs Bun and an upstream trellis checkout); the diff must be version strings only.
5. Update `CHANGELOG.md` — move items from `[Unreleased]` to a new `[X.Y.Z] — YYYY-MM-DD` section grouped under Added / Changed / Fixed / Deprecated / Removed / Security. The release workflow (`.github/workflows/publish.yml`) refuses to tag when the newest `## [X.Y.Z]` heading differs from `src/Version.php`.
6. Update `CLAUDE.md` / `AGENTS.md` if command counts, the module layout, or conventions changed.
7. Update `README.md` if the CLI reference, install instructions, or stats changed.
8. Run the gate suite (`composer lint && composer analyse && composer test && composer check:all`) and confirm it exits 0.
9. COMMIT YOUR CHANGES (`release: trellis-php X.Y.Z`)! Then present a summary of all changes made. Do not push unless the user asks; pushing `main` triggers the version-gated release workflow, which pushes the `vX.Y.Z` tag and creates the GitHub release — Packagist picks the new version up from the tag.
