# Parity: discovery + syntax (shared parse layer)

Package: source discovery/classification and the one shared parse layer every
native metric reuses — peer of upstream `src/discovery/` and `src/syntax/`
(trellis @ `5dc9442`). Paths: `src/Discovery/**`, `src/Syntax/**`,
`tests/Discovery/**`, `tests/Syntax/**`, this file. Design authority: upstream
`SPEC.md` §3.1, §3.3, §5.1, §8, §13 and `docs/hotspot-identity.md`; PHP
semantics: `docs/porting/conventions.md` §6.1–§6.3.

## 1. File map

| upstream | trellis-php |
|---|---|
| `src/discovery/glob.ts` | `src/Discovery/Glob.php` |
| `src/discovery/classify.ts` | `src/Discovery/Classify.php` |
| `src/discovery/inventory.ts` | `src/Discovery/Inventory.php`, `src/Discovery/SourceInventory.php` (the `SourceInventory` interface as a value object), `src/Discovery/DependencyDirs.php` (which dirs are skipped as installed dependencies, with the 2026-12 `vendor-dir` hardening) |
| `src/discovery/index.ts` | — (autoload) |
| `src/syntax/parse.ts` | `src/Syntax/Parse.php`, `src/Syntax/ParsedSource.php`, `src/Syntax/SourceFile.php` (peer of `ts.SourceFile`) |
| `src/syntax/functions.ts` | `src/Syntax/Functions.php` |
| `src/syntax/identity.ts` | `src/Syntax/Identity.php`, `src/Syntax/IdentityScope.php` (internal `Scope` record) |
| `src/syntax/sloc.ts` | `src/Syntax/Sloc.php` |
| `src/syntax/inventory.ts` | `src/Syntax/Inventory.php` |
| `src/syntax/types.ts` | `src/Syntax/Types.php` (constants + rule docblock), `src/Syntax/FunctionFacts.php`, `src/Syntax/FileSyntax.php`, `src/Syntax/SyntaxInventory.php` |
| `src/syntax/work.ts` | `src/Syntax/SyntaxWork.php` (interface) |
| `src/syntax/index.ts` | — (autoload) |
| — (TS nodes expose `getChildren`) | `src/Syntax/Ast.php` (child enumeration, function-like test, parent lookup, property-hook owner name) |
| — (TS modules are addressed by path) | `src/Syntax/Declarations.php` (namespaces + declared symbols for the dependency graph) |
| `src/discovery/glob.test.ts` | `tests/Discovery/GlobTest.php` |
| `src/discovery/classify.test.ts` | `tests/Discovery/ClassifyTest.php` |
| `src/discovery/inventory.test.ts` | `tests/Discovery/InventoryTest.php` |
| `src/syntax/parse.test.ts` | `tests/Syntax/ParseTest.php` |
| `src/syntax/functions.test.ts` | `tests/Syntax/FunctionsTest.php` |
| `src/syntax/identity.test.ts` | `tests/Syntax/IdentityTest.php` |
| `src/syntax/sloc.test.ts` | `tests/Syntax/SlocTest.php` |
| `src/syntax/inventory.test.ts` | `tests/Syntax/InventoryTest.php` |
| — | `tests/Syntax/DeclarationsTest.php` |

Renamed exports (the upstream names say "TypeScript"): `isTypeScriptSource` →
`Classify::isPhpSource`, `classifyTsFile` → `Classify::classifyPhpFile`.
Every other exported function keeps its camelCase name as a static method.
Added public helpers: `Classify::unsupportedExtension`,
`Inventory::readManifest` (was private), `Parse::nodeRange`,
`Parse::parserVersion` / `targetPhpVersion` / `compilerVersion`,
`Functions::kindOf`, `Ast::hookPropertyName`,
`Inventory::parseClassifiedFile` (was private), `SourceFile::lineAt` /
`lineIndexAt` / `positionAt`.

## 2. Behavioural differences

### Discovery (conventions §6.1)

- **Source set.** Analyzed source is `*.php` except `*.blade.php`.
  `UNSUPPORTED_SOURCE_EXTENSIONS` is upstream's list without `.php`, plus
  `.ts .tsx .mts .cts .blade.php .phtml .inc .phpt .twig`. `.blade.php` is
  counted under its double extension (`byExtension['.blade.php']`).
- **Classification.** Precedence and rule ids are upstream's
  (`config:classify:<pattern>`, `default:vendored-dir`, `default:generated`,
  `default:declaration`, `default:test`, `default:production`). PHP markers:
  vendored = an ancestor dir `third_party` only; framework runtime output
  (`var/**`, `storage/framework/**`, `bootstrap/cache/**` relative to the
  owning package root, `Classify::isFrameworkRuntime(path, packagePath)`) is
  excluded as `build-output` before classification — counted, never parsed
  (no upstream peer: these dirs hold caches/logs/tool state, e.g. 2,413
  PHPStan cache files in one real app, which exhausted 2G when parsed);
  `classifyPhpFile(path, config, packagePath = '.')` keeps the third
  parameter for package-relative rules; declaration-only = `*.stub.php`,
  `_ide_helper*.php`, `.phpstorm.meta.php` (file, or any file inside a
  `.phpstorm.meta.php/` dir), any `stubs/` dir; test = `*Test.php`,
  `*TestCase.php` (case-sensitive), `.test.`/`.spec.`, dirs
  `test`/`tests`/`Tests`/`__tests__`.
- **`.phpstorm.meta.php/` is walked** although it is a dot dir (every other dot
  dir is still `ignored: dot-dir`), so the declaration-only rule can apply.
- **Composer's install dir is the `node_modules` peer.** Every directory named
  `vendor` (any depth), plus each discovered manifest's `config.vendor-dir`
  (relative to that manifest, or absolute inside the tree; read when the walk
  enters the manifest's directory, before its subdirectories), is listed in
  `ignored` and never read — within the limits of the 2026-12 hardening
  below, which keeps a package's autoloaded sources from being hidden. The reason string stays upstream's
  `dependency-dir` (the closed `IgnoredReason` union); conventions §6.1 names
  it `installed-dependencies` — the coordinator chose upstream's string. A
  `composer.json` under `third_party/` is never a package (and its
  `vendor-dir` is not read).
- **Manifests / workspaces.** `composer.json` replaces `package.json`; the
  workspace declaration is the root manifest's `repositories` entries of
  `type: path` (list or keyed-object form). URLs are normalized (`./`, trailing
  `/`, absolute paths inside the root made relative); URLs outside the root are
  dropped. They are matched with `Glob` (`*`, `?`, `**`); Composer's `glob()`
  brace/bracket syntax is not interpreted. npm/pnpm `workspaces` and
  `pnpm-workspace.yaml` are not read.
- **Coverage note** for unsupported surface reads `non-PHP sources, not analyzed`.
- **Glob** is a port of the upstream matcher (not `fnmatch`). `?` matches one
  UTF-8 code point (upstream: one UTF-16 unit; differs only for astral
  characters); a path that is not valid UTF-8 is matched bytewise. `$` is
  anchored with `D`, so a trailing newline never matches.
- **Filesystem.** Entries are sorted with `strcmp`. A symlink is detected with
  `is_link` before `is_dir`; a Windows junction (which PHP types as neither
  link, dir nor file) is detected through `readlink` and reported as
  `symlink`. An unreadable directory throws `RuntimeException` (upstream's
  `readdir` rejection); warnings are never emitted.

### Syntax (conventions §6.2, §6.3)

- **Parser.** `ParserFactory::createForHostVersion()` with
  `ErrorHandler\Collecting`; one parser instance is reused. After parsing, one
  traversal runs `NameResolver(preserveOriginalNames: true, replaceNodes:
  true)` and `ParentConnectingVisitor` (peer of `setParentNodes`). Class-like
  references become `Name\FullyQualified` with an `originalName` attribute;
  unqualified function/const names stay `Name` with a `namespacedName`
  attribute; declarations get php-parser's `namespacedName` property;
  `self`/`static`/`parent` stay unresolved. NameResolver errors (duplicate
  `use` aliases) are compile errors, not parse diagnostics, and are discarded
  — upstream reports parser diagnostics only.
- **Parser identity.** `SyntaxInventory::$compilerVersion` =
  `<nikic/php-parser version>+php<host major.minor>` (e.g. `5.9.0+php8.3`), from
  `Composer\InstalledVersions` and `PhpVersion::getHostVersion()`;
  `$parserVersion` and `$phpVersion` carry the parts. Parsing depends on the
  host PHP version (no lexer emulation), which is why it is recorded.
- **Diagnostics.** `code` is `parse-error` (peer of `TS<n>`) or `read-error`;
  `message` is php-parser's raw message (no "on line N"). Range = the error's
  file positions; without them, line `startLine` (or 1), column 1. An
  unrecoverable parse yields `statements: []` plus its diagnostic.
- **Positions.** The line map follows PHP's lexer (`\n`, `\r\n`, lone `\r`), so
  lines always equal `Token::$line`. Columns count UTF-16 code units, like
  upstream's string offsets. U+2028/U+2029 are not line breaks (TS counts them).
- **Ranges.** `range` = node `startFilePos` .. `endFilePos + 1`: attributes
  and modifiers included, doc comment excluded (as TS `getStart`).
  `bodyRange` = from the `{` after the signature (attributes, name, params,
  `use` list, return type) to the closing `}`; for `fn` and short (`=>`) hooks,
  the expression.
- **Inventory entries.** `Stmt\Function_`, `Stmt\ClassMethod` with a body
  (`__construct`, case-insensitive, → `constructor`), `Expr\Closure`,
  `Expr\ArrowFunction`, `PropertyHook` with a body (`get` → `get-accessor`,
  `set` → `set-accessor`, named by the property). Methods of anonymous classes
  are entries. A hook on a promoted constructor parameter nests inside the
  constructor (depth 1).
- **Bodiless signatures.** Abstract methods and bodiless hooks (including
  interface hooks, like TS bodiless accessors) count in `signatureCount` and
  per-child-list `overloadSignatures`; interface methods are ignored entirely
  (peer of TS interface members). PHP has no overloads, so
  `overloadSignatures` is 0 for valid code.
- **Names.** Functions/methods: declared name; constructor: `__construct`
  (upstream: `constructor`); hooks: property name. Closures/arrows: contextual
  name from `$name = …` or `static $name = …` (no `$`), else `(anonymous)`.
  Property bindings (`$this->p = …`) name the identity but not the display
  name, as upstream's class fields.
- **Identity** (vocabulary/schema unchanged, version `1.0.0`): mapping per
  conventions §6.2. Choices the conventions leave open: constructor identity
  name is `__construct`; `static::$p = …` binds like `self::$p = …`
  (member `static`); `$this->p = …` → member `instance`; `$name = …` /
  `static $name` → `none`; a property default → `static`/`instance` by
  modifier. Anonymous classes use the same binding rule through their
  `new class` expression (so `$this->p = new class …` is named too).
  Computed targets (`$$v`, `$this->{$p}`, `self::${…}`) → `computed-name`.
  Block scopes: loops (head included), `catch`, and the statement lists of
  `if`/`elseif`/`else`, `try`, `finally`, `switch` cases, braced `declare`,
  bare `{}`; an `if` condition is not a block scope. PHP has no parenthesized
  expression node, so `$a = (fn () => 1)` is identified (upstream:
  anonymous). Names compare exactly: `run` and `Run` are distinct keys (PHP
  resolves them case-insensitively).
- **Line classification.** `code` = covered by a token other than
  `T_WHITESPACE`, `T_COMMENT`, `T_DOC_COMMENT`, `T_OPEN_TAG`, `T_CLOSE_TAG`,
  `T_INLINE_HTML` (and the php-parser sentinel); `<?=` counts as code.
  `SyntaxWork` gets upstream's pattern: `reserve(lines×3)`, one charge per
  line, token and binary-search step, `release(lines×2)`. Absolute charge
  counts differ from upstream because the token streams differ.
- **Walks** (`collectFunctions`, identity, `walkOwnNodes`, declarations) use
  explicit stacks, so deep ASTs cannot overflow the stack or hit Xdebug's
  nesting limit. `walkOwnNodes` visits `Node` instances only (no keyword or
  punctuation tokens: php-parser has none in the AST) in document order;
  nested `FunctionLike` nodes (with or without body) are opaque leaves.
- **FileSyntax additions.** `namespaces` (distinct, source order, `''` for
  global code) and `symbols` (`class`/`interface`/`trait`/`enum`/`function`/
  `const` incl. literal `define()`, fully qualified, anywhere in the file).

### Complexity refactor (2026-11-27, sloppiness < 10)

Behaviour unchanged (byte-identical audits of fixed inputs; no public
signature changed). Every function below was split into private helpers:

- **Cycle `Functions` ↔ `Identity` removed.** The property-hook owner lookup
  moved from `Functions::hookPropertyName()` to `Ast::hookPropertyName()`, the
  shared structural helper both already used. `Functions::hookPropertyName()`
  is removed rather than kept as a delegate: it was a PHP-side public helper
  (listed under the added helpers in §1), not an upstream export (upstream
  `functions.ts` exports only `collectFunctions` and `walkOwnNodes`), and
  nothing else called it. `Identity` calls `Ast` directly and no longer
  depends on `Functions`; `Functions` still calls `Identity`.
- `Functions::collectFunctions()` → `inventoryFacts()` (the frame walk),
  `withIdentities()`.
- `Identity::collectFunctionIdentities()` → `pushChildren()`;
  `assignmentTarget()` → `thisPropertyTarget()`, `ownStaticPropertyTarget()`.
- `Declarations::collectDeclarations()` → `collectSymbols()`.
- `Sloc::classifyLines()` → `unmarkedLines()`, `markTokenLines()`,
  `foldLineKinds()`; the `SyntaxWork` reserve/charge/release sequence is the
  same.
- `Classify::classifyPhpFile()` → `configOverride()`.
- `Inventory::discoverSourceInventory()` → `packagesOf()`, `classifyFiles()`,
  `unsupportedPackages()`; `walk()` → `sortedEntryNames()`, `handleEntry()`;
  `handleFile()` → `recordPhpFile()`; `vendorDirOf()` → `relativeToManifest()`;
  `composerPathRepositoryGlobs()` → `pathRepositoryGlob()`.

### Rector dead-code pass (2026-11-28, `check:rector`)

Behaviour unchanged. `Classify::classifyPhpFile()` takes the basename from
`array_pop()` without a `(string)` (`explode()` never returns an empty
list); `Functions::nameOf()` (private) lost its unused `$kind` parameter.
Kept: the unused public parameter `$packagePath` of `classifyPhpFile()`
(public API; `Inventory` applies `isFrameworkRuntime()` itself, so the
parameter's docblock describes nothing the method does), which is why
`rector.php` skips `RemoveUnusedPublicMethodParameterRector`.

### Security hardening (2026-12, untrusted pull requests audited in CI)

- **Glob matching is polynomial.** Upstream's `matchFrom` recursion is
  exponential in the number of `**` segments (10 `**` against a path 26
  directories deep ran past 120 s). `Glob` collapses consecutive `**` and
  memoizes each (pattern segment, path segment) state; `**` either stops or
  consumes one more segment. Same matches; test `GlobTest` "matchGlob cost".
- **A file symlink is followed only inside the root.** Upstream follows
  every symlinked file; discovery now reports a file link whose real path
  is outside the root as `ignored: symlink` (never read), and
  `Syntax\Inventory` re-checks containment before reading (a file swapped
  for a link after discovery gets a `read-error` "resolves outside the
  audited workspace").
- **Source size cap.** `Syntax\Inventory::MAX_SOURCE_BYTES` (4 MiB): a
  larger file is discovered and counted but never read or parsed; it gets
  a `read-error` diagnostic, so the inventory and its metrics are
  `incomplete` (and a budget over a metric left without a value fails
  closed, docs/parity/compare-store-history.md).
- **Manifests are read only inside the root and capped.**
  `Inventory::readManifest($absRoot, $absPath)` reads through
  `Support\BoundedRead` (real path inside the root, at most 1 MiB); a
  `composer.json` linked out of the workspace, or a larger one, reads as
  `[]`, so it can neither steer discovery nor exhaust memory.
- **`config.vendor-dir` cannot hide a package's sources** (`DependencyDirs`). A declared
  vendor dir is ignored as `dependency-dir` only when it lies strictly below
  its manifest's dir, holds a Composer install (`autoload.php`; a fresh
  checkout has nothing installed there, so fresh and installed checkouts
  still audit identically) and neither is nor contains one of the
  manifest's `autoload`/`autoload-dev` `psr-4`/`psr-0`/`classmap`/`files`
  paths. Otherwise it is walked as source. A directory named `vendor` that
  is (or lies inside) such an autoload path is walked too, unless it holds
  `autoload.php`; `node_modules` and every other `vendor` stay ignored.
  Without this, a pull request adding `"config": {"vendor-dir": "src"}`
  turned a failing audit into index 0 and exit 0 despite a trusted
  `--config`. Residual: a layout change that also commits a fake
  `autoload.php` into a non-autoloaded directory still hides it, like any
  rename into `third_party/`, `generated/` or a dot directory; reviewers of
  untrusted pull requests should treat such moves as policy changes.

## 3. No direct peer

- `scriptVariantForPath` / `ScriptVariant` / `FileSyntax.scriptKind` (TS vs
  TSX): dropped.
- The `parseDiagnostics` carrier workaround: not needed (the error handler
  collects).
- `object` identity scope, `#private` names and class static blocks: no PHP
  producer.
- `ts.SourceFile` → `SourceFile` value object (text, AST, tokens, line map);
  `fn.node.getSourceFile()` has no peer (nodes do not know their file), so
  `FunctionFacts` carries only `node` and analyzers take the `FileSyntax`.
- `HOTSPOT_IDENTITY_VERSION` is duplicated as `Identity::HOTSPOT_IDENTITY_VERSION`
  until the contract package lands (see open items).

## 4. Tests

All upstream tests are ported. Adaptations and skips:

- `parse.test.ts` "scriptVariantForPath …" and the TSX variant of
  "parses TS and TSX": skipped, no PHP peer.
- `sloc.test.ts` "scans TSX with the JSX language variant" → inline HTML /
  open/close/echo tag lines (the PHP mixed-language peer).
- `functions.test.ts` overload tests → abstract-method signatures (top-level
  bodiless functions do not exist in PHP); object-literal methods →
  anonymous-class methods and hooks; `export default function` → returned
  closure.
- `identity.test.ts`: `#run` name assertion dropped (no PHP private names);
  "parenthesized binding is anonymous" inverted into a documented PHP test;
  class-static-block case dropped; `for (…) function run() {}` uses a braced
  loop body (PHP's grammar has no unbraced function statement there).
- Symlink tests skip where `symlink()` is not permitted (Windows without
  privileges); a Windows-only junction test covers the directory-link path.
- PHP-only tests: CR/CRLF line maps, UTF-16 columns, name resolution, parser
  identity, heredocs/doc comments, Blade/path-repository/third_party-manifest
  discovery, ignored `vendor/` and `config.vendor-dir`, framework cache
  output, `.phpstorm.meta.php/`, deep-AST walks, `SyntaxWork` accounting,
  declarations.

Result: `vendor/bin/pest tests/Discovery tests/Syntax` — 147 passed, 2 skipped.

Install-dir check (discover + build, this machine): trellis-php — 189 files
(135 production, 54 test), `vendor` ignored, 0.05 s + 1.41 s, ~96 MB;
onnxruntime-php — 17 files, `vendor` ignored, 0.02 s + 0.15 s, ~8 MB. Before
the change trellis-php took ~12.6 s / ~880 MB with 2 913 vendored files parsed.

## 5. Open items

- Swap `Identity::HOTSPOT_IDENTITY_VERSION` for the contract package's
  constant once `src/Contract` exposes it. Shapes consumed here (`SourceConfig`
  `exclude`/`classify`, `SourceCoverage`, `Range`, hotspot identity) follow
  upstream `src/contract/*.ts`; the identity omits `sourceSet` — consumers add
  it (upstream key order: `version, state, scopes, function, sourceSet` after
  the spread; the schema order puts `sourceSet` third).
- No duplication token-kind helper is exposed; the duplication engine
  normalizes `SourceFile::$tokens` itself per conventions §6.4.
