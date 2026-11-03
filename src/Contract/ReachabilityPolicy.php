<?php

declare(strict_types=1);

namespace Trellis\Contract;

use Trellis\Contract\Schema\EnumSchema;
use Trellis\Contract\Schema\ObjectSchema;
use Trellis\Contract\Schema\RefinementContext;
use Trellis\Contract\Schema\SchemaCache;
use Trellis\Contract\Schema\StringSchema;
use Trellis\Contract\Schema\Z;

/**
 * Port of src/contract/reachability-policy.ts — declarative
 * reachability-context contract (SPEC §16.1/§16.4).
 *
 * Upstream hands this bounded request model to Knip; trellis-php hands it to
 * **dead-code-detector** (shipmonk/dead-code-detector, conventions §6.7), so
 * the request schema is {@see self::deadCodeDetectorProviderRequest()}. The
 * model is unchanged: explicit application/script entries, exported public
 * surfaces and whether test files participate as reachability roots —
 * expressed as **data**, never an executable tool config, never an entry
 * guess. Local non-use never means unnecessary code: a reachability analysis
 * without declared roots can only produce *candidates* over an undefined
 * model, so the request records what the operator asserts and the
 * preparation records what that leaves undefined as explicit contextual
 * assumptions — omitted entries and missing dependency context can never
 * imply confirmed dead code.
 *
 * Root categories:
 *
 * - `entries` — application/script entry files (a CLI front controller, a
 *   package bootstrap, a `bin/` tool): production files where execution
 *   starts, hence reachability roots. A declared entry resolving to a *test*
 *   file is a legitimate explicit root that supplies reachability evidence
 *   while staying classified `test`.
 * - `public` — public surfaces: a file whose declared symbols are public
 *   API, optionally narrowed to one named symbol (`{ path, export }`). A
 *   public surface is the **declared file itself**; nothing it references is
 *   implied public or reachable by the declaration.
 * - `tests` — whether the measured test files participate as reachability
 *   roots (`roots`) or supply no evidence (`excluded`, the default).
 *   Participating test files stay in their own set — never production
 *   members, never in the production project-file denominator.
 *
 * **Absence is a recorded assumption, never a finding:** every key is
 * optional — an absent (or empty) `entries`/`public` declares no
 * reachability claims. Nothing is guessed: no entry is inferred from
 * manifests, framework conventions or directory names, and no absence is
 * read as clean code.
 *
 * **Plugin discovery is disabled:** the schema has no plugin keys at all; a
 * strict object rejects any attempted plugin vocabulary actionably at
 * config-load time (operational exit `1`, SPEC §16.3).
 *
 * Rejections (config-load time, all actionable): unknown keys, duplicate
 * entries, duplicate public surfaces, and invalid declarations (absolute
 * paths, `..` traversal, backslashes, over-length paths, non-identifier
 * symbol names, over-long lists).
 */
final class ReachabilityPolicy
{
    /**
     * The declarative subset's version — part of the normalized configuration
     * identity. Bumping it is a semantics change.
     */
    public const REACHABILITY_POLICY_VERSION = 1;

    /** Declaration bounds: a declared reachability context is always finite and cheap to evaluate. */
    public const MAX_REACHABILITY_ENTRY_FILES = 64;
    public const MAX_REACHABILITY_PUBLIC_SURFACES = 64;
    public const MAX_REACHABILITY_PATH_LENGTH = 256;
    public const MAX_REACHABILITY_EXPORT_NAME_LENGTH = 64;

    /**
     * Whether the measured test files participate as reachability roots.
     * `excluded` (the default) — test files supply no reachability evidence.
     * `roots` — every measured test file supplies reachability evidence,
     * recorded in its own test-root set.
     */
    public const REACHABILITY_TEST_MODES = ['excluded', 'roots'];

    public static function reachabilityTestMode(): EnumSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): EnumSchema => Z::enum(self::REACHABILITY_TEST_MODES));
    }

    /**
     * A declared file path: repo-relative POSIX (`src/Cli/Main.php`), bounded
     * in length. Absolute paths, Windows drive paths, backslashes, empty
     * segments and `..` traversal are rejected — a declaration can never point
     * outside the audited root.
     */
    public static function reachabilityPath(): StringSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): StringSchema => Z::string()
            ->min(1)
            ->max(self::MAX_REACHABILITY_PATH_LENGTH)
            ->refine(
                static fn(mixed $path): bool => Primitives::isRepoRelativePath((string) $path),
                'must be a repo-relative POSIX path',
            ));
    }

    /**
     * A named symbol on a public surface: a PHP identifier (upstream: a
     * JavaScript identifier). A surface without `export` declares the whole
     * file's declarations public.
     */
    public static function reachabilityExportName(): StringSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): StringSchema => Z::string()
            ->regex('^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$', 'must be a PHP identifier')
            ->max(self::MAX_REACHABILITY_EXPORT_NAME_LENGTH));
    }

    /**
     * One declared public surface: the file whose declarations are public API,
     * optionally narrowed to one named symbol. Exactly the two keys; unknown
     * vocabulary is rejected, never reinterpreted.
     */
    public static function reachabilityPublicSurface(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'path' => self::reachabilityPath(),
            'export' => self::reachabilityExportName()->optional(),
        ]));
    }

    /**
     * A dead-code-detector provider request (upstream: the Knip request): the
     * declared reachability context, inline. Every key is optional — an empty
     * request `{}` is valid configuration that declares no reachability claims,
     * and an absent key is recorded as an explicit contextual assumption, never
     * as a clean result.
     *
     * Per-key duplicates are rejected here (config-load time): a repeated
     * entry or public surface is an ambiguous declaration, not silently
     * de-duplicated. A file may appear in both `entries` and `public` — an
     * execution entry can also be a public surface.
     */
    public static function deadCodeDetectorProviderRequest(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'entries' => Z::array(self::reachabilityPath())->max(self::MAX_REACHABILITY_ENTRY_FILES)->optional(),
            'public' => Z::array(self::reachabilityPublicSurface())->max(self::MAX_REACHABILITY_PUBLIC_SURFACES)->optional(),
            'tests' => self::reachabilityTestMode()->optional(),
        ])->superRefine(static function (array $request, RefinementContext $ctx): void {
            $seenEntries = [];
            foreach ($request['entries'] ?? [] as $index => $path) {
                if (isset($seenEntries[$path])) {
                    $ctx->addIssue("entry \"{$path}\" is declared twice — declare each entry file once", ['entries', $index]);
                } else {
                    $seenEntries[$path] = true;
                }
            }
            $seenSurfaces = [];
            foreach ($request['public'] ?? [] as $index => $surface) {
                $key = isset($surface['export']) ? "{$surface['path']}#{$surface['export']}" : $surface['path'];
                if (isset($seenSurfaces[$key])) {
                    $ctx->addIssue("public surface \"{$key}\" is declared twice — declare each surface once", ['public', $index]);
                } else {
                    $seenSurfaces[$key] = true;
                }
            }
        }));
    }
}
