<?php

declare(strict_types=1);

namespace Trellis\Metrics;

/**
 * Port of src/metrics/graph-types.ts — dependency-graph contract and the
 * **versioned graph policy** (SPEC §5.4, trellis-d214; conventions §6.5).
 *
 * The dependency graph is the resolved, typed dependency structure of the
 * audited workspace: every classified PHP file is a GraphNode; every
 * dependency of a file discovered in the shared parse is a GraphEdge whose
 * EdgeResolution records exactly what it resolved to — a local file, an
 * out-of-scope file, an external symbol/package, or a documented unresolved
 * outcome. Cycle measurement ({@see Cycles}, {@see AnalyzeCycles}) and
 * scoring consume this graph; construction itself never scores.
 *
 * PHP has no import statements. The upstream "import site" becomes a
 * **reference site** (see {@see GraphImports}): a resolved class-like name
 * (after `NameResolver`), a namespaced function/constant name, or a literal
 * `include`/`require`. A file is a module; a symbol resolves to the file that
 * declares it through a global symbol table built from the inventory
 * ({@see GraphResolve}).
 *
 * Documented rules (binding on all consumers):
 *
 * - **Edges are typed.** References in type positions (parameter, return,
 *   property and class-constant types, `instanceof`, `catch`, `Foo::class`,
 *   attributes) are type-only; references that load code (`new`, static
 *   call/property/constant access, `extends`, `implements`, trait `use`,
 *   namespaced function calls/constant fetches, `include`/`require`) are
 *   runtime. Edges are aggregated **per ordered (from, target) pair**: the
 *   edge is runtime when any of its references is runtime, otherwise
 *   type-only, and it is located at its first reference of that class. The
 *   graph always carries the distinction ({@see self::GRAPH_POLICY}
 *   `typeOnlyEdges: retained-distinct`).
 * - **Edge kinds.** `class` (class-like reference: class, interface, trait,
 *   enum), `function`, `const`, `include` (`include`/`require`/`_once`). A
 *   merged pair edge takes the kind of its representative reference. `use`
 *   import statements are compile-time aliases, not sites: the usages they
 *   alias are.
 * - **Self-edges are retained** for literal includes of the file itself; a
 *   reference to a symbol declared in the same file is never an edge.
 * - **Externals are never resolved into.** A symbol declared nowhere in the
 *   analyzed scope whose name matches no local Composer autoload prefix
 *   (vendor packages, PHP built-ins) is an `external` edge recorded by its
 *   fully-qualified name; an include into Composer's install dir is an
 *   `external` edge recorded by its repo-relative path. `vendor/` is never
 *   consulted, so absent dependencies change nothing.
 * - **Unresolved local intent is surfaced.** A symbol matching a local
 *   PSR-4/PSR-0 prefix but declared nowhere, a symbol declared in several
 *   files, an include path matching no file, and a non-literal include are
 *   `unresolved` edges with a machine-checkable reason — distinguishable from
 *   externals and rolled up as `incomplete` coverage (SPEC §3.3).
 *
 * Array shapes (plain arrays at the JSON boundary, upstream key order):
 *
 * - GraphEdge `['from' => string, 'kind' => 'class'|'function'|'const'|'include',
 *   'typeOnly' => bool, 'specifier' => ?string, 'range' => Range,
 *   'resolution' => EdgeResolution]` — `specifier` is the fully-qualified
 *   symbol, or the include path as written; `null` only for a non-literal
 *   include. `range` locates the representative reference (the include
 *   argument for includes, without quotes for a plain string literal).
 * - EdgeResolution, one of `['status' => 'local', 'target' => path]`,
 *   `['status' => 'out-of-scope', 'target' => path]`,
 *   `['status' => 'external', 'packageName' => name]`,
 *   `['status' => 'unresolved', 'reason' => UnresolvedReason, 'detail' => string]`.
 * - GraphNode `['path' => string, 'packagePath' => string, 'sourceSet' => string]`.
 * - GraphConfig `['path' => string, 'status' => 'parsed'|'unreadable']` — a
 *   `composer.json` consulted for autoload prefixes.
 * - ExternalPackage `['name' => string, 'edges' => int]`.
 * - DependencyGraph `['policyVersion', 'root', 'nodes', 'edges', 'externals',
 *   'configs', 'completeness']` — nodes in inventory (sorted) order; edges
 *   grouped by file in node order and in source order (of their
 *   representative reference) within a file; externals and configs sorted.
 * - DependencyGraphAnalysis `['graph' => DependencyGraph, 'metrics' => list<MetricValue>
 *   (sorted by id), 'findings' => list<Finding> (one `graph.unresolved-import`
 *   per unresolved edge, in edge order)]`.
 */
final class GraphTypes
{
    /**
     * The versioned graph policy (SPEC §5.4 "fixed by the (versioned) graph
     * policy"). Bumped from upstream's `1.0.0` to `2.0.0`: the PHP edge source
     * (resolved symbol references and literal includes instead of import
     * statements) changes what an edge is.
     */
    public const GRAPH_POLICY_VERSION = '2.0.0';

    public const GRAPH_POLICY = [
        'version' => self::GRAPH_POLICY_VERSION,
        /** Edges come from resolved symbol references and literal includes (PHP has no imports). */
        'edgeSource' => 'resolved-symbol-references',
        /** Type-only edges keep their identity and are never merged with runtime edges. */
        'typeOnlyEdges' => 'retained-distinct',
        /** Only literal include paths (optionally `__DIR__`-based) become edges; others are unresolved. */
        'includes' => 'literal-only',
        /** A literal include of the file itself records a self-edge; same-file symbols are never edges. */
        'selfEdges' => 'retained',
        /** Externals are recorded by name and never resolved into (`vendor/` is never consulted). */
        'externalPackages' => 'recorded-never-resolved',
        /** A symbol declared in several analyzed files is unresolved, never guessed. */
        'ambiguousSymbols' => 'unresolved',
        /** Unqualified function/constant names declared nowhere locally fall back to PHP's global space: ignored. */
        'globalFallback' => 'ignored',
    ];

    /** Edge kinds. */
    public const EDGE_KINDS = ['class', 'function', 'const', 'include'];

    /**
     * Unresolved reasons (machine-checkable; the edge's `resolution.detail`
     * carries the human-readable text):
     *
     * - `no-target` — a symbol matching a local autoload prefix is declared in
     *   no analyzed file (and its PSR path holds no file), or an include path
     *   matches no file;
     * - `outside-root` — an include path resolves above the audited root;
     * - `ambiguous-symbol` — the symbol is declared in several analyzed files;
     * - `non-literal-include` — the include argument is not a literal path.
     */
    public const UNRESOLVED_REASONS = ['no-target', 'outside-root', 'ambiguous-symbol', 'non-literal-include'];
}
