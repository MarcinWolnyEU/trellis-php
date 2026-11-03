# Scoped native hotspot identity

[Back to the README](../README.md)

trellis-php keeps upstream's scoped hotspot identity v1 unchanged: the same
vocabulary, schema, serialization and comparison matrix (upstream contract
decision pl-da6d / trellis-9302, producer trellis-3d6b, matcher
trellis-7cfd). Only the mapping from source forms to identities is new,
because the forms are PHP's. The PHP rules are fixed in
[`docs/porting/conventions.md`](porting/conventions.md) §6.2 and implemented
in `src/Syntax/Identity.php`.

Identity v1 is optional on the general finding contract, but belongs only
to `complexity.hotspot`. Absence means historical provenance, never
ambiguity. Modern producers emit either `identified` or `ambiguous` on every
hotspot. An identified function carries source set, outermost-first named
scopes, and function kind/name/member mode. The finding's relative path
completes identity. Keys serialize as JSON arrays of version, kind, path,
source set, scope tuples and function tuple; locations, rank, ordinals, body
hashes, display names and CC are not keys.

## PHP form table

| PHP form or edit | Identity / comparison expectation |
| --- | --- |
| Named function `function run()` | Kind `function-declaration`, member `none` |
| Method `public function run()` | Kind `method`, member `instance` |
| Static method `public static function run()` | Kind `method`, member `static`; distinct from an instance method of the same name |
| Constructor `__construct` | Kind `constructor`, name `__construct`, member `instance` |
| Property hook `get` / `set` (PHP 8.4) | Kinds `get-accessor` / `set-accessor`, named by the property, member `instance`; distinct even with the same name |
| Abstract or interface method (no body) | No identity or finding; not a function entry |
| Closure bound by `$name = function () {}` or `static $name = …` | Kind `function-expression`, binding name `name` (no `$`), member `none` |
| Arrow function bound by `$name = fn () => …` | Kind `arrow-function`, binding name `name` |
| Closure bound by `$this->prop = …` | Binding name `prop`, member `instance` |
| Closure bound by `self::$prop = …` / `static::$prop = …` | Binding name `prop`, member `static` |
| Closure as a property default | The property name, member per the property's `static` modifier |
| Closure or `fn` passed as an argument, returned, or in an array | Ambiguous: `anonymous` |
| Computed binding (`$$v = …`, `$this->{$p} = …`) | Ambiguous: `computed-name` |
| Class `A::run` / `B::run` | Distinct `class` scopes (short name); adding `B::run` is new |
| Interface, trait, enum | `class` scope named by the short name |
| Namespace `App\Http` | One `namespace` scope named by the full namespace; global code has none |
| Method of an anonymous class bound by `$x = new class { … }` | Scope named by the binding |
| Method of an unbound anonymous class | Ambiguous: `unnamed-scope` |
| Function inside an `if` / `elseif` / `else`, loop, `try` / `catch` / `finally`, `switch` case, braced `declare` or bare `{}` (e.g. a `function_exists` polyfill) | Ambiguous: `block-scope`; blocks are never numbered by source order |
| Nested named function or closure | Includes every enclosing function tuple |
| Duplicate declaration or container identity | All colliding functions and descendants ambiguous: `duplicate`, even if only one is a hotspot |
| Rename / file move / source-set change | Different identity: resolved plus new |
| Comment, blank line, unrelated sibling, same-scope reorder | Same identity, persistent with line shift |
| Body/CC edit of a stable named function | Same identity; metric delta separate |

Further rules:

- Scope ambiguity propagates to descendants. Ordinary function bodies do
  not introduce an extra scope; an `if` condition is not a block scope.
- Only direct bindings name a closure. php-parser has no
  parenthesized-expression node, so `$a = (fn () => 1)` is identified as
  `a`; upstream treats the parenthesized form as anonymous.
- Names compare exactly. PHP resolves function and class names
  case-insensitively, but identity keys are textual, so `run` and `Run` are
  distinct keys.
- If several ambiguity causes apply, the first outermost cause wins.
  Duplicate detection runs over all functions before identities resolve and
  never removes inventory entries.
- Upstream's `object` scope kind, `#private` names and class static blocks
  have no PHP producer.

## Version and reader transition

The vocabulary and versions are upstream's: report schema **1.2.0**,
identity version **1.0.0**, scoring **0.2.0-provisional**. trellis-php's
first analyzer version is **1.0.0**, so no trellis-php report predates
identity. The readers still accept upstream's historical schemas 1.0.0 and
1.1.0 and reject identity fields in them. Schema 1.2.0 requires valid
identity on every native hotspot. Historical schemas never synthesize
identity. Unknown identity versions and malformed identities are
operational read errors, not silent legacy fallback.

| Pair provenance | Required behavior |
| --- | --- |
| Modern / modern, same verified unique key once per side | Persistent, record lineShift |
| Modern / modern, different keys | New / resolved |
| Modern ambiguous on either side | New / resolved, even in a 1:1 file group |
| Duplicate key on either side | Entire key group new / resolved; preserve every occurrence |
| Historical / historical | Existing kind+path 1:1 fallback; n:m remains new/resolved |
| Modern / historical | Report schema/analyzer mismatch refuses scored comparison; standalone finding comparison never pairs them |
| Unknown identity version | Reject at read boundary; no matching fallback |
| Any scored-basis incompatibility | Refuse comparison before finding matching, regardless of matching identities |

A trellis-php report carries the PHP minor version of its parse in every
native analysis identity. Reports from different PHP minor versions are
therefore a scored-basis mismatch, and history never selects one as the
other's baseline.

## Validation

- `tests/Syntax/IdentityTest.php` exercises the PHP form table
  (functions, methods, constructors, hooks, closures and arrow functions in
  every binding position, anonymous classes, block scopes, namespaces,
  duplicates).
- `tests/Metrics/HotspotIdentityTest.php` covers source-set propagation,
  collisions below the hotspot threshold, round trips through the report
  schema and rejected identity payloads.
- `tests/Compare/HotspotIdentityTest.php` runs upstream's attribution
  controls on PHP sources: comment-shifted `alpha`/`beta` yield 0 new,
  0 resolved and 2 persistent; added `gamma` 1/0/2; replacement `beta`
  1/1/0; adding `B::run` beside `A::run` 1/0/1. CC edits stay persistent
  with independent metric deltas, duplicate occurrences are all preserved,
  and anonymous, mixed or unknown identities never enter historical
  fallback.
- `tests/Client/HotspotParityTest.php` runs the same controls through saved
  JSON baselines with `policy.failOnNew: [complexity.hotspot]`, SDK
  audit/compare, CLI `audit --baseline` / `compare --config`, fleet and
  SQLite history:

| Control | New / resolved / persistent hotspots | Policy |
| --- | --- | --- |
| Forty-copy clone corpus, comment added | 0 / 0 / 40 | pass |
| Comment above `alpha`/`beta` | 0 / 0 / 2 | pass |
| Add `gamma` | 1 / 0 / 2 | fail (exit 2) |
| Replace `alpha` with `beta` | 1 / 1 / 0 | fail (exit 2) |
| Add `B::run` beside `A::run` | 1 / 0 / 1 | fail (exit 2) |

Failing commands still emit their JSON report and write the policy reason
to stderr. The tests use real non-Git temporary workspaces without
installed dependencies, an empty CLI `PATH`, and real SQLite databases only
when history is requested. Historical reports load without invented
identities, and crossing to schema 1.2.0 yields the fresh-baseline refusal
in terminal and JSON comparison output.

Upstream's producer-parity run against its pre-producer commit and its
self-audit index record are upstream evidence and are not repeated here.
