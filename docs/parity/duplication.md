# Parity: native duplication engine

Package: the bounded normalized-token clone detector (SA-IS suffix array,
Kasai LCP, maximal-context interval extraction, legacy-compatible ordering,
bounded finalization, code-line union accounting), its analyzer and the
`facts.lineOverlap` v1 context — peer of upstream `src/metrics/duplication*`,
`analyze-duplication.ts`, `line-overlap.ts` and the test-only reference engine
and oracle under `src/metrics/tests/` (trellis @ `5dc9442`). Paths:
`src/Metrics/{Duplication*,AnalyzeDuplication,LineOverlap,RawGroup,RankedTokens,TokenStream,TokenCollectionWork}.php`,
`tests/Metrics/{Duplication*,AnalyzeDuplication,LineOverlap}Test.php`,
`tests/Metrics/Support/**`, this file. Design authority: upstream `SPEC.md`
§5.3, `docs/research/native-duplication/README.md` (frozen contract) and
`acceptance.md`; PHP semantics: `docs/porting/conventions.md` §6.4.

## 1. File map

| upstream | trellis-php |
|---|---|
| `src/metrics/duplication.ts` | `src/Metrics/Duplication.php` (constants, collector, `locateBudgetExhaustion`, shapes), `src/Metrics/TokenStream.php` (`TokenStream` interface), `src/Metrics/TokenCollectionWork.php` (`TokenCollectionWork` interface) |
| `src/metrics/duplication-work.ts` | `src/Metrics/DuplicationWork.php`, `src/Metrics/DuplicationLimitError.php` |
| `src/metrics/duplication-index-input.ts` | `src/Metrics/DuplicationIndexInput.php`, `src/Metrics/RankedTokens.php` |
| `src/metrics/duplication-induced.ts` | `src/Metrics/DuplicationInduced.php` |
| `src/metrics/duplication-suffix.ts` | `src/Metrics/DuplicationSuffix.php` |
| `src/metrics/duplication-groups.ts` | `src/Metrics/RawGroup.php` |
| `src/metrics/duplication-extract.ts` | `src/Metrics/DuplicationExtract.php` |
| `src/metrics/duplication-order.ts` | `src/Metrics/DuplicationOrder.php` |
| `src/metrics/duplication-finalize.ts` | `src/Metrics/DuplicationFinalize.php` |
| `src/metrics/duplication-account.ts` | `src/Metrics/DuplicationAccount.php` |
| `src/metrics/duplication-candidate.ts` | `src/Metrics/DuplicationCandidate.php` |
| `src/metrics/duplication-detect.ts` | `src/Metrics/DuplicationDetect.php` |
| `src/metrics/analyze-duplication.ts` | `src/Metrics/AnalyzeDuplication.php`, `src/Metrics/ScopeMetric.php` (metric construction shared with `Analyze`) |
| `src/metrics/line-overlap.ts` | `src/Metrics/LineOverlap.php` |
| — (PHP-only) | `src/Metrics/DuplicationSyntaxWork.php` (block-settling `SyntaxWork` view for `Sloc::classifyLines`) |
| `src/metrics/tests/legacy-duplication.ts` | `tests/Metrics/Support/LegacyDuplication.php` |
| `src/metrics/tests/legacy-duplication-groups.ts` | `tests/Metrics/Support/LegacyDuplicationGroups.php` |
| `src/metrics/tests/duplication-oracle.ts` | `tests/Metrics/Support/DuplicationOracle.php` |
| `src/metrics/tests/duplication-fixtures.ts` | `tests/Metrics/Support/DuplicationFixtures.php` |
| `src/metrics/tests/duplication-accounting.ts` | `tests/Metrics/Support/DuplicationAccounting.php` |
| helpers of `duplication-extract.test.ts` (`candidate`, `canonical`, `parity`) | `tests/Metrics/Support/DuplicationParity.php` |
| TS source fixtures of `duplication.test.ts` / `analyze-duplication.test.ts` | `tests/Metrics/Support/DuplicationSources.php` |
| `src/metrics/duplication-work.test.ts` | `tests/Metrics/DuplicationWorkTest.php` |
| `src/metrics/duplication-suffix.test.ts` | `tests/Metrics/DuplicationSuffixTest.php` |
| `src/metrics/duplication-extract.test.ts` | `tests/Metrics/DuplicationExtractTest.php` |
| `src/metrics/duplication-candidate.test.ts` | `tests/Metrics/DuplicationCandidateTest.php` |
| `src/metrics/duplication-detect.test.ts` | `tests/Metrics/DuplicationDetectTest.php` |
| `src/metrics/duplication.test.ts` | `tests/Metrics/DuplicationTest.php` |
| `src/metrics/analyze-duplication.test.ts` | `tests/Metrics/AnalyzeDuplicationTest.php` |
| `src/metrics/line-overlap.test.ts` | `tests/Metrics/LineOverlapTest.php` |
| `src/metrics/tests/duplication-oracle.test.ts` | `tests/Metrics/DuplicationOracleTest.php` |
| `src/metrics/tests/duplication-accounting.test.ts` | `tests/Metrics/DuplicationAccountingTest.php` |

Public API (exported functions keep their names as static methods):
`AnalyzeDuplication::analyzeDuplication(SyntaxInventory, ['budget' => ['maxTokens', 'maxMatchWork']]): ['scopes' => ['production', 'test'], 'metrics', 'findings']`;
`DuplicationDetect::detectClones(list<TokenStream>, budget)`;
`DuplicationCandidate::{detectCandidateClones, measureCandidateScope}`;
`Duplication::{collectTokenStream, collectControlledTokens, normalizeToken, locateBudgetExhaustion}`
plus constants `DUPLICATION_MIN_TOKENS` (100), `DUPLICATION_MIN_LINES` (3),
`DEFAULT_DUPLICATION_BUDGET`; `DuplicationWork::DUPLICATION_LIMITS` /
`PHASES`; `LineOverlap::cloneLineOverlap`. Metric ids are upstream's:
`duplication.groups.<set>` (count), `duplication.duplicated-lines.<set>`
(lines; numerator/denominator + `detail {tokenCount, files}`),
`duplication.density.<set>` (ratio, `roundTo(…, 6)`); one
`duplication.clone-group` finding per group with `facts {groupId,
lineOverlap, sourceSet, memberCount, tokenCount, members}`. Key orders,
reason strings and state rules are upstream's.

## 2. Behavioural differences

### Token stream and normalization (conventions §6.4)

The stream is the shared parse's `SourceFile::$tokens` (php-parser
`getTokens()`, PHP's own lexer) in order — one linear pass, no AST walk, no
second lexing.

| PHP token(s) | stream kind |
|---|---|
| `T_WHITESPACE`, `T_COMMENT`, `T_DOC_COMMENT`, `T_OPEN_TAG`, `T_CLOSE_TAG`, `T_INLINE_HTML`, `T_BAD_CHARACTER`, php-parser's id-0 end sentinel | skipped |
| `T_STRING` (except `true`/`false`/`null`), `T_VARIABLE`, `T_NAME_QUALIFIED`, `T_NAME_FULLY_QUALIFIED`, `T_NAME_RELATIVE` | one identifier placeholder (`Duplication::IDENTIFIER_KIND` = `T_STRING`) |
| `T_LNUMBER`, `T_DNUMBER`, `T_CONSTANT_ENCAPSED_STRING`, `T_ENCAPSED_AND_WHITESPACE`, `T_NUM_STRING` | one literal placeholder (`LITERAL_KIND` = `T_CONSTANT_ENCAPSED_STRING`) |
| `T_STRING` `true` / `false` / `null`, any case | three distinct reserved kinds `TRUE_KIND` 0x10001 / `FALSE_KIND` 0x10002 / `NULL_KIND` 0x10003 (the lowercased text; peer of the TS keyword kinds) |
| single-character tokens (`;`, `(`, `"`, `=`…) | the character code (php-parser's id for them is `ord(char)`) |
| every other token — keywords, casts, operators, `T_OPEN_TAG_WITH_ECHO` (`<?=`, it echoes), heredoc delimiters, `T_CURLY_OPEN`, `T_DOLLAR_OPEN_CURLY_BRACES`, `T_STRING_VARNAME`… | its token id |
| a negative php-parser compatibility id (emulative lexer only; the host-version parser never emits one) | `COMPAT_KIND_BASE` 0x20000 + \|id\| (kinds must be nonnegative) |

`Duplication::normalizeToken(int $id, string $text): ?int` is this table
(null = skipped); the collector applies it inline (a test asserts equality).

- **Lines.** `startLines` = `Token::$line`; `endLines` = the line of the
  token's **last byte** (upstream: line of the exclusive end offset — the
  same for TS tokens, which never end in a newline; PHP's
  `T_START_HEREDOC` `<<<EOT\n` and heredoc body chunks do, and would
  otherwise overhang onto the next line). Multi-line tokens resolve the end
  through the shared line map.
- **Thresholds, grouping, containment, maximal runs, overlap-union
  accounting, per-source-set separation, deterministic order and ids,
  `facts.lineOverlap`, budgets and every limit** are upstream's, unchanged.
  The corpus fixture `clone-base` yields exactly one group (126 tokens,
  `src/Invoice.php:3-30` / `src/Shipping.php:3-30`), `clone-removed` none
  (asserted in `DuplicationTest`).

### Work accounting (v2) in PHP

Per-operation unit weights are upstream's everywhere (slot passes, context
probes, comparisons, reservations, retained groups/occurrences). Ceilings,
phase/total counters, latching, cancellation checks at phase boundaries and
the incomplete-result contract are unchanged. Implementation-specific
differences (allowed by the contract, documented here):

- **Block charging.** A PHP method call costs about as much as a slot
  operation (measured: ~110 ns per guarded call vs ~25 ns per slot), so O(n)
  passes call `DuplicationWork::prepay()` / `prepayDown()` once per block of
  ≤ 1,024 units, before the block runs; data-dependent units discovered in a
  block (induced placements, prefix-extension probes, LMS substring
  comparisons, stack pushes/pops) are settled with the next payment. By
  construction a completed run's totals equal per-operation charging; a limit
  trips at most one block later, always in the same phase; storage is still
  reserved before allocation; cancellation is still polled about every 1,024
  units.
- **Collection** charges one unit per *lexer* token visited (whitespace and
  comments included), two per appended token, three reserved cells per
  appended token, and one unit per line-map search step for multi-line
  tokens. Upstream charged AST stack pushes/pops (`reserve(2)`/`release(2)`)
  and two `positionAt` binary searches per token; PHP has neither (linear
  token list, `Token::$line`). Collection is settled per block of 512 lexer
  tokens through `TokenCollectionWork::tokens($n)` (PHP batch form of
  `token()`): a tripped token ceiling still reports the first token beyond the
  limit (`maxTokens + 1` observed, as upstream), at most 512 tokens are
  appended beyond it before the stop.
- **Line classification** (`Sloc::classifyLines`, unchanged shared code)
  receives `DuplicationWork::syntaxWork()`, an adapter that sums its
  per-token/per-step charges and settles them in ≤ 1,024-unit blocks
  (reservations settle first). Totals are exact (switching from direct
  per-step calls to the adapter left every phase total of the 500K-token
  stress set unchanged).
- **Sorts** use PHP's stable `usort` with a charging comparator; comparison
  counts follow zend_sort (hybrid insertion sort/quicksort), not V8 TimSort,
  so sort charges differ from upstream's in absolute value (results do not:
  both sorts are stable with identical comparators).
- **C-level bulk operations** (array copy for the sentinel-terminated input,
  `array_slice` of the suffix array, the empty-slot fill) are one charge of
  upstream's per-slot units before the operation.
- Absolute work totals are therefore not comparable with upstream's numbers;
  they are deterministic and repeat exactly run to run (tested). Measured
  weights on real PHP: input ≈ 7 units/token, index ≈ 95 units/token, so the
  100M ceiling admits roughly 0.6–1.0M normalized tokens per source set
  (code with long periodic runs: far fewer, see open items).

### Data representation and errors

- Numeric scratch (`Uint32Array`) → packed PHP int lists (16 bytes/cell plus
  power-of-two rounding); SA-IS L/S types → a byte string (still reserved as
  one cell per position); the SA-IS empty slot is `-1` (upstream
  `0xffffffff`); `Infinity` → `PHP_INT_MAX` in the ordinal key.
- `RawGroup` members are keyed by concatenated `start` (upstream
  `"${file}:${start}"`; `start` determines the file) with the stream index as
  value; same dedup and insertion order. The joint left/right context key is
  the integer `left × (alphabetSize + 1) + right` (upstream: a `"l:r"`
  string), injective because `right` is a rank.
- The order key's 32-bit rolling hash is computed in the unsigned residue
  ring (16-bit split multiply, no 64-bit overflow) — identical values to
  upstream's `Math.imul` / `>>> 0`.
- `RangeError` → `\RangeException` (invalid/above-ceiling limits, malformed
  token kinds; an integral float limit is accepted like a JS number, strings
  are not); mixed source sets `Error` → `\LogicException`; the structured stop
  is `DuplicationLimitError` (`->exhaustion = ['phase', 'kind', 'limit']`).
- `DuplicationWork` itself implements `TokenCollectionWork` (upstream builds
  an adapter object inside `collectFiles`).
- Index memory is freed as soon as it is dead (`unset` of SA/LCP after
  extraction); reservations stay exactly upstream's.

### Complexity refactor (2026-11-27, sloppiness < 10)

Behaviour unchanged: byte-identical audits of fixed inputs, and every
reserve/charge/prepay call keeps its units and its order, so budgets trip at
the same point. No public signature changed; run time is unchanged within
noise (alternating old/new engine audits of nikic/php-parser: 5.2–5.6 s
each). Split into private helpers:

- `Duplication::collectTokens()` → `collectBlock()` (one collection block);
  the identifier and literal id sets became one `PLACEHOLDERS` id → kind
  table, used by `collectBlock()` and `normalizeToken()`.
- `DuplicationExtract::emitInterval()` → `countContexts()`,
  `intervalMembers()` (the two passes its comments already named).
- `DuplicationInduced::induce()` → `seedLms()`, `induceLTypes()`,
  `induceSTypes()`; `nameSubstrings()` → `lmsOrdinals()`, `sameSubstring()`.
- `DuplicationSuffix::longestCommonPrefixes()` → `invertSuffixArray()`.
- `LineOverlap::cloneLineOverlap()` → `orderedMembers()`.
- `AnalyzeDuplication`'s `metric()` / `stateAndValue()` and its
  parse-diagnostics reason now come from `ScopeMetric`, shared with `Analyze`
  (the two modules held identical copies — a production clone group).

## 3. No direct peer

- The TS AST leaf walk, its explicit node stack and the end-of-file token —
  replaced by the lexer token list (conventions §6.4); the
  template-literal re-scan concern has no PHP counterpart.
- `ts.SyntaxKind` placeholders (`Identifier`, `StringLiteral`) and the
  bigint/regex/template literal kinds → the PHP table above.
- `TokenStream.kinds: ts.SyntaxKind[]` → `list<int>`; `{ ...stream, path,
  sourceSet }` in tests → `TokenStream::with()`.
- Upstream's acceptance harnesses (`docs/research/native-duplication/*.mjs`,
  pinned Hono/Zod corpora, `src/client/duplication-cutover.test.ts`): not
  ported here; PHP benchmarks below replace them for this wave.

## 4. Tests

Every upstream test of the package is ported (71 upstream tests + 11
PHP-only, all green): `vendor/bin/pest tests/Metrics/Duplication*Test.php
tests/Metrics/AnalyzeDuplicationTest.php tests/Metrics/LineOverlapTest.php`
→ **82 passed (55,417 assertions)** in ≈ 14 s (the legacy forty-copy
exhaustion run alone is ≈ 4 s).

The oracle/reference-engine parity families are the upstream ones: 99/100/101
tokens, 2/3 lines, maximal branches (and reversed), periodic/overlapping
single-kind runs (periods 1, 3, 11), empty streams and file boundaries,
zero-valued kinds, mixed source sets, exact/renamed/divergence-split real
source, 2 and 10 copies (complete legacy = oracle = SA-IS engine, including
group ids), the forty-copy legacy exhaustion at the 100M cap, 40 fixed-seed
context/overlap variants and their reversals, the polynomial-hash collision
control under three permutations, and 250 fixed-seed exhaustive suffix/LCP
checks. The bounded finalizer is checked against the legacy finalizer on
every extraction fixture.

Adaptations (TS fixtures rewritten as PHP exercising the same rule):

- `repeatedSource` → `function fnN(int $x): int {` + 24 × ` if ($x === i)
  return i+1;` + ` return $x; }` — exactly upstream's **229 tokens / 27 code
  lines** per copy (forty copies: one 229-token group, 1,080 lines; 9,160
  tokens).
- `CLONE_FN` is 103 tokens over lines 2–14 (the `<?php` line is not code;
  upstream: 105 tokens, lines 1–13); expected spans shift by one line
  (`src/a.php:2-14`, near clone `2-13`, within-file repeat `2-14`/`15-27`,
  prefix clone `2-14`/`2-17`); line totals are upstream's (26, 52, 48, 45).
  Regions X/Y/Z are 56/48/56 tokens (X+Y and Y+Z ≥ 100, Y < 100).
- Template-literal/regex/bigint normalization → interpolated string,
  heredoc (with different delimiter labels), hex/float/int literals.
- `console.log(value)` → `print($value)`; `a.test.ts` → `AlphaTest.php`;
  `vendor/c.ts` → `third_party/c.php` (vendored) plus `vendor/acme/c.php`
  (installed dependencies, ignored by discovery); `types.d.ts` →
  `types.stub.php`.
- `RangeError` assertions → `RangeException`; `Error("one source set")` →
  `LogicException`.

PHP-only tests: the normalization table on a mixed PHP/HTML file,
`normalizeToken` = collector, `true`/`false`/`null` distinctness and
case-insensitivity, multi-line token line spans (string, heredoc), the corpus
clone pair, periodic within-file `facts.lineOverlap` evidence, budget
validation at the analyzer, block charging (`prepay`/`prepayDown`), batch
token ceiling, the syntax-work adapter, numeric-looking paths in line
overlap, and the exact-limit complement of the finalization-budget test.
Skipped: none.

## 5. Benchmarks (Windows 11, PHP 8.3.13 ZTS, no opcache/JIT)

Scratch harnesses (outside the repo) run discovery → shared parse →
`analyzeDuplication`; times are the median of 3 fresh processes; peak is
`memory_get_peak_usage(true)` of the whole process.

| input | files | normalized tokens (prod / test) | parse ms | duplication ms | peak MiB | result |
|---|---:|---:|---:|---:|---:|---|
| `corpus/fixtures/clone-base` | 3 | 305 / 0 | 45 | 11 | 6 | 1 group, 126 tokens, `Invoice.php:3-30` ↔ `Shipping.php:3-30`; 52 of 61 code lines |
| `corpus/fixtures/clone-removed` | 3 | 224 / 0 | 44 | 8 | 6 | no group |
| `onnxruntime-php` (src + tests) | 17 | 7,515 / 3,841 | 188 | 70 | 16 | prod 4 groups (80/1,386 lines), test 1 group (23/456) |
| `slop-scoring/php` src + tests | 58 | 14,374 / 23,341 | 738 | 166 | 42 | prod 0 groups, test 3 groups (101/2,742 lines) |
| `slop-scoring/php` whole root | 62 | 16,621 / 23,341 | 739 | 171 | 44 | same groups (4 extra tool/config files) |
| `trellis-php` itself (work in progress) | 309 | 94,784 / 142,476 | 2,640 | 1,200 | 230 | prod 5 groups, test 67 groups |

Scale (production set built from `trellis-php/vendor` sources, excluding
the data tables listed under open items):

| normalized tokens | detector only ms | detector peak Δ MiB | end-to-end duplication ms (GC on / off) | inventory MiB | work units | outcome |
|---:|---:|---:|---:|---:|---:|---|
| 250K | 1,095 | 42 | — | — | 39.7M | complete, 131 groups |
| 500K | 2,141 | 68 | 4,414 / 2,997 | 390 | 76.3M | complete, 400 groups |
| 816K | 2,350 | 123 | — | — | 100M | incomplete (extraction, `maxMatchWork`) |

Phase split at 500K (GC off): collection 173 ms, ranking 96, SA-IS 838,
Kasai 189, extraction 505, ordering 328, finalization 75, code-line
accounting 871 (shared `Sloc` classification with charging). With PHP's
cycle collector on, collection over a live inventory costs 1,474 ms instead
of 173 ms (GC runs triggered by token-object refcount traffic).

Synthetic detector-only runs at the caps (random kinds, alphabet 300):
2,000,000 tokens → `incomplete` (index, `maxMatchWork`) after 2.4 s, peak
Δ 229 MiB at 14.0M live cells (+ 80 MiB of token streams); 1,000,000 →
incomplete in extraction, peak Δ 142 MiB; 600,000 → complete, 2.0 s, peak Δ
117 MiB.

## 6. Memory needs and `memory_limit` recommendation

- **Detector (per source set; sets run sequentially and release their
  scratch):** ≈ 16–22 bytes per reserved cell measured. In practice the
  100M work ceiling trips before the cell ceiling: at the 2M-token cap the
  peak is ≈ 230 MiB detector scratch + ≈ 80–100 MiB token streams. The
  theoretical worst case at the 32M-cell ceiling is ≈ 0.5–0.7 GiB.
- **Shared inventory (not owned by this package, dominates):** ≈ 0.8 KiB
  per normalized token kept live (AST with parent links + `PhpToken`
  objects): 390 MiB at 500K tokens; ≈ 1.6 GiB per source set at the 2M-token
  cap.
- **Recommendation for the CLI wave:** raise (never lower) `memory_limit`
  to **2G** by default — enough for an end-to-end audit of ≈ 1M normalized
  tokens (inventory ≈ 0.8 GiB + detector ≤ 0.35 GiB + other analyzers) —
  with an override (`-d memory_limit=-1` or a flag) for larger trees; the
  duplication engine alone never needs more than ≈ 0.7 GiB at its frozen
  ceilings. Also call `gc_disable()` for the audit run (as Composer does):
  the inventory is live until the end anyway, and it cut duplication time at
  500K tokens from 4.4 s to 3.0 s (collection 8.5× faster).

## 7. Open items

- **Long periodic runs are quadratic (upstream behaviour, unchanged).**
  Extraction visits every rank of every nested LCP interval of depth ≥ 100
  (≈ L²/(2p) rank visits × 22 units for a run of L tokens with period p), and
  ordering scans every group's windows. PHP code has many such runs in
  literal tables: alone, `vendor/composer/autoload_classmap.php` (7,873
  tokens), polyfill `unidata/*.php` tables (6–15K tokens) and
  php-parser's `Parser/Php7.php`/`Php8.php` (48K tokens) each exhaust the
  100M budget; a 1,600-string list (`pest-plugin-profanity/.../en.php`, 3,189
  tokens) uses 60M; `symfony/polyfill-mbstring/.../lowerCase.php` 95M. One
  such file in `src/` or `tests/` makes that whole set's duplication
  `incomplete` (correctly reported, never a silent zero). An output-sensitive
  extraction (bottom-up context summaries over the LCP interval tree,
  enumerating only retained occurrences) would keep results identical; it
  needs an upstream-level contract decision, so it is not done here.
- The CLI wave should apply the `memory_limit` / `gc_disable()`
  recommendations above.
- The analysis wave (peer of `src/analysis/native.ts`) records
  `DuplicationWork::DUPLICATION_LIMITS` and the budget in the analyzer
  identity and maps groups to `CloneEvidence`; `analyzeDuplication` output is
  ready for that (`scopes.*.groups` are upstream-shaped CloneGroups).
- Contract validation in tests uses `Trellis\Contract\{Metric, Finding,
  LineOverlap}` as they stand; no contract file is edited here.
