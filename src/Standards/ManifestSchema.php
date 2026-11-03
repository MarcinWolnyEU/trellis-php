<?php

declare(strict_types=1);

namespace Trellis\Standards;

use Trellis\Contract\Schema\ObjectSchema;
use Trellis\Contract\Schema\SchemaCache;
use Trellis\Contract\Schema\Z;

/**
 * Port of the zod schemas `manifestFileSchema` / `manifestSchema` from
 * src/standards/manifest.ts (SPEC §11), on the contract schema library
 * ({@see Z}): strict objects, strict semver versions, `sha256:` digests,
 * relative POSIX paths without `..`, the closed matcher-kind list, and at
 * least one file. Issues carry zod's paths and messages; parsed data comes
 * back in schema key order.
 *
 * `safeParseManifest` / `safeParseFile` keep the package's array result shape
 * (`{success, data}` or `{success: false, issues: [{path, message}]}`).
 *
 * @phpstan-type ManifestFile array{path: string, version: string, hash: string, matcher: string}
 * @phpstan-type ManifestDocument array{version: string, files: list<ManifestFile>}
 * @phpstan-type Issue array{path: list<string|int>, message: string}
 */
final class ManifestSchema
{
    /**
     * How the drift engine compares a target file against its canonical form
     * (re-exported as {@see Manifest::MATCHER_KINDS}):
     *   - `exact` — byte-for-byte identity (fixed scripts/hooks).
     *   - `json-subset` — canonical keys must be present & equal; extra keys allowed.
     *   - `yaml-subset` — same, for YAML documents.
     *   - `text` — whitespace/line-ending–normalized text equality.
     *   - `template` — section/structure-aware (e.g. AGENTS.md headings), not bytes.
     */
    public const MATCHER_KINDS = ['exact', 'json-subset', 'yaml-subset', 'text', 'template'];

    /** One canonical file's manifest entry (`manifestFileSchema`). */
    public static function manifestFile(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            // Relative POSIX path as it appears in a target repo; also locates the file under canonical/.
            'path' => Z::string()->min(1)->refine(
                static fn(mixed $p): bool => is_string($p) && !str_starts_with($p, '/') && !str_contains($p, '\\')
                    && !in_array('..', explode('/', $p), true),
                "must be a relative POSIX path without '..' segments",
            ),
            'version' => self::semver(),
            // `sha256:` + 64 lowercase hex chars — the form Manifest::hashContent emits.
            'hash' => Z::string()->regex('^sha256:[0-9a-f]{64}$', "must be 'sha256:' + 64 hex chars"),
            'matcher' => Z::enum(self::MATCHER_KINDS),
        ]));
    }

    /** The canonical set as a whole: a set-level semver plus its files (`manifestSchema`). */
    public static function manifest(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'version' => self::semver(),
            'files' => Z::array(self::manifestFile())->min(1),
        ]));
    }

    /**
     * Validate a whole manifest document.
     *
     * @return array{success: true, data: ManifestDocument}|array{success: false, issues: non-empty-list<Issue>}
     */
    public static function safeParseManifest(mixed $value): array
    {
        /** @var array{success: true, data: ManifestDocument}|array{success: false, issues: non-empty-list<Issue>} parsed by manifest() */
        return self::result(self::manifest(), $value);
    }

    /**
     * Validate one manifest file entry.
     *
     * @return array{success: true, data: ManifestFile}|array{success: false, issues: non-empty-list<Issue>}
     */
    public static function safeParseFile(mixed $value): array
    {
        /** @var array{success: true, data: ManifestFile}|array{success: false, issues: non-empty-list<Issue>} parsed by manifestFile() */
        return self::result(self::manifestFile(), $value);
    }

    /** Strict semver `MAJOR.MINOR.PATCH` (no pre-release/build metadata). */
    private static function semver(): \Trellis\Contract\Schema\StringSchema
    {
        return Z::string()->regex('^\d+\.\d+\.\d+$', 'must be semver MAJOR.MINOR.PATCH');
    }

    /** @return array<string, mixed> */
    private static function result(ObjectSchema $schema, mixed $value): array
    {
        $result = $schema->safeParse($value);
        if ($result->success) {
            /** @var array<string, mixed> $data */
            $data = $result->data;

            return ['success' => true, 'data' => $data];
        }

        return [
            'success' => false,
            'issues' => array_map(
                static fn(array $issue): array => ['path' => $issue['path'], 'message' => $issue['message']],
                $result->issues(),
            ),
        ];
    }
}
