<?php

declare(strict_types=1);

namespace Trellis\Metrics;

use Trellis\Discovery\SourceInventory;
use Trellis\Syntax\SyntaxInventory;

/**
 * Port of src/metrics/graph-resolve.ts — workspace-aware reference
 * resolution (SPEC §5.4, trellis-d214; conventions §6.5).
 *
 * {@see self::createGraphResolver()} builds a {@see GraphResolver} that
 * resolves one reference site at a time against **local files and
 * configuration only** — the network is never touched and Composer's install
 * dir (`vendor/`, a manifest's `config.vendor-dir`) is never consulted, so
 * an audit over a tree with absent dependencies resolves exactly the graph
 * the source alone defines (SPEC §8).
 *
 * Resolution order for one symbol reference (documented, binding):
 *
 * 1. **Symbol table** — a global table built from the syntax inventory's
 *    declarations (class-likes and functions keyed case-insensitively,
 *    constants with a case-insensitive namespace and case-sensitive name).
 *    Declared in the referencing file ⇒ no edge; declared in exactly one
 *    other file ⇒ `local`; declared in several files ⇒ `unresolved`
 *    (`ambiguous-symbol`), never a guess.
 * 2. **Global fallback** — an unqualified function/constant name inside a
 *    namespace tries the namespaced name first, then the global name (PHP's
 *    own order). Neither declared locally ⇒ no edge (built-ins and PHP's
 *    global space are not dependencies). A fully-qualified function/constant
 *    without a namespace that is declared nowhere is likewise no edge.
 * 3. **Autoload prefixes** — not declared anywhere: a PHP built-in of the
 *    running host is `external`. Otherwise, when the name matches a PSR-4 /
 *    PSR-0 prefix of the *governing* `composer.json` (the nearest one walking
 *    up from the referencing file, stopping at the audited root; `autoload`
 *    + `autoload-dev`) or of any other workspace package manifest
 *    (`autoload`; the peer of upstream's workspace package names), it is
 *    local intent: a class whose autoload path names an existing file outside
 *    the inventory is `out-of-scope`; anything else is `unresolved`
 *    (`no-target`). An unreadable manifest contributes no prefixes and is
 *    recorded in `configs`.
 * 4. **External** — anything else (vendor packages) is an `external` edge
 *    recorded by its fully-qualified name, never resolved into.
 *
 * Includes: a literal path ({@see GraphAssets::includeTarget()}) inside a
 * Composer install dir is `external` (recorded by repo-relative path, never
 * probed); above the root ⇒ `unresolved` (`outside-root`); inventoried ⇒
 * `local` (the file itself ⇒ a retained self-edge); an existing file
 * outside the inventory ⇒ `out-of-scope`; otherwise `unresolved`
 * (`no-target`). A non-literal include is `unresolved`
 * (`non-literal-include`).
 *
 * Upstream's resolver needs only the source inventory; the PHP resolver also
 * takes the syntax inventory, whose per-file declarations feed the symbol
 * table.
 */
final class GraphResolve
{
    /**
     * Create the resolver for one audit. `$source` supplies the inventoried
     * file set, the package manifests and the ignored dependency dirs;
     * `$syntax` supplies every file's declared symbols.
     */
    public static function createGraphResolver(SourceInventory $source, SyntaxInventory $syntax): GraphResolver
    {
        return new GraphResolver($source, $syntax);
    }
}
