<?php

declare(strict_types=1);

namespace Trellis\Standards;

use RuntimeException;
use Symfony\Component\Yaml\Yaml;
use Throwable;
use Trellis\Support\Path;

/**
 * Port of src/standards/manifest.ts — the canonical standards manifest
 * (SPEC §11).
 *
 * trellis-php bundles a versioned set of shared tooling files for PHP
 * repositories under {@see Manifest::CANONICAL_DIR} (`src/Standards/canonical/`),
 * described by `src/Standards/manifest.yaml`. The manifest carries, per file:
 * the path it occupies in a target repo, the semver of that file's canonical
 * form, a `sha256:` digest of its exact bytes on disk, and the matcher kind the
 * drift engine ({@see Drift}) uses to compare a target against it.
 *
 * The digest makes the canonical set **byte-tracked**:
 * {@see Manifest::verifyManifest()} recomputes every hash from disk, so any
 * unrecorded edit to a bundled file — or a stale manifest entry — fails the
 * test suite (and therefore CI). The canonical files live inside trellis-php
 * as the single source of truth, versioned in lockstep with the tool.
 *
 * This class is the data layer: the loader + hashing helpers; the schema is
 * {@see ManifestSchema}, the matchers live in {@see Drift}.
 *
 * @phpstan-import-type ManifestDocument from ManifestSchema
 * @phpstan-import-type ManifestFile from ManifestSchema
 * @phpstan-type HashMismatch array{path: string, expected: string, actual: string|null}
 */
final class Manifest
{
    /** Directory holding the bundled canonical files, relative to this class. */
    public const CANONICAL_DIR = 'canonical';

    /**
     * On-disk suffix every bundled file carries under
     * {@see Manifest::CANONICAL_DIR}. The canonical bytes are stored as
     * `<path>.canon` so that no tool auto-discovers them as live config (a
     * `canonical/phpstan.neon.dist` would otherwise be picked up by PHPStan, and
     * a `canonical/.php-cs-fixer.dist.php` is executable PHP that must never be
     * loaded or analyzed as source). The suffix is a storage detail: the
     * manifest `path` and the recorded hash describe the unsuffixed target
     * file, and {@see Manifest::readCanonical()} resolves the storage location.
     */
    public const CANONICAL_SUFFIX = '.canon';

    /**
     * Manifest filename, relative to this class's directory — the name
     * {@see ManifestError} messages carry, which owns it.
     */
    public const MANIFEST_FILE = ManifestError::MANIFEST_FILE;

    /**
     * How the drift engine compares a target file against its canonical form;
     * the closed list is owned by the schema that enforces it
     * ({@see ManifestSchema::MATCHER_KINDS}, where each kind is described).
     */
    public const MATCHER_KINDS = ManifestSchema::MATCHER_KINDS;

    /** Compute the canonical `sha256:`-prefixed digest of a file's exact bytes. */
    public static function hashContent(string $bytes): string
    {
        return 'sha256:' . hash('sha256', $bytes);
    }

    /**
     * On-disk location of the bundled bytes for a canonical `path`, under
     * `$canonicalDir` (defaults to {@see Manifest::CANONICAL_DIR} beside this
     * class). Applies the {@see Manifest::CANONICAL_SUFFIX} storage convention.
     */
    public static function canonicalStoragePath(string $path, ?string $canonicalDir = null): string
    {
        $dir = $canonicalDir ?? Path::toPosix(__DIR__) . '/' . self::CANONICAL_DIR;

        return Path::join($dir, $path . self::CANONICAL_SUFFIX);
    }

    /**
     * Read the bundled canonical bytes for a manifest `path`.
     *
     * @throws RuntimeException if the file is absent — callers that tolerate missing files should catch
     */
    public static function readCanonical(string $path, ?string $canonicalDir = null): string
    {
        $storage = self::canonicalStoragePath($path, $canonicalDir);
        $bytes = is_file($storage) ? @file_get_contents($storage) : false;
        if ($bytes === false) {
            throw new RuntimeException(sprintf('canonical file not found or unreadable: %s', $storage));
        }

        return $bytes;
    }

    /**
     * Load and validate the manifest from `$dir` (defaults to this class's
     * directory). Enforces the schema and that paths are unique.
     *
     * @return ManifestDocument
     * @throws ManifestError on any violation
     */
    public static function loadManifest(?string $dir = null): array
    {
        $file = Path::join($dir ?? Path::toPosix(__DIR__), self::MANIFEST_FILE);
        try {
            $text = is_file($file) ? @file_get_contents($file) : false;
            if ($text === false) {
                throw new RuntimeException('unreadable');
            }
            $raw = Yaml::parse($text, Yaml::PARSE_OBJECT_FOR_MAP);
        } catch (Throwable) {
            throw new ManifestError('source file not found or unreadable', '');
        }

        $result = ManifestSchema::safeParseManifest($raw);
        if (!$result['success']) {
            $issue = $result['issues'][0];
            $where = implode('.', $issue['path']);
            throw new ManifestError($issue['message'], $where === '' ? '<root>' : $where);
        }

        $seen = [];
        foreach ($result['data']['files'] as $entry) {
            if (isset($seen[$entry['path']])) {
                throw new ManifestError('duplicate file path', $entry['path']);
            }
            $seen[$entry['path']] = true;
        }

        return $result['data'];
    }

    /**
     * Recompute every canonical file's digest from disk under `$canonicalDir`
     * (defaults to {@see Manifest::CANONICAL_DIR} beside this class) and return
     * the entries whose recorded hash disagrees — empty when the manifest is in
     * sync. A missing file reports `actual: null`. This is the byte-tracking
     * check the manifest test (and thus CI) runs to fail on undeclared drift.
     *
     * @param ManifestDocument $manifest
     * @return list<HashMismatch>
     */
    public static function verifyManifest(array $manifest, ?string $canonicalDir = null): array
    {
        $mismatches = [];
        foreach ($manifest['files'] as $entry) {
            try {
                $actual = self::hashContent(self::readCanonical($entry['path'], $canonicalDir));
            } catch (RuntimeException) {
                $actual = null;
            }
            if ($actual !== $entry['hash']) {
                $mismatches[] = ['path' => $entry['path'], 'expected' => $entry['hash'], 'actual' => $actual];
            }
        }

        return $mismatches;
    }
}
