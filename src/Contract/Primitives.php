<?php

declare(strict_types=1);

namespace Trellis\Contract;

use Trellis\Contract\Schema\NumberSchema;
use Trellis\Contract\Schema\SchemaCache;
use Trellis\Contract\Schema\StringSchema;
use Trellis\Contract\Schema\Z;

/**
 * Port of src/contract/primitives.ts — shared validation primitives for the
 * §6 versioned contracts (SPEC §6).
 *
 * Kept dependency-free so every contract module composes the same notions of
 * identifier, repo-relative path, and version string instead of drifting into
 * per-module regexes.
 */
final class Primitives
{
    /** JS regex source of a dotted identifier. */
    public const DOTTED_ID_PATTERN = '^[a-z][a-z0-9-]*(\.[a-z][a-z0-9-]*)*$';

    /** JS regex source of a semantic version with an optional prerelease suffix. */
    public const VERSION_PATTERN = '^\d+\.\d+\.\d+(?:-[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?$';

    /**
     * Dotted identifier: lowercase segments joined by `.`, each segment
     * starting with a letter and allowing digits and hyphens
     * (`duplication.density`, `complexity.hotspot`, `import-cycle`,
     * `pre-commit-hook`).
     */
    public static function dottedId(): StringSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): StringSchema => Z::string()->regex(
            self::DOTTED_ID_PATTERN,
            "must be a dotted identifier (lowercase segments joined by '.')",
        ));
    }

    /**
     * Repo-relative POSIX path (`src/Audit/Audit.php`). Rejects absolute paths,
     * Windows drive paths, backslashes, empty segments, and `..` traversal so a
     * finding can never point outside the audited root.
     */
    public static function isRepoRelativePath(string $path): bool
    {
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '\\')) {
            return false;
        }
        if (preg_match('/^[A-Za-z]:/', $path) === 1) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    public static function relativePath(): StringSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): StringSchema => Z::string()
            ->min(1)
            ->refine(
                static fn(mixed $path): bool => self::isRepoRelativePath((string) $path),
                'must be a repo-relative POSIX path',
            ));
    }

    /**
     * Semantic version with an optional prerelease suffix (`1.0.0`,
     * `0.1.0-provisional`). All three contract versions (analyzer, scoring,
     * schema — SPEC §3.5) validate against this shape.
     */
    public static function versionString(): StringSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): StringSchema => Z::string()->regex(
            self::VERSION_PATTERN,
            'must be a semantic version (X.Y.Z with optional prerelease suffix)',
        ));
    }

    /** Finite number — rejects `INF`/`NAN` so a measurement can never smuggle in a non-value. */
    public static function finiteNumber(): NumberSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): NumberSchema => Z::number()->finite());
    }

    /**
     * Strictly increasing (unique, sorted by code unit) string values — the
     * `isSortedUnique` helper upstream repeats in analysis.ts, evidence.ts
     * and architecture-policy.ts, shared here once.
     *
     * @param list<string> $values
     */
    public static function isSortedUnique(array $values): bool
    {
        $count = count($values);
        for ($i = 1; $i < $count; $i++) {
            if (strcmp($values[$i - 1], $values[$i]) >= 0) {
                return false;
            }
        }

        return true;
    }
}
