# Parity: contract (schemas, contracts, config, provider capabilities)

Package: the foundation every other package builds on — the in-house zod-like
validator, the §6/§16 versioned contracts, `trellis.yaml` loading and the
supported-provider capability table. Upstream: trellis @ `5dc9442` (0.3.0),
zod 4.4.3. Paths: `src/Contract/**`, `src/Config/**`,
`src/Providers/Capabilities.php`, `tests/Contract/**`, `tests/Config/**`,
`tests/Providers/**`, this file. Design authority: upstream `SPEC.md` §3, §6,
§7, §9, §16.2, §16.6, `docs/hotspot-identity.md`; PHP semantics:
`docs/porting/conventions.md`.

## 1. File map

| upstream | trellis-php |
|---|---|
| `zod` (npm, 4.4.3 — the subset upstream uses) | `src/Contract/Schema/*` (`Z` factory, `Schema` base, `StringSchema`, `NumberSchema`, `BooleanSchema`, `LiteralSchema`, `EnumSchema`, `ArraySchema`, `TupleSchema`, `ObjectSchema`, `RecordSchema`, `UnionSchema`, `DiscriminatedUnionSchema`, `OptionalSchema`, `NullableSchema`, `DefaultSchema`, `UnknownSchema`, `SchemaError`, `SafeParseResult`, `RefinementContext`, `Issues`, `JsRegex`, `SchemaCache`, internals `Payload`, `Check`, `LengthChecks`, `ValueSet`, `Undefined`) |
| `src/contract/primitives.ts` | `src/Contract/Primitives.php` (+ shared `isSortedUnique`, see §2) |
| `src/contract/states.ts` | `src/Contract/States.php` |
| `src/contract/version.ts` | `src/Contract/Version.php` |
| `src/contract/metric.ts` | `src/Contract/Metric.php` |
| `src/contract/finding.ts` | `src/Contract/Finding.php` |
| `src/contract/safeguard.ts` | `src/Contract/Safeguard.php` |
| `src/contract/coverage.ts` | `src/Contract/Coverage.php` |
| `src/contract/hotspot-identity.ts` | `src/Contract/HotspotIdentity.php` |
| `src/contract/clone-evidence.ts` | `src/Contract/CloneEvidence.php` |
| `src/contract/line-overlap.ts` | `src/Contract/LineOverlap.php` |
| `src/contract/provider.ts` | `src/Contract/Provider.php` |
| `src/contract/analysis.ts` | `src/Contract/Analysis.php` |
| `src/contract/analysis-result.ts` | `src/Contract/AnalysisResult.php` |
| `src/contract/evidence.ts` | `src/Contract/Evidence.php` |
| `src/contract/architecture-policy.ts` | `src/Contract/ArchitecturePolicy.php` (request schema renamed `deptracProviderRequest`) |
| `src/contract/reachability-policy.ts` | `src/Contract/ReachabilityPolicy.php` (request schema renamed `deadCodeDetectorProviderRequest`) |
| `src/contract/config.ts` | `src/Contract/Config.php` |
| `src/contract/report.ts` | `src/Contract/Report.php` |
| `src/contract/index.ts`, `src/config/index.ts` | — (barrels; autoload) |
| `src/config/load.ts` | `src/Config/Load.php`, `src/Config/ConfigError.php` |
| `src/providers/capabilities.ts` | `src/Providers/Capabilities.php` |
| `src/contract/report.fixtures.ts` | `tests/Contract/Fixtures/ReportFixtures.php` |
| `src/contract/analysis-result.fixtures.ts` | `tests/Contract/Fixtures/AnalysisResultFixtures.php` |
| (local `baseReport` etc. of the three report tests) | `tests/Contract/Fixtures/SampleReports.php`; spread helpers `tests/Contract/Fixtures/Arr.php` |
| `src/contract/version.test.ts` | `tests/Contract/VersionTest.php` |
| `src/contract/metric.test.ts` | `tests/Contract/MetricTest.php` |
| `src/contract/finding.test.ts` | `tests/Contract/FindingTest.php` |
| `src/contract/safeguard.test.ts` | `tests/Contract/SafeguardTest.php` |
| `src/contract/hotspot-identity.test.ts` | `tests/Contract/HotspotIdentityTest.php` |
| `src/contract/clone-evidence.test.ts` | `tests/Contract/CloneEvidenceTest.php` |
| `src/contract/evidence.test.ts` | `tests/Contract/EvidenceTest.php` |
| `src/contract/provider.test.ts` | `tests/Contract/ProviderTest.php` |
| `src/contract/analysis.test.ts` | `tests/Contract/AnalysisTest.php` |
| `src/contract/analysis-result.test.ts` | `tests/Contract/AnalysisResultTest.php` |
| `src/contract/analysis-result.states.test.ts` | `tests/Contract/AnalysisResultStatesTest.php` |
| `src/contract/architecture-policy.test.ts` | `tests/Contract/ArchitecturePolicyTest.php` |
| `src/contract/reachability-policy.test.ts` | `tests/Contract/ReachabilityPolicyTest.php` |
| `src/contract/config.test.ts` | `tests/Contract/ConfigTest.php` |
| `src/contract/report.test.ts` | `tests/Contract/ReportTest.php` |
| `src/contract/report-versions.test.ts` | `tests/Contract/ReportVersionsTest.php` |
| `src/contract/report-evidence.test.ts` | `tests/Contract/ReportEvidenceTest.php` |
| `src/config/load.test.ts` | `tests/Config/LoadTest.php` |
| `src/providers/capabilities.test.ts` | `tests/Providers/CapabilitiesTest.php` |
| (zod itself) | `tests/Contract/Schema/SchemaTest.php` (messages, abort rule, normalization, `dump`, formatter, `JsRegex`) |

Naming: zod schema constants become static methods without the `Schema`
suffix (`metricValueSchema` → `Metric::metricValue()`), exported constants
become class constants, exported functions keep their camelCase name. One
exception: `capabilities.ts` exports both `providerCapabilityStatusSchema`
and the lookup `providerCapabilityStatus()`, so the schema keeps its suffix
(`Capabilities::providerCapabilityStatusSchema()`).

## 2. Behavioural differences

### Schema engine (peer of zod 4.4.3)

- **Messages are zod's.** `Issues::message()` reproduces zod 4.4.3's English
  locale (fetched from the published `zod@4.4.3` package) for every issue
  code the contracts produce, including the 4.4 discriminated-union message
  `Invalid discriminator value. Expected '1.0.0' | '1.1.0' | '1.2.0'` that
  upstream's "names the supported versions" test relies on.
- **Abort rule is zod's.** Type/structural issues (`invalid_type`,
  `invalid_value`, `unrecognized_keys`, `invalid_key`, `invalid_union`, tuple
  length) abort the enclosing schemas' checks; check issues (lengths, bounds,
  patterns, `refine`, `superRefine`) do not, so an object's `superRefine`
  still runs when a field only failed e.g. `min(1)`. Length checks are
  `when`-guarded (run on any string/list unless explicitly aborted);
  `.int()` failures abort explicitly. Issue order = zod's (shape fields in
  order, then the object's unknown-key issue, then its refinements).
- **Output key order = schema shape order** (zod rebuilds objects from the
  shape). `extend()` appends new keys, so e.g. an evidence report parses to
  `…, safeguards, run, evidence`. Absent optional keys stay absent; an
  explicit `null` is a present value (rejected unless `nullable()`).
- **JSON value model.** Objects/records accept map arrays, the empty array
  and `stdClass`; a non-empty list is a JSON array (rejected as an object).
  An empty PHP array is accepted as both `[]` and `{}` — the one unavoidable
  ambiguity (upstream would reject `classify: []`; trellis-php accepts it as
  an empty map). PHP integer array keys are read as their decimal strings.
- **Numbers.** `int|float` are numbers; NaN/±INF are rejected by every
  number schema (zod 4 numbers are finite; `.finite()` is kept as a no-op).
  Numeric strings and booleans are never coerced. `.int()` accepts integral
  floats (`2.0` — JSON from PHP may decode that way) and **normalizes them to
  `int`** so parsed integer fields compare strictly; non-integer number
  values are returned unchanged. Literal/discriminator comparisons treat
  `1 == 1.0`.
- **String lengths** count UTF-16 code units, like JS `.length`.
- **Regexes** are written as JS sources without delimiters and compiled by
  `JsRegex` with PCRE's `D` modifier (`$` = end of string, as in JS; PHP's
  default `$` also matches before a trailing newline). Default pattern
  messages print the JS literal (`/^a\/b$/`). User-supplied architecture
  selectors are validated by compiling them the same way, so "valid" means
  "PCRE compiles it": JS-only or PCRE-only syntax corners (e.g. JS's empty
  class `[]`) can validate differently than upstream.
- **`dump($value)`** has no zod peer: it walks a value with its schema and
  turns object/record values into `stdClass` when they would otherwise
  encode as a JSON list (empty, or list-shaped keys `"0","1",…`), preserving
  key order. `Config::auditConfig()->dump(...)` prints
  `{"classify":{}, "providers":{}, "budgets":{}}` exactly like upstream.
- **`SchemaError` message** is the upstream operator rendering
  (`path.to.key: message; <root>: message`, `Issues::format()`), not zod's
  JSON issue dump; tests that matched zod's message by path name
  (`toThrow(/unscored/)`) still match.
- Public issues are `{path, message, code}` only (zod's extra per-code
  fields such as `keys`/`expected` are not exposed).

### Contracts

- **Provider ids (conventions §6.7).** `providers` accepts exactly `jscpd`,
  `deptrac`, `dead-code-detector`, `sonarphp` (schema order mirrors
  upstream's `jscpd, dependency-cruiser, knip, sonarjs`). `deptrac` takes the
  unchanged declarative architecture subset upstream gives
  dependency-cruiser; `dead-code-detector` takes the unchanged reachability
  context upstream gives knip; `sonarphp` takes the empty undelivered
  request upstream gives sonarjs. Upstream ids are now unknown keys
  (operational error). Messages naming tool configs were adapted
  (`deptrac.yaml` instead of `.dependency-cruiser.cjs`).
- **Reachability `export` names** must be PHP identifiers
  (`^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$`, message "must be a PHP
  identifier") instead of JavaScript identifiers (`$` is no longer allowed).
- **`isSortedUnique`** (duplicated in three upstream modules) lives once in
  `Primitives::isSortedUnique()`; ordering is `strcmp` (code-unit order for
  the ASCII ids it compares).
- **`measurementIdentity`** is byte-identical to upstream's
  `JSON.stringify` (compact, unescaped slashes/unicode, `{}` for empty
  options); `canonicalOptions` sorts with `strcmp`.
- **Version constants**: `ANALYZER_VERSION` aliases `\Trellis\Version::VERSION`;
  `SCORING_VERSION` `0.2.0-provisional`, `SCHEMA_VERSION` `1.2.0`,
  `PRE_IDENTITY_SCHEMA_VERSION` `1.1.0`, `PRE_PROVIDER_SCHEMA_VERSION`
  `1.0.0`, `SUPPORTED_SCHEMA_VERSIONS` — all exactly as upstream. The hotspot
  identity vocabulary is upstream's, unchanged (also exposed as
  `HotspotIdentity::FUNCTION_KINDS`, `SCOPE_KINDS`, `MEMBER_KINDS`,
  `AMBIGUITY_REASONS`).
- `ArchitecturePolicy::compilePattern()` (new) exposes the selector
  compilation for the future deptrac adapter so validation and matching use
  one regex engine.
- Docblock examples/paths are PHP (`src/Audit/Audit.php`), parser identity
  wording is nikic/php-parser.

### Config loading

- YAML via `symfony/yaml` (`Yaml::parse`), an empty document → defaults.
  A YAML syntax error is wrapped as `ConfigError("invalid <name>: <symfony
  message>")`; upstream lets js-yaml's own exception escape (both are
  operational errors; the PHP message also names the file).
- Errors are `Trellis\Config\ConfigError` (a `RuntimeException`) instead of a
  bare `Error`; messages are upstream's: `invalid trellis.yaml:
  policy.maxIndex: Too big: expected number to be <=100`, `cannot read
  config file <path> (<cause>)` — the cause text is PHP's ("no such file or
  directory" / "permission denied"), not Node's `ENOENT: …`.
- symfony/yaml turns YAML timestamps into integers (js-yaml: `Date`); no
  config field is a date, so both are type errors, with different
  `received` wording.

### Capabilities

- Phase 1 delivers no adapter: `jscpd`, `deptrac`, `dead-code-detector` are
  `adapter-pending` with `requestState: unsupported` and reason
  `Capabilities::PHASE1_REASON` = "adapter not delivered in trellis-php
  phase 1"; `sonarphp` stays `deferred` (gated like upstream SonarJS) with
  `requestState: unsupported`, a reason starting with the phase-1 reason, and
  the decision record below. Capability ids are upstream's per provider.
- `SUPPORTED_PROVIDERS` is a class constant (PHP constants cannot run
  validation); `Capabilities::supportedProviders()` validates it once
  (status schema + unique capability ownership) and memoizes. Lookups
  (`providerCapabilityStatus`, `isKnownProviderId`,
  `supportedCapabilityDeclarations`, new `supportedProviderIds`) go through
  the validated table. Unknown ids return `null` (upstream `undefined`).

### Complexity refactor (2026-11-27, sloppiness < 10)

Behaviour unchanged (messages, issue order, output key order, key types):

- `Issues::message()`: the codes whose message is a fixed phrase followed
  by one issue field (`not_multiple_of`, `invalid_key`, `invalid_element`)
  read the `PHRASE_MESSAGES` table (`[phrase, field]`, the field rendered
  through `jsNumber()`); one flat `match` keeps the codes whose message is
  computed, each in a private helper (`invalidTypeMessage`,
  `invalidValueMessage`, `tooBigMessage`, `tooSmallMessage`,
  `invalidFormatMessage`, `unrecognizedKeysMessage`, `invalidUnionMessage`).
  `Issues::parsedType()` splits into `parsedObjectType()` and
  `parsedScalarType()`.
- Strict code matching in `Issues::message()`: the loose `switch` over
  `$issue['code']` became `(string)` plus a strict `match`. Every code the
  schemas emit is a string literal, so no real issue changes; only a `true`
  code, which the loose `switch` matched to its first case
  (`invalid_type`), now gives `Invalid input`, like every other non-string
  code. Likewise only a float `origin` would now print the JS way
  (`jsNumber()`) instead of PHP's: of the three table codes the schemas emit
  only `invalid_key`, from `RecordSchema`, with `origin` `'record'`.
- `ObjectSchema::parseValue()` → `parseProperty()` (one shape key) and
  `withUnknownKeys()` (strip / strict / loose); `TupleSchema::parseValue()` →
  `checkLength()` and `parseItems()`; `RecordSchema::parseValue()` →
  `parseKey()` (the numeric-key retry).
- `Metric::metricValue()`'s `superRefine` closure is the private
  `checkStateInvariants()`, with `checkValuePresence()` and
  `checkReasonPresence()`; the issues keep their order.
- Shared helpers (`src/Support/`, authorized for this refactor):
  `Num::jsString()` → `shortestDigits()`, `placeDigits()`,
  `exponentNotation()`; `Path::normalize()` → `splitRoot()`,
  `normalizeSegments()`.
- Not changed: the import cycle `Schema` ↔ `OptionalSchema` /
  `NullableSchema` / `DefaultSchema`. The fluent wrapper methods
  (`optional()`, `nullable()`, `default()`, `prefault()`) of the base build
  the wrappers, and the wrappers must be schemas with the same fluent API, so
  no design keeps every public signature without hiding the dependency.
- Not changed: the production clone group of `NumberSchema`'s mirrored
  `min` / `gte` / `gt` and `max` / `lte` / `lt` methods. They port zod's
  method set one-to-one and already share `bound()`; a trait would break the
  one-`final class`-per-file convention.

### Rector dead-code pass (2026-11-28, `check:rector`)

Behaviour unchanged. `Issues::tooSmallMessage()` concatenates `origin`
without a `(string)`: `.` converts the same way. The inline `@var` above the
`return` of `SchemaCache::get()` (and of `Config\Load` and `Compare\Load`)
stays: PHPStan reads it, and without it `get()` fails level 8 (it returns
`Schema`, not `T`), so `rector.php` skips `RemoveNonExistingVarAnnotationRector`.

### Security hardening (2026-12, untrusted pull requests audited in CI)

- **`trellis.yaml` stays inside the workspace.** `Load::loadAuditConfig()`
  refuses (`ConfigError`, exit 1) a `trellis.yaml`/`trellis.yml` whose real
  path is outside the audited root (`Support\Containment::inside()`, shared
  with the safeguard reader), so a symlink to `~/.aws/credentials` is never
  read. Every config file (the explicit `--config` one too) is at most
  `Load::MAX_CONFIG_BYTES` (256 KiB), parsed with explicit limits
  (`MAX_YAML_NESTING` 32, `MAX_YAML_ALIASES` 32), and a YAML error reads
  `invalid <file>: not a valid YAML document at line N` — Symfony's message
  quotes the failing text (`near "…"`); trellis-php never echoes it
  (upstream prints its YAML library's message).
- **Source globs are bounded** (`Config::MAX_GLOBS` 256 per
  `source.exclude` / `source.classify`, `MAX_GLOB_SEGMENTS` 64,
  `MAX_GLOB_LENGTH` 1024), which with the memoized matcher bounds glob cost
  (docs/parity/discovery-syntax.md).

Tests: `LoadTest` "loadAuditConfig hardening", `ConfigTest` "bounds the
number, length and segments of source globs".

## 3. No direct peer

- zod features upstream does not use (transform, preprocess, coerce,
  pipes, intersections, async) are not implemented. `Z::object()`
  (strip) and `Z::looseObject()` (passthrough), `nullable()`, `lt()`,
  `extract()` exist for completeness but no contract uses them.
- TypeScript `z.infer` types have no peer: contract values are plain
  arrays; PHPDoc array shapes document them where useful.
- `SONARJS_METRIC_CONTROLS` / `SONARJS_BUG_RULE_CONTROLS` (the SonarJS
  candidate acceptance set pinned against upstream's
  `docs/research/sonar-provider-spike/fixtures.json` and ESLint rule keys)
  are dropped: they name SonarJS/ESLint rules and fixtures that do not exist
  for SonarPHP. A cleared SonarPHP route must define its own control set.
- `measurementPayload`'s TypeScript `Omit<…, "run">` typing has no peer; the
  PHP function unsets `run`.

## 4. Tests

Every upstream test of `src/contract/*.test.ts`, `src/config/load.test.ts`
and `src/providers/capabilities.test.ts` is ported (same cases, PHP paths
and provider ids). Additions: exact-message and path assertions where
upstream only checked `success`, the deptrac raw-config rejection (replacing
the pasted dependency-cruiser config), the upstream TS provider ids now
being unknown, `dump()` `{}` output, YAML syntax errors, `trellis.yaml`
priority, and the Schema-library suite (`tests/Contract/Schema/SchemaTest.php`).

Skipped/adapted:

- capabilities.test.ts "preserves the six metric and six bug controls
  against the spike fixtures" — not ported (no SonarPHP control set or
  fixture file; see §3).
- capabilities.test.ts "resolves sonarjs requests to unsupported with the
  recorded deferral decision" — ported against `sonarphp`; the LGPL /
  Source-Available licence-text assertions are replaced by the gate
  wording, and the decision record checked is this file.
- report-evidence.test.ts "rejects an evidence-completeness claim…" — the
  analyses are listed in provider-id order so the case isolates the
  completeness mismatch (upstream's list was also unsorted, failing for two
  reasons).

## 5. Open items

- `Capabilities` entries must flip to `delivered` (dropping `requestState`)
  when an adapter ships; `Config::providerSelection()` then needs that
  provider's own request schema where it differs (jscpd already has one).
- The jscpd PHP adapter must choose PHP-appropriate pinned thresholds; the
  contract keeps upstream's `mode`-only request.
- Consumers (`audit/providers.ts`, `compare/policy-evidence.ts`,
  `cli/provider-flags.ts` peers) are assumed to read `reason`,
  `requestState` and `decision.{record,issue,prerequisite}` from
  `Capabilities::providerCapabilityStatus()` exactly as upstream does; the
  `undeliveredProviderEvidence()` peer must accept every phase-1 provider id,
  not only `sonarphp`.
- Native analyzers should record `parser: {engine: "trellis.php-parser",
  version: <installed nikic/php-parser version>}`; the fixtures pin
  `5.9.0`.

## 6. SonarPHP gate decision record

Cited by `Capabilities::SUPPORTED_PROVIDERS['sonarphp']['decision']`
(`record: docs/parity/contract.md`, mirroring upstream issue `trellis-db3e`,
prerequisite `trellis-7f5d`).

Outcome: DEFERRED

`sonarphp` is the peer of upstream's gated SonarJS provider (SPEC §16.7).
Upstream deferred SonarJS because no permitted distribution route was
established for the pinned analyzer (conflicting licence evidence) and the
metric interface was unsettled. trellis-php inherits the gate unchanged: no
SonarPHP distribution route, licence review or metric interface
(cognitive complexity, selected bug rules) is established for this port,
and phase 1 delivers no adapter at all. A `sonarphp` request is valid
configuration and resolves to located `unsupported` evidence carrying the
recorded reason; it never contributes to the score. Clearing the gate is a
new, versioned change that records the clearance evidence, defines a
SonarPHP control set, and revises the capability schema — never an edit of
this outcome.
