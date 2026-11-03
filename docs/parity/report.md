# Parity: report renderers (upstream `src/report/`)

Presentation layer over the §6.4 audit report and §9 comparison. Upstream
trellis @ `5dc9442` (0.3.0). Paths: `src/Report/**`, `tests/Report/**`, this
file. Authority: SPEC §3.4 (always `N/100 · lower is better · scoring
<version>`, never a percentage), §6.4, §6.6, §12 (trellis-a059), §16.

Every renderer emits **byte-identical** text to upstream for equivalent input:
`tests/Report/GoldenTest.php` checks 81 renderings (21 reports ×
terminal/Markdown/JSON, 9 comparisons × terminal/Markdown) against goldens
produced by upstream's own `src/report/*.ts` (see §4).

## 1. File map

| upstream | trellis-php |
|---|---|
| audit-format.ts | src/Report/AuditFormat.php |
| audit-terminal.ts | src/Report/AuditTerminal.php |
| audit-terminal-providers.ts | src/Report/AuditTerminalProviders.php |
| audit-markdown.ts | src/Report/AuditMarkdown.php |
| audit-markdown-providers.ts | src/Report/AuditMarkdownProviders.php |
| audit-json.ts | src/Report/AuditJson.php |
| clone-context.ts | src/Report/CloneContext.php |
| compare-render.ts | src/Report/CompareRender.php |
| private pad/padStart/cell (repeated in 3 modules) | src/Report/Text.php (@internal, JS string semantics) |
| index.ts | — (autoload) |
| audit-fixtures.ts | tests/Audit/Fixtures/AuditFixtures.php (audit package); report tests read it through tests/Report/Fixtures/CoreReports.php |
| audit/provider-fixtures.ts (provider tests) | real core for every phase-1 case; provider builders in tests/Report/Fixtures/RenderReports.php only for evidence a delivered adapter would emit |
| (fixture comparisons) | tests/Report/Fixtures/Comparisons.php (literal ReportComparison arrays, pinned to `Trellis\Compare\Compare`) |
| *.test.ts (9 files) | tests/Report/&lt;Pascal&gt;Test.php (same names) |
| — | GoldenTest.php, Fixtures/GoldenCases.php, `__golden__/{audit,compare}/*`, `__golden__/regenerate.{php,ts}`, TextTest.php |

Public API: see the class docblocks. Options are arrays keyed like upstream's
interfaces; `CompareRender` takes upstream's `ReportComparison` shape, which is
what `Compare::compareReports()` returns.

## 2. Behavioural differences (none change output)

- `formatNumber` = `Num::jsString((float) Num::toFixed($v, 4))`; every raw
  `${n}` (files, sloc, Markdown points, bySourceSet) goes through
  `Num::jsString`. `changedMetrics` uses `(float) $d !== 0.0` (0, 0.0 and -0
  all read as unchanged).
- Column widths count UTF-16 code units; `trimStart` uses JS's whitespace set;
  `slice(0, n)` = `array_slice` (negative limits too, golden-pinned).
- Optional fields are absent keys, read with `isset`.
- The unreachable 1.0.0 guard throws `\LogicException` with upstream's
  message; the JSON boundary throws `SchemaError`; `formatMetric` throws
  `\UnexpectedValueException` on an out-of-contract state (upstream prints
  `undefined`).
- `coverageSummary` returns `string` (upstream `string|undefined`, never
  undefined in practice).
- No ANSI escapes and no TTY detection, the same as upstream.
- Fixtures use PHP paths and PHP provider ids; the sonarphp reason cites
  `docs/parity/contract.md`.
- Complexity refactor (2026-11-27, sloppiness < 10):
  `AuditMarkdown::renderAuditMarkdown()` builds one line list per section
  (private `coverageSection()`, `contributionsSection()`, `metricsSection()`,
  `hotspotsSection()`, `findingsSection()`, `safeguardsSection()`) and
  `joinSections()` puts one blank line between the non-empty ones; the
  Markdown is byte-identical.

### Security hardening (2026-12, untrusted pull requests audited in CI) — changes output

Upstream prints workspace text (file names, include specifiers, cycle
summaries, safeguard notes, metric reasons, the manifest name) verbatim.
trellis-php shows it, never lets it act:

- **Terminal views** (`AuditTerminal`, `CompareRender` terminal, the
  provider lines, fleet, drift, brand, history) pass the whole report
  through `Support\Untrusted::visibleDeep()` before rendering: every C0/C1
  control, DEL, bidi override and line separator is shown as an escape
  (`\x1b`, `\n`, `\u{9b}`, `\u{202e}`), a value that would start a
  GitHub Actions workflow command (`::` after blanks) shows its first colon
  as `\x3a`, and a legacy `##[` command its second hash as `\x23`.
- **Markdown views** escape every free-text value with `Text::cell()` =
  `Untrusted::markdown()`: `visible()`, then a backslash before each of
  `` \ ` * _ [ ] ( ) < > ! # | & ~ $ `` and a zero-width space after each
  `@` (no `@mention`). Upstream's `cell` escapes only `|` and newlines, so
  goldens with those characters changed (regenerated through their
  documented update gates). Code spans (`Text::code()`) are fenced longer
  than the longest backtick run. Bare URLs in text still autolink on
  GitHub; the shown text is the target, so nothing is disguised.
- **The CLI streams** (`Cli\Io::out()`/`err()`) are a backstop:
  `Untrusted::guardStream()` shows any raw control other than LF/TAB as a
  JSON-valid `\u00NN` escape and defuses a line starting `::`; JSON output
  is unchanged in value. Only the interactive progress line
  (`Io::errControl()`) writes its own CR and erase escape.
- **Source text is bounded at the audit's choke point**
  (`Audit::measuredAnalysisEvidence()`): every string of the native
  findings and metrics passes `Untrusted::text()` (invalid UTF-8 → U+FFFD,
  2 KiB cap), so an include specifier `"\xff\xfe"` no longer makes
  `audit --json` exit 1 with a `JsonException`; the manifest `name` is
  bounded the same way.

Tests: `tests/Support/UntrustedTest.php`, `tests/Cli/HostileWorkspaceTest.php`.

## 3. No direct peer

- TS option/row interfaces become `@phpstan-type` array shapes; the index.ts
  barrel is dropped.
- `audit-fixtures.ts` is ported as `AuditFixtures` (audit package): the five
  render-fixture workspaces audited through the real core; sloppy still
  scores upstream's 54/100. `RenderReports` (contract-valid hand-built
  reports) remains only for the byte-parity goldens, which were generated by
  upstream's renderers from those exact inputs, and for provider evidence that
  only a delivered adapter (phase 2) would emit.
- `Text.php` is new (shared JS-semantics string helpers).

## 4. Tests

`vendor/bin/pest tests/Report`: 192 passed (761 assertions).

| upstream | upstream tests | PHP tests | notes |
|---|---|---|---|
| audit-format | 20 | 23 | + JS number text, unsorted map, scope order |
| audit-terminal | 10 | 12 | + no ANSI, run line |
| audit-terminal-providers | 11 | 14 | + pre-provider, unavailable deptrac, unrequested-only |
| audit-markdown | 11 | 12 | + run metadata never rendered |
| audit-markdown-providers | 12 | 13 | + multi-line flattening |
| audit-json | 5 | 7 | + layout/key order/`{}`, input order normalized |
| audit-json-providers | 12 | 12 | round trip via the real `Compare\Load` |
| clone-context | 2 | 3 | + exact wording |
| compare-render | 7 | 10 | via the real `Compare\Compare`; + no ANSI, de-indent, fixture honesty |

Fixture sources:

- **Real core** wherever upstream uses `auditFixture`: audit-format,
  audit-terminal, audit-markdown, audit-json and compare-render read the
  reports `Trellis\Tests\Audit\Fixtures\AuditFixtures::auditFixture()`
  audits (via `tests/Report/Fixtures/CoreReports.php`, which audits each kind
  once per process and removes its temp repo at once; compare-render audits
  two fresh repositories per pair, as upstream).
- **Real core** wherever upstream's provider suites call `auditWorkspace` and
  the phase-1 core can produce the report (`CoreReports::audit` over
  `ProviderFixtures::seedClonePair`): native-only default, empty `providers`
  block, pre-provider (1.0.0) projection, requested gated `sonarphp`, the
  empty-selection `jscpd near` request, required-but-unsupported `sonarphp`,
  the appended `unrequested` entry, two equivalent provider-requesting audits,
  the native-only wire format and the schema-boundary rejections.
- **Stand-ins** (`RenderReports`) only for evidence a delivered adapter would
  emit (upstream's binary-gated jscpd/knip cases: complete, zero, incomplete,
  many findings, reachability; plus unavailable `deptrac`) and for the
  byte-parity goldens (`GoldenCases`, `Comparisons`), which upstream's
  renderers generated over exactly those inputs and must stay.

Deferred core-level checks, now run: an empty `providers` block measures and
renders byte-identically to the default (terminal: apart from the run line,
as upstream; Markdown: identical); `requireEvidence` leaves
`measurementPayload` unchanged (terminal providers suite).

Pinned numbers the real PHP core changed (deliberately updated):

- complexity hotspot `src/Tangled.php:3-39` → `src/Tangled.php:9-47` (the
  real class file: `declare`/`namespace`/class lines precede the method);
- function-free Markdown coverage row `| declaration-only | 1 | 1 |  |` →
  `| declaration-only | 1 | 5 |  |` (the PHP stub interface is 5 SLOC;
  upstream's `.d.ts` is 1);
- report label/header `fixture-<kind>` → `fixture/<kind>` (composer name);
- terminal run line `· 41.25ms` → any measured duration (regex).
  Unchanged: sloppy 54/100 (26 complexity-erosion pts), 4 hotspots, the
  `2 files · non-PHP sources, not analyzed` unsupported row.

Adapted:

- Binary-gated (TOOL_AVAILABLE/KNIP) cases run unconditionally on
  contract-valid stand-in entries: knip → `dead-code-detector`, sonarjs →
  `sonarphp`.
- "Empty selection" (`jscpd near` over a README-only repo) asserts the
  phase-1 reason and `mode capability-request` (the request mode is not
  observable until the adapter ships).
- The LGPL text becomes the SonarPHP gate wording.
- The native `24 copies` row becomes the stand-in's `2 copies` row.

Golden regeneration:

1. Copy upstream `src/{contract,report,providers}` into a scratch directory.
2. Add a stub `src/index.ts` (`export const VERSION = "0.3.0";`) and `zod@4.4.3`.
3. Run `php tests/Report/__golden__/regenerate.php <scratch>/cases.json`.
4. In the scratch directory, run
   `bun run regenerate.ts cases.json <trellis-php>/tests/Report/__golden__`
   (a copy of `regenerate.ts`).

Upstream's zod also re-validates every stand-in. The golden test normalizes CRLF.

## 5. Open items

1. Done: `audit-fixtures.ts` is ported (`tests/Audit/Fixtures/AuditFixtures.php`)
   and the fixture assertions and deferred core-level checks run on it (§4).
   §1/§3 still describe the pre-port state (documentation wave).
2. Stand-in jscpd / dead-code-detector / deptrac entries show what delivered
   adapters would emit; phase 1 emits only `unsupported`. Re-point those
   provider tests to `CoreReports::audit` when adapters ship.
3. Consumers (CLI audit/compare, store) pass upstream-keyed options;
   `Compare::compareReports()` output feeds `CompareRender` directly.
