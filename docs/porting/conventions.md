# trellis-php porting conventions (binding for every contributor)

trellis-php is a PHP port of TypeScript **trellis** (upstream `jayminwest/trellis`
@ `5dc9442`, version 0.3.0; synced with upstream `main` through `9647202`, see
[the sync record](../ts-php-parity.md#upstream-sync)). It does the same job
**for PHP codebases**: a deterministic, offline, no-model audit of PHP source
that measures complexity, structural erosion, duplication and dependency
cycles, inspects safeguard configuration, and emits the same versioned report
contract with the same 0–100 sloppiness index (lower is better), the same exit
codes (0 / 2 policy / 1 operational) and the same CLI surface (`trellis
audit|compare|fleet|report|standards|brand|guide`).

Upstream checkout (read-only reference):
a local clone of upstream `trellis` at the pinned commit (see [`docs/ts-php-parity.md`](../ts-php-parity.md))
(`SPEC.md` is the authoritative design; `docs/` explains each capability).

## 1. Technology mapping

| upstream (TS) | trellis-php |
|---|---|
| Bun runtime, `bun run` | plain `php` CLI (>= 8.3), `composer` scripts |
| TypeScript compiler API (parse, AST, scanner) | `nikic/php-parser` ^5 (AST, `NameResolver`), its token list (`$parser->getTokens()`, `PhpParser\Token` = `PhpToken`) |
| zod schemas | `Trellis\Contract\Schema` — in-house zod-like validator (`src/Contract/Schema/`) |
| commander | `symfony/console` |
| js-yaml / yaml | `symfony/yaml` |
| `bun:sqlite` | PDO `sqlite` (ext-pdo_sqlite) |
| `bun test` | Pest 4 (`vendor/bin/pest`) |
| `node:fs`, `node:path` | native PHP fs functions, `Trellis\Support\Path` |
| `JSON.stringify(x, null, 2)` | `Trellis\Support\Json::pretty()` |
| `Math.round` | `Trellis\Support\Num::roundHalfUp()` (never PHP `round()` for ported `Math.round`) |
| async/await, Promises | synchronous PHP |
| Biome / tsc / knip / jscpd gates | (later wave) php-cs-fixer, PHPStan, trellis dogfood |

## 2. Code layout and naming

- `declare(strict_types=1);` in every PHP file. PSR-4 `Trellis\` → `src/`,
  `Trellis\Tests\` → `tests/`. PER-CS style, 4-space indent, 120-col soft limit.
- Upstream module dir `src/<kebab>/` → `src/<Pascal>/` (`src/contract/` →
  `src/Contract/`, `src/dependency-cruiser/` → `src/DependencyCruiser/`).
- Upstream file `kebab-case.ts` → `PascalCase.php` holding one `final class`
  (`analyze-cycles.ts` → `AnalyzeCycles.php`). Exported functions become
  `public static` methods **with the same camelCase name**; exported
  constants become class constants (`SCREAMING_SNAKE`); zod schemas become
  static methods returning a `Schema` (e.g. `MetricSchema::metricValue()`).
  Splitting a huge module or merging tiny ones is fine — record it in your
  parity fragment. Barrel `index.ts` files have no peer (autoload).
- Every class docblock starts by naming its upstream source:
  `/** Port of src/metrics/cycles.ts (SPEC §5.4). ... */`. Keep upstream's
  explanatory docblocks (adapted to PHP) — they carry the design record.
- Shared helpers: `src/Support/` (`Json`, `Path`, `Num`) is owned by the
  orchestrator. Do not edit those files; put module-specific helpers in your
  own module.

## 3. Data representation

- **JSON-boundary data (report, metrics, findings, safeguards, config,
  comparison, fleet, history rows) is plain associative arrays** with the
  exact upstream key names and key order. An optional upstream property
  that is `undefined` is an **absent key**, never `null` (use `null` only
  where upstream uses `null`). Validate at boundaries with the contract
  schemas, exactly where upstream calls `.parse()`.
- Internal computational structures that never cross the JSON boundary
  (AST wrappers, token streams, graph adjacency, suffix arrays) may be
  `final readonly class` value objects.
- Contract string unions stay **plain strings** equal to their JSON values
  (`'production'`, `'complete'`, `'structurally-wired'`); no PHP enums at
  the boundary.
- PHP cannot distinguish an empty map from an empty list. Contract values are
  encoded through the schema (`$schema->dump($value)`) which emits `{}` for
  empty objects/records; ad-hoc JSON uses `Json::object()` for maps.
- Numbers: use `int` for counts/lines/ids, `float` for ratios. JSON prints
  integral floats without `.0`. Compare floats in tests with exact values
  only when the computation is deterministic, otherwise `toEqualWithDelta`.
- String ordering: upstream comparators (`a < b ? -1 : …`, `localeCompare`
  used as code-unit compare) → `strcmp()`. Always sort with an explicit
  comparator (`usort`, `ksort($x, SORT_STRING)`); PHP 8 sorts are stable.
- Directory enumeration order is not deterministic across platforms: sort.

## 4. Paths and platforms

- Report paths are repo-relative POSIX (`src/Audit/Audit.php`) on every OS.
  Normalize with `Path::toPosix()` immediately after any fs call.
- Code and tests must pass on Windows (dev machine: PHP 8.3, XAMPP) and on
  Linux (CI). Avoid shell-specific behaviour; never assume `/tmp`.
- Never write into an audited target. Tests use real temp dirs
  (`Trellis\Tests\Support\TempDir`) — no fs/SQLite mocks (upstream rule);
  stub only true external process boundaries.

## 5. Tests (Pest 4)

- Location: `tests/<Module>/<ClassName>Test.php` (suffix `Test.php` is
  required by `phpunit.xml`). Fixtures under `tests/<Module>/Fixtures/`,
  golden files under `tests/<Module>/__golden__/`.
- Style: `describe('<unit>', function () { test('verb-led description', …); });`
  — no `it()`, no "should".
- **Port the upstream tests**: every upstream `*.test.ts` for your module gets
  a behaviourally equivalent Pest file, with TypeScript fixtures rewritten as
  PHP fixtures that exercise the same rule. If an upstream test is
  TS-specific and has no PHP meaning, skip it and list it in your parity
  fragment with the reason.
- Run only your own suites while others work in parallel:
  `vendor/bin/pest tests/<Module>` (phpunit.xml sets memory_limit=1G).

## 6. PHP semantics (binding decisions)

These replace TypeScript-specific rules. Implement them as written and
document them in your parity fragment.

### 6.1 Discovery / source sets (port of `src/discovery/`)

- Analyzed source: files ending in `.php`, **except** `*.blade.php` (Blade
  templates). Unsupported source surface (coverage, never analyzed):
  `.blade.php`, `.phtml`, `.inc`, `.phpt`, `.twig`, plus upstream's
  non-language list with `.php` removed and `.ts`, `.tsx`, `.mts`, `.cts`
  added.
- Classification precedence (first match wins), mirroring upstream:
  0. config `source.exclude` (never classified);
  1. config `source.classify` overrides (sorted patterns);
  2. `vendored` — any ancestor dir named `third_party` (committed third-party
     copies). Composer's install dir is the peer of `node_modules`, not of a
     committed vendor dir: a `vendor/` directory (or the `config.vendor-dir`
     of a discovered `composer.json`) is **ignored and never read**, exactly
     like `node_modules` and `.git` (reported in `ignored` with upstream's
     reason `dependency-dir`);
  3. `generated` — any ancestor dir named `generated` / `__generated__`, or a
     basename marker `.gen.` / `.generated.`. (Framework runtime output under
     a package root — `var/**`, `storage/framework/**`, `bootstrap/cache/**` —
     never reaches classification: it is excluded as `build-output`, counted
     but never parsed, like upstream's `dist`/`build`/`out`/`coverage`.)
  4. `declaration-only` (peer of `.d.ts`: declarations without bodies to
     measure) — basename `*.stub.php`, `.phpstorm.meta.php` (file or files
     inside a `.phpstorm.meta.php/` dir), `_ide_helper*.php`, any file under a
     dir named `stubs`;
  5. `test` — basename `*Test.php` / `*TestCase.php` / `.test.` / `.spec.`
     markers, or any ancestor dir named `test` / `tests` / `Tests` /
     `__tests__`;
  6. `production` — everything else.
- Package manifests: `composer.json` (peer of `package.json`); a nested
  `composer.json` outside vendored dirs is a nested package, never
  double-counted. Composer `repositories` of type `path` are the workspace
  declaration peer.

### 6.2 Parsing and function inventory (port of `src/syntax/`)

- One shared parse per file per audit: `(new ParserFactory())->createForHostVersion()`
  (pin behaviour by also recording `PhpVersion` in provenance), keep the AST,
  the token list (`getTokens()`), and parse diagnostics. Use
  `PhpParser\ErrorHandler\Collecting` so a broken file is located and
  marked incomplete, not fatal.
- Function-like inventory entries: `Stmt\Function_`, `Stmt\ClassMethod` **with a
  body** (abstract/interface methods are the peer of bodiless overload
  signatures: not entries), `Expr\Closure`, `Expr\ArrowFunction`, and property
  hook bodies (PHP 8.4) when present. Methods of anonymous classes are entries.
  Nested functions are attributed to themselves only.
- Hotspot identity (upstream `docs/hotspot-identity.md`) keeps the upstream
  vocabulary and schema unchanged; PHP forms map as: named function →
  `function-declaration`; closure → `function-expression`; `fn` →
  `arrow-function`; method → `method` (`static` modifier → member `static`,
  else `instance`); `__construct` → `constructor`; property hook `get`/`set` →
  `get-accessor`/`set-accessor`. Scopes: `namespace` (one scope named by the
  full namespace, e.g. `App\Http`; global code has no namespace scope),
  class/interface/trait/enum → `class` (short name). Closures/arrow functions
  bound by `$name = …` take binding `name` (no `$`); bound by
  `$this->prop = …` / `self::$prop = …` / a property default take the property
  name; otherwise ambiguous `anonymous`. Anonymous classes are `unnamed-scope`
  unless directly bound by `$var = new class …`. Function-like code under an
  `if`/loop/`try`/`switch` block that is not a function body (e.g. conditional
  `function_exists` polyfills) is `block-scope`. Upstream's `object` scope kind
  has no PHP producer.

### 6.3 Complexity, nesting, SLOC

- `CC = 1 + decisions` over the function's own subtree, counting: each `if`
  and `elseif` (`else if` is an `else` containing an `if` → counts once), `for`,
  `foreach`, `while`, `do`, each non-default `case`, each condition of every
  non-default `match` arm, each `catch`, ternary `?:` (including short `?:`),
  `&&`, `||`, `and`, `or`, `??`, `??=`, and each nullsafe operator `?->`
  (method call and property fetch — the peer of `?.`). Not counted: `else`,
  `default`, `xor`, `finally`, `break`/`continue`, `throw`, `goto`.
- Nesting: `if`, loops, `switch`, `match`, `try` add one level; `elseif`
  clauses sit at their `if`'s level unless written `else if` (nested);
  `case`/`catch`/`finally`/blocks add none; nested functions are opaque.
- Lines: a physical line is `code` when a PHP token other than
  `T_WHITESPACE`, `T_COMMENT`, `T_DOC_COMMENT`, `T_OPEN_TAG`, `T_CLOSE_TAG`,
  `T_INLINE_HTML` covers it (multi-line strings/heredocs mark every spanned
  line code), `commentOnly` when only comments cover it, else `blank`.

### 6.4 Duplication tokens (port of `src/metrics/duplication*`)

- Token stream = the shared parse's tokens in order, skipping `T_WHITESPACE`,
  `T_COMMENT`, `T_DOC_COMMENT`, `T_OPEN_TAG`, `T_CLOSE_TAG`, `T_INLINE_HTML`,
  `T_BAD_CHARACTER`. (PHP's native lexer is exact; upstream's template-literal
  re-scan problem has no PHP counterpart.)
- Normalization: identifiers (`T_STRING` except case-insensitive
  `true`/`false`/`null`, `T_VARIABLE`, `T_NAME_QUALIFIED`,
  `T_NAME_FULLY_QUALIFIED`, `T_NAME_RELATIVE`) → one identifier placeholder;
  literals (`T_LNUMBER`, `T_DNUMBER`, `T_CONSTANT_ENCAPSED_STRING`,
  `T_ENCAPSED_AND_WHITESPACE`, `T_NUM_STRING`) → one literal placeholder;
  `true`/`false`/`null` contribute their lowercased text (peer of TS keyword
  kinds, so the three stay distinct); every other token contributes its token
  id (single-char tokens: the char).
- Thresholds, grouping, overlap union, per-source-set separation and budgets
  are unchanged from upstream.

### 6.5 Dependency graph and cycles (port of `src/metrics/graph-*`, `cycles`)

- Module = one analyzed PHP file. PHP has no import statements, so edges come
  from **resolved symbol references** (after `NameResolver`): class-like names
  (class/interface/trait/enum) plus namespaced functions/constants that are
  declared in the analyzed scope, plus `include`/`require(_once)` with a
  literal path (or `__DIR__ . 'literal'`) — the peer of literal dynamic imports.
- Edge kinds: **runtime** = references that load code: `new`, static
  call/property/constant access, `extends`, `implements`, trait `use`,
  namespaced function calls/constant fetches, include/require. **type-only** =
  every other reference: parameter/return/property types, `instanceof`,
  `catch` types, `::class`, attributes, and `use` imports referenced only in
  such positions. Per ordered (from, to) file pair the edge is runtime when any
  reference is runtime, otherwise type-only.
- References to symbols declared in the same file are not edges. A literal
  include of the file itself is a retained self-edge.
- Resolution: a global symbol table built from the inventory (FQCN → declaring
  file). Not found: if the namespace prefix matches a PSR-4/PSR-0 mapping of
  the governing `composer.json` (nearest walking up; `autoload` +
  `autoload-dev`) the edge is **unresolved (local)**; otherwise it is
  **external** (vendor packages, PHP built-ins) — recorded by name, never
  resolved into. `vendor/` is never consulted. A symbol declared in several
  files is an ambiguous resolution: unresolved with a reason, never a guess.
  Global unqualified function/constant names that are not declared locally
  are ignored (PHP's global fallback), never unresolved.

### 6.6 Safeguards (port of `src/safeguards/`)

- Manifest scripts: `composer.json` `scripts` (peer of `package.json`
  scripts). Script references: `@name`, `composer <name>`, `composer run
  <name>`, `composer run-script <name>`, `vendor/bin/<tool>`.
- Recognized tools: lint — php-cs-fixer, phpcs, phpcbf, pint, ecs,
  `mago lint|format|fmt|fix`, parallel-lint, phpmd, phpmnd, jsonlint,
  editorconfig-checker, phpcheckstyle, `php -l`; typecheck/static analysis —
  phpstan, `mago analyze`, psalm, phan, exakat, `artisan code:analyse`;
  tests — pest, phpunit, paratest, codecept, behat, kahlan, tester,
  `phpspec run`, infection, `artisan test`, `php run-tests.php`. Same
  evidence levels as upstream. A tool counts only at the command
  position of a command or `&&` / `||` / `;` segment, after assignments and
  wrappers (`ShellSegments`); arguments, comments and installers
  never count, and a body can count for several kinds
  (`Shell::recognizeChecks`).
- The panel grows from upstream's eight ids to fourteen: `ci-pipeline`,
  `architecture-check`, `dependency-check`, `security-check`,
  `code-quality-check` and `performance-check` follow the eight in that
  order. Their recognizers are independent of the one-kind-per-body
  precedence (`ToolCatalog` / `ToolChecks`). Evidence stays configuration
  only, dependency presence is never evidence (the one exception,
  `roave/security-advisories`, is its own mechanism), executable PHP configs
  are `unknown`, and nothing scores.
- CI: GitHub Actions workflows plus `.gitlab-ci.yml`, `.circleci/config.yml`,
  `.travis.yml`, `.semaphore/semaphore.yml` and a Declarative `Jenkinsfile`
  parse into the one workflow model (`CiConfigs`), so wiring, hooks, budgets
  and scripts need no per-provider code. The non-GitHub providers use the
  structural walkers over the parsed YAML (a hidden or unreferenced job is not read; a non-gating
  job, step or phase is collected as non-gating and only configures its check); constructs that pull commands from elsewhere are
  recorded as externals and never followed.
- Git hooks: same surfaces as upstream (`.git/hooks`, `core.hooksPath`,
  `scripts/hooks`, husky) plus PHP peers: CaptainHook (`captainhook.json`),
  GrumPHP (`grumphp.yml`/`grumphp.yml.dist`), composer-git-hooks
  (`extra.hooks` in composer.json). Agent hooks unchanged.

### 6.7 Optional providers (phase 1 = seams only)

Provider ids for the PHP port: `jscpd` (jscpd supports PHP), `deptrac`
(peer of dependency-cruiser; takes the declarative architecture rules),
`dead-code-detector` (peer of knip; shipmonk/dead-code-detector; takes the
reachability context) and the gated `sonarphp` (peer of SonarJS). Contracts,
config blocks, policy (`requireEvidence`), comparison and report seams are
ported; in phase 1 every requested provider resolves to located `unsupported`
evidence ("adapter not delivered in trellis-php phase 1").

### 6.8 Storage

History DB defaults to `~/.trellis-php/trellis.db` (`HOME`, else
`USERPROFILE`); keep upstream's env-var override with the same name.
`ext-pdo_sqlite` is required only for history; without it `--history` is an
operational error with an actionable message.

## 7. Parity fragment (required deliverable)

Each work package writes `docs/parity/<package>.md`:

1. **File map** — table `upstream file → PHP file(s)` (tests included).
2. **Behavioural differences** — every place PHP semantics differ, with why.
3. **No direct peer** — upstream elements without a PHP counterpart and how
   they are handled (dropped, emulated, deferred).
4. **Tests** — ported vs skipped upstream tests (skips need a reason).
5. **Open items** — anything left for a later wave.

## 8. Parallel-work rules

- Write only inside the directories your brief assigns. Never edit
  `composer.json`, `composer.lock`, `phpunit.xml`, `tests/Pest.php`,
  `src/Support/*`, or another package's files. If you need a composer
  dependency, stop and report it.
- When you need code another package owns and it is not there yet, code
  against the upstream-defined array shape and note the assumption in your
  parity fragment's open items.
- Do not run git commands that change state (commit, checkout, reset, stash).
