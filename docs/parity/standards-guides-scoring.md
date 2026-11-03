# Parity: standards, guides, scoring

Package: the scoring formula, the bundled task guides, and the standards
capabilities (canonical-config drift, manifest, brand check). Upstream
trellis @ `5dc9442` modules `src/scoring/`, `src/guides/`, `src/standards/`
plus `docs/brand-standard.md`. Paths: `src/Scoring/**`, `src/Guides/**`,
`src/Standards/**`, `tests/Scoring/**`, `tests/Guides/**`,
`tests/Standards/**`, `docs/brand-standard.md`, this file. Design authority:
SPEC §3.4, §7, §7.1, §11, §12.

**Verification beyond the unit tests.** The PHP ports were run side by side
with the unmodified upstream TypeScript under Bun (a throwaway harness in the
session scratchpad, not committed). Results: `scoreSloppiness` gave identical
output, numbers and explanation strings included, on 400 random
complete-metric fixtures and 300 random mixed-state fixtures. `driftRepo`,
run against the PHP canonical set, gave identical reports on 600 random
mutated target repos (CRLF/CR endings, BOMs, invalid UTF-8, numeric JSON
keys, invalid or empty JSON/YAML, template heading edits, allowed deltas).
`renderDriftTerminal`, `renderDriftMarkdown` and `JSON.stringify(report,
null, 2)` were byte-identical. Upstream `loadManifest` also accepts the new
`manifest.yaml`.

## 1. File map

| upstream | trellis-php |
|---|---|
| `src/scoring/formula.ts` | `src/Scoring/Formula.php` |
| `src/scoring/sloppiness.ts` | `src/Scoring/Sloppiness.php` |
| `src/scoring/index.ts` | (barrel, no peer; autoload) |
| `src/scoring/formula.test.ts` | `tests/Scoring/FormulaTest.php` |
| `src/scoring/sloppiness.test.ts` | `tests/Scoring/SloppinessTest.php` |
| `src/scoring/count-calibration.test.ts` | `tests/Scoring/CountCalibrationTest.php` |
| `src/guides/index.ts` | `src/Guides/Guides.php` (`GUIDE_NAMES`, `getGuide`), `src/Guides/GuideError.php` |
| `src/guides/cleanup.ts` | `src/Guides/Cleanup.php` (`CLEANUP_GUIDE`, text adapted to PHP) |
| `src/cli/guide.test.ts` (core-level cases) | `tests/Guides/GuidesTest.php` |
| `src/standards/drift.ts` | `src/Standards/Drift.php`, `src/Standards/DriftError.php` |
| `src/standards/drift-report.ts` | `src/Standards/DriftReport.php` |
| `src/standards/drift-states.ts` | `src/Standards/DriftStates.php` |
| `src/standards/manifest.ts` | `src/Standards/Manifest.php`, `src/Standards/ManifestError.php`, `src/Standards/ManifestSchema.php` (the zod schemas) |
| `src/standards/brand.ts` | `src/Standards/Brand.php` |
| (none) | `src/Standards/JsText.php`: internal helper for JS string semantics (UTF-8 decode, `\s`, `.`, trim, pad) |
| `src/standards/index.ts` | (barrel, no peer) |
| `src/standards/manifest.yaml` | `src/Standards/manifest.yaml` (new PHP set, version `1.0.0`) |
| `src/standards/canonical/*.canon` | `src/Standards/canonical/*.canon` (see §3 for the set) |
| `src/standards/__golden__/drift.json` | `tests/Standards/__golden__/drift.json` (regenerated, PHP paths) |
| `src/standards/drift.test.ts` | `tests/Standards/DriftTest.php` |
| `src/standards/drift-report.test.ts` | `tests/Standards/DriftReportTest.php` |
| `src/standards/drift-states.test.ts` | `tests/Standards/DriftStatesTest.php` |
| `src/standards/manifest.test.ts` | `tests/Standards/ManifestTest.php` |
| `src/standards/brand.test.ts` | `tests/Standards/BrandTest.php` |
| `docs/brand-standard.md` | `docs/brand-standard.md` (adapted to Composer and symfony/console) |
| (none) | `src/Standards/.gitattributes` (`canonical/** -text`), `tests/Standards/.gitattributes` (`__golden__/** -text`) |

### Public API (for the CLI/SDK/audit/fleet waves)

- `Formula::SCORING_VERSION` (`'0.2.0-provisional'`), `Formula::SCORING_FORMULA`
  (array constant, upstream shape and key order), `Formula::clamp01`,
  `normalizeTerm`, `normalizeCount`, `roundHalfUp(): int`,
  `apportionPoints(total, list<{key, exact}>): array<string,int>`.
- `Sloppiness::scoreSloppiness(list<MetricValue> $metrics): array` returns the
  SloppinessScore shape: `{scoringVersion, provisional, direction, index,
  partial, missing, dimensions[], score{index, direction, partial,
  contributions[{dimension, points, metricIds}]}}`.
- `Guides::GUIDE_NAMES`, `Guides::getGuide(string): array{name, content}`,
  which throws `GuideError` (message `Unknown guide. Supported guides: cleanup.`).
- `Drift::driftRepo(string $repoPath, array $opts = []): array` returns a
  DriftReport (opts: `canonicalVersion`, `allowedDeltas`, `repoId`,
  `manifestDir`, `canonicalDir`) and throws `DriftError` / `ManifestError`.
  Also `Drift::resolveCanonicalVersion(?string, ?string, string)`.
- `DriftReport::renderDriftTerminal(array)`, `renderDriftMarkdown(array)`.
  The JSON projection is `Json::pretty($report)`.
- `DriftStates::DRIFT_STATES`, `FAILING_DRIFT_STATES`, `hasFailingDrift(summary)`,
  `failingDriftCount(summary)`.
- `Manifest::loadManifest(?dir)`, `verifyManifest`, `readCanonical`,
  `canonicalStoragePath`, `hashContent`, constants `CANONICAL_DIR`,
  `CANONICAL_SUFFIX`, `MANIFEST_FILE` (owned by `ManifestError`),
  `MATCHER_KINDS` (owned by `ManifestSchema`);
  `ManifestSchema::safeParseManifest/safeParseFile(mixed)`.
- `Brand::BRAND_RULES`, `Brand::checkBrand(string): array{repo, rules, findings[{rule, detail}]}`.

## 2. Behavioural differences

### Scoring

- **Explanation numbers are exact JS ports.** Upstream formats numbers as
  `String(Number(x.toFixed(6)))`. `Sloppiness` delegates to
  `Num::toFixed()` and `Num::jsString()`, which are exact JS ports. An
  earlier `number_format`-based `Num::toFixed` disagreed with JS on 1527 of
  60012 random values, for example printing `50.000001` instead of `50` for
  a saturated density with a tiny count; a test pins that case.
- The pure helpers return `float` and `roundHalfUp` returns `int`, so
  integral results are `50.0`, not `50`. JSON prints both as `50`. Tests
  assert `50.0`.
- `apportionPoints` returns an ordered `array<string,int>`, the peer of
  `Map`. A numeric-string key would become an int key; dimension ids are
  never numeric.
- `Formula::SCORING_VERSION` is an alias of
  `Trellis\Contract\Version::SCORING_VERSION`. A duplicate metric id throws `InvalidArgumentException` (upstream: `Error`)
  with the same message.
- An absent `value` is detected with `isset`, so a `null` value counts as
  absent. The contract never allows `null` there.

### Guides

- `getGuide` returns the plain array `{name, content}`. `GuideError` extends
  `RuntimeException`.
- The cleanup text keeps upstream's five numbered steps, headings, order and
  rules, adapted to PHP:
  - the title is `# trellis-php cleanup guide`;
  - the `vendor/bin/trellis` invocation is mentioned;
  - project checks are given as `composer test`, Pest/PHPUnit, PHPStan and
    PHP-CS-Fixer;
  - production and test code are named as `src/` and `tests/`/`*Test.php`;
  - the examples of gaming the score use PHP source-set moves (`vendor/`,
    `generated/`, `stubs/`, `*.stub.php`);
  - the guide states that audits never load the target's code, `vendor/` or
    autoloader.

  Commands, flags and exit-code semantics are unchanged.

### Standards: drift and manifest

- **Target files are data.** JSON and YAML are parsed; every other matcher
  compares bytes or text. Nothing in the target is included, evaluated or
  autoloaded. This holds in particular for `.php-cs-fixer.dist.php`, which a
  test proves.
- **JS semantics are emulated so results match upstream byte for byte**:
  - Files are decoded as `Buffer#toString()` does, with invalid UTF-8
    replaced by U+FFFD.
  - JSON objects decode to `stdClass`, so `{}` and `[]` stay distinct.
  - Object keys iterate in `Object.keys` order: array-index keys ascending,
    then insertion order.
  - Numbers compare by value (`100 == 1.0e2`).
  - JS `\s`, `.`, `trim` and `toLowerCase` have peers (`JsText`,
    `mb_strtolower`).
- **YAML is parsed by symfony/yaml in place of js-yaml**
  (`PARSE_OBJECT_FOR_MAP`), with three emulations, each found by the
  cross-check:
  - a leading BOM is stripped;
  - input of only spaces plus at most one line break is "no document", which
    makes the target invalid YAML; comment-only or `---` input is a `null`
    document;
  - whitespace-only lines containing tabs, which js-yaml accepts and
    symfony/yaml rejects, are blanked on a retry after a parse failure.

  Remaining theoretical differences, none of them reachable with the bundled
  `dependabot.yml`:
  - js-yaml turns timestamps into `Date` objects, which all deep-equal each
    other upstream; symfony/yaml turns them into int timestamps;
  - `!!binary`, `!!set` and `!!omap` tags;
  - YAML 1.1 octal literals;
  - JS prototype keys such as `toString` in canonical objects;
  - JSON lone-surrogate escapes, which PHP rejects.
- Manifest schemas: zod `manifestSchema`/`manifestFileSchema` are
  `ManifestSchema::manifest()`/`manifestFile()`, built on the contract
  schema library (`Trellis\Contract\Schema\Z`), so issue paths and messages
  are zod's. The wrappers `safeParseManifest`/`safeParseFile` return
  `{success, data}` or `{success: false, issues: [{path, message}]}`; they
  give strictly identical results to the earlier hand-written validator on
  43 probe inputs. `ManifestError` reports the first issue, as upstream
  does.
- `readCanonical` throws `RuntimeException` (upstream: `ENOENT`).
  `hashContent` hashes PHP byte strings, which are the only kind PHP has.
- An unknown matcher kind in `compareContent` throws `DriftError`. The
  schema already rules this out; it replaces TypeScript's exhaustive switch.
- Byte tracking across platforms: the canonical bytes are LF, guarded by
  `src/Standards/.gitattributes` (`-text`) and a test. The golden file is
  guarded the same way.

### Standards: brand (PHP mapping)

| rule | upstream (npm / commander) | trellis-php (Composer / symfony/console) |
|---|---|---|
| `bin-pair` | `package.json` `bin` keys; long name = name minus `@scope/` and `-cli` | `composer.json` `bin` (string or list); bin names = basenames, deduplicated; long name = name minus `vendor/` and any trailing `-cli`/`-php` suffixes (`marcinwolnyeu/trellis-php` gives `trellis`) |
| `description` | `package.json` `description`: one line, no `Extended_Pictographic` | same rule on `composer.json`; message `composer.json has no description` |
| `readme-badges` | npm `img.shields.io/npm/v/`, CI `actions/workflows/…/badge.svg`, license `img.shields.io/badge/license` | **Packagist** `img.shields.io/packagist/v/`, same CI, license also accepts `img.shields.io/packagist/l/` |
| `commands` | `.command("prime"\|"onboard"\|"setup")` in `src/**/*.ts`, minus `*.test.ts` and `node_modules` | `#[AsCommand(name: '…')]` / `#[AsCommand('…')]`, `->setName('…')`, `new [\…\]Command('…')`, `static [?string] $defaultName = '…'` in `src/**/*.php`; skips test files and dirs (conventions §6.1), vendored dirs, Blade and symlinked dirs. `\b` after the name is kept, so `setup:claude` satisfies `setup` |

`Application::register('…')` is deliberately not recognized: the name is
too generic for a text scan. A `README.md` that is a directory reads as
missing, where upstream throws `EISDIR`; the check promises never to throw
on a nonconforming repo.

### Complexity refactor (2026-11-27, sloppiness < 10)

Behaviour unchanged:

- `Sloppiness::scoreSloppiness()` → private `metricsById()` (the duplicate-id
  throw), `missingMetricIds()`, `anyIncomplete()` and
  `withApportionedPoints()`. Every constant, the summation order of the exact
  total and every computed number are identical.
- `Drift::deepEqual()` → `arraysEqual()` and `objectsEqual()`.
- Import cycle `Manifest` → `ManifestError` / `ManifestSchema` → `Manifest`
  broken at the constants' owners: `ManifestError::MANIFEST_FILE` (the name
  every message carries) and `ManifestSchema::MATCHER_KINDS` (the closed
  list the schema enforces). `Manifest::MANIFEST_FILE` and
  `Manifest::MATCHER_KINDS` stay public with the same values, now aliases of
  those, so the dependency runs one way (`Manifest` → both).

### Security hardening (2026-12, untrusted pull requests audited in CI)

- `drift` reads a target file only when its real path is inside the
  repository and it is at most `Drift::MAX_TARGET_BYTES` (1 MiB); otherwise
  the file is `drift` with one whole-file divergence ("resolves outside the
  repository; not read" / "is larger than … bytes; not read").
- `brand`'s command check reads `src/**/*.php` only inside the repository,
  at most `Brand::MAX_SOURCE_BYTES` (1 MiB) per file and
  `MAX_SOURCE_BYTES_TOTAL` (32 MiB) in all.
- `brand` reads `composer.json` and `README.md` through
  `Support\BoundedRead` (real path inside the repository, at most 1 MiB).
  An existing file that fails either check is not read; its rules report
  "<file> is not read: it resolves outside the repository or is larger than
  1048576 bytes" instead of quoting the link target's `name`, `bin` or
  `description`.
- Drift and brand renderers pass every string through
  `Untrusted::visible()` (terminal) or `markdown()`/`codeSpan()`.

## 3. No direct peer

- **The canonical set is replaced, not ported.** The PHP set started at
  manifest version **`1.0.0`** and does not continue upstream's TS/os-eco
  version line. It is now at **`1.0.1`**: `ci.yml` 1.0.1 adds the
  `if: always()` timing and quality-metrics summaries and lists the
  `pdo_sqlite` and `pcov` extensions explicitly. Files and matchers:

  | path (upstream peer) | matcher | why |
  |---|---|---|
  | `.php-cs-fixer.dist.php` (`biome.json`) | `text` | Executable PHP is never evaluated, so it is compared as normalized text. Local rules go in `.php-cs-fixer.php`, which PHP-CS-Fixer prefers. |
  | `phpstan.neon.dist` (`tsconfig.base.json`) | `text` | NEON is not YAML (tabs, entities) and there is no NEON parser dependency. Additions go in `phpstan.neon`, which includes the `.dist` file. |
  | `phpunit.xml.dist` (`bunfig.toml`) | `text` | No XML subset matcher exists. Overrides go in `phpunit.xml`. |
  | `.jscpd.json` | `json-subset` | `format: ["php"]` plus a nested `formatsExts` map, which exercises structural paths. |
  | `.github/workflows/ci.yml` | `text` | `shivammathur/setup-php` (PHP 8.3, extensions `pdo_sqlite` and `pcov`, pcov coverage), `composer validate --strict`, `composer install`, `composer check:all`, `composer test:ci`, `if: always()` runs of `composer report:test-timing` and `report:quality-metrics`, then uploads of `test-results/junit.xml` and `coverage/clover.xml`. |
  | `.github/dependabot.yml` | `yaml-subset` | `composer` and `github-actions` ecosystems with the same cooldowns. |
  | `AGENTS.md` | `template` | Same `##` sections. Content is PHP-specific (Composer scripts, PSR-4, PER-CS, PHPStan level 9, Pest naming). Seeds and Mulch references are removed. |
  | `scripts/hooks/pre-commit` | `exact` | `composer lint` and `composer analyse`. |

  All five matcher kinds stay exercised.
- Dropped files:
  - `biome.json`, `tsconfig.base.json`, `knip.json` and `bunfig.toml` are TS
    tooling;
  - `.seeds/config.yaml` is dropped because the project owner excluded
    seeds, mulch and warren from the port;
  - knip has no canonical PHP file, because its peer
    (shipmonk/dead-code-detector) is a PHPStan extension configured in a
    repo's own `phpstan.neon`.
- The brand commands (`prime`, `onboard`, `setup`) are kept as the
  standard's vocabulary.

## 4. Tests

`vendor/bin/pest tests/Scoring tests/Guides tests/Standards`: 132 passed
(479 assertions).

| upstream suite | ported | skipped / changed | added |
|---|---|---|---|
| `formula.test.ts` (11) | 11 | `toBeCloseTo(1, 12)` becomes `toEqualWithDelta(1, 5e-13)` | equality with `Trellis\Contract\Version::SCORING_VERSION` |
| `sloppiness.test.ts` (16) | 16, using the contract `Report::score()` and `Config::auditConfig()` schemas | none | exact explanation strings, including the `toFixed` edge |
| `count-calibration.test.ts` (4) | 4 | none | none |
| `cli/guide.test.ts` (5) | 3 core cases: canonical content without workspace writes, ignores target config and scripts, unknown names | Process-spawning cases (`--md`/`--json` output, help text, exit 1, conflicting flags) and SDK `guide()` equality are deferred to the CLI/SDK wave | 3 content tests: structure, PHP adaptation, LF |
| `drift.test.ts` (26) | 26 with PHP fixtures (`biome.json` becomes `.jscpd.json` `formatsExts`; `bunfig.toml` becomes `phpstan.neon.dist`) | none | 13: determinism, directory-as-file, CRLF for exact and text, executable PHP never run, numbers by value, `{}` vs `[]`, dotted-prefix deltas, YAML extra, YAML BOM/CRLF/tab line, invalid and document-free YAML, heading normalization and fences, `<<TOKEN>>` wildcards |
| `drift-report.test.ts` (8) | 8 | golden regenerated after review (repo `acme-ledger`, PHP paths) | exact terminal layout, markdown edges |
| `drift-states.test.ts` (3) | 3 | none | vocabulary constants |
| `manifest.test.ts` (22) | 21 | "stable across string and byte inputs" has no PHP meaning (one string type) and becomes an exact-bytes test; version pin is `1.0.0`; required files are the PHP set | no TS or seeds files shipped, schema key order, executable configs matched as text, LF bytes, YAML syntax error, zod-style messages |
| `brand.test.ts` (7) | 7 with a Composer/symfony fixture | none | 6: `-php`/`-cli` suffix stripping, bin basenames and dedupe, Packagist license badge vs npm badge, every registration form, look-alike calls, invalid `composer.json` never executes code |

## 5. Open items

- **CLI wave 4:** the `trellis drift`, `standards`, `brand` and `guide`
  wrappers should map `DriftError`/`ManifestError`/`GuideError` to exit 1,
  `--fail-on drift` to `DriftStates::hasFailingDrift`, and
  `--fail-on findings` to non-empty brand findings. The CLI-level guide
  tests should be ported there.
- **Dogfooding:** at canonical set 1.0.1, `driftRepo` over trellis-php
  itself reports 7 files matching and only `AGENTS.md` missing.
  `.github/workflows/ci.yml` is a verbatim copy of the canonical bytes and
  passes `php scripts/check-ci-parity.php`. An `AGENTS.md` that keeps the
  canonical `##` sections is still to do.
- **Brand on trellis-php itself:** the long name is now `trellis`, but
  `bin-pair` still fails because `bin/trellis` has no short alias. The
  package also fails `readme-badges` (no README yet) and `commands`.
