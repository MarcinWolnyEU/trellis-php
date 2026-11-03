<?php

declare(strict_types=1);

namespace Trellis\Fleet;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Trellis\Contract\Schema\ObjectSchema;
use Trellis\Contract\Schema\SchemaCache;
use Trellis\Contract\Schema\StringSchema;
use Trellis\Contract\Schema\Z;
use Trellis\Support\Path;

/**
 * Port of src/fleet/targets.ts — the strict declarative fleet configuration
 * (SPEC §11); paths resolve relative to `targets.yaml`.
 *
 * Shapes (plain arrays, upstream key names):
 *
 * - `TargetSpec` `{id, path, config?, canonical?: {version?, allowedDeltas?:
 *   list<{file, paths?, reason}>}}` — one validated declaration as written;
 * - `FleetDefaults` `{canonicalVersion?}`;
 * - `ResolvedTarget` `{spec, absPath, absConfigPath?}` — `absPath` (and
 *   `absConfigPath`) are absolute POSIX paths, relative entries resolved off
 *   the fleet file's directory;
 * - `Fleet` `{defaults, targets: list<ResolvedTarget>, baseDir}`.
 *
 * Unknown keys are rejected at every level (strict schema), the target list
 * must be non-empty and ids unique. The target filesystem is never touched
 * here.
 */
final class Targets
{
    /** The largest targets file read (1 MiB; a fleet of hundreds of targets is a few KiB). */
    public const MAX_TARGETS_BYTES = 1_048_576;
    /** The nesting a targets document may reach (the schema nests four levels). */
    public const MAX_YAML_NESTING = 32;
    /** The YAML aliases a targets document may use (Symfony's default, passed explicitly). */
    public const MAX_YAML_ALIASES = 128;

    /**
     * Default fleet declaration filename, relative to the invocation cwd —
     * the same name {@see TargetsError} messages carry, which owns it.
     */
    public const TARGETS_FILE = TargetsError::TARGETS_FILE;

    /** Strict semver `MAJOR.MINOR.PATCH` — matches the canonical manifest's versioning. */
    private static function semver(): StringSchema
    {
        return Z::string()->regex('^\d+\.\d+\.\d+$', 'must be semver MAJOR.MINOR.PATCH');
    }

    /** The full `targets.yaml` document schema (`targetsSchema`). */
    public static function targetsSchema(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static function (): ObjectSchema {
            // One whitelisted divergence (SPEC §11 `canonical.allowedDeltas`); mirrors the drift `AllowedDelta`.
            $allowedDelta = Z::strictObject([
                'file' => Z::string()->min(1),
                'paths' => Z::array(Z::string()->min(1))->optional(),
                'reason' => Z::string()->min(1),
            ]);
            // Per-repo canonical overrides: version pin + the sanctioned-divergence whitelist.
            $canonical = Z::strictObject([
                'version' => self::semver()->optional(),
                'allowedDeltas' => Z::array($allowedDelta)->optional(),
            ]);
            $target = Z::strictObject([
                'id' => Z::string()->min(1),
                'path' => Z::string()->min(1),
                'config' => Z::string()->min(1)->optional(),
                'canonical' => $canonical->optional(),
            ]);
            $defaults = Z::strictObject([
                'canonicalVersion' => self::semver()->optional(),
            ]);

            return Z::strictObject([
                'defaults' => $defaults->optional(),
                'targets' => Z::array($target)->min(1),
            ]);
        });
    }

    /**
     * Load, validate, and path-resolve the fleet from `$file` (default
     * {@see self::TARGETS_FILE}). Throws {@see TargetsError} on an unreadable
     * or unparsable file, a schema violation (the first issue, located) or a
     * duplicate target id.
     *
     * @return array{defaults: array{canonicalVersion?: string}, targets: list<array<string, mixed>>, baseDir: string}
     * @throws TargetsError
     */
    public static function loadFleet(string $file = self::TARGETS_FILE): array
    {
        $path = Path::resolve($file);
        $raw = self::readYaml($path);

        $result = self::targetsSchema()->safeParse($raw);
        if (!$result->success) {
            $issue = $result->issues()[0] ?? null;
            $where = $issue === null ? '' : implode('.', array_map(strval(...), $issue['path']));

            throw new TargetsError($issue['message'] ?? 'schema validation failed', $where === '' ? '<root>' : $where);
        }
        /** @var array{defaults?: array{canonicalVersion?: string}, targets: list<array<string, mixed>>} $data */
        $data = $result->data;

        $seen = [];
        foreach ($data['targets'] as $target) {
            if (isset($seen[$target['id']])) {
                throw new TargetsError('duplicate target id', $target['id']);
            }
            $seen[$target['id']] = true;
        }

        $baseDir = Path::dirname($path);
        $targets = array_map(static function (array $spec) use ($baseDir): array {
            $resolved = ['spec' => $spec, 'absPath' => Path::resolve($baseDir, $spec['path'])];
            if (isset($spec['config'])) {
                $resolved['absConfigPath'] = Path::resolve($baseDir, $spec['config']);
            }

            return $resolved;
        }, $data['targets']);

        return ['defaults' => $data['defaults'] ?? [], 'targets' => $targets, 'baseDir' => $baseDir];
    }

    /**
     * Map a resolved target (+ fleet defaults) onto the drift options the
     * canonical-drift capability consumes (SPEC §11): the target id as the
     * drift repo label, the resolved canonical version (per-repo override >
     * fleet default > the bundled set), and the repo's allowed deltas. Drift is
     * a separate capability — these options never reach the audit or its
     * score.
     *
     * @param array<string, mixed> $target a `ResolvedTarget`
     * @param array{canonicalVersion?: string} $defaults
     * @return array{repoId: string, canonicalVersion?: string, allowedDeltas?: list<array<string, mixed>>}
     */
    public static function targetDriftOptions(array $target, array $defaults): array
    {
        $spec = $target['spec'];
        $canonicalVersion = $spec['canonical']['version'] ?? $defaults['canonicalVersion'] ?? null;
        $allowedDeltas = $spec['canonical']['allowedDeltas'] ?? null;
        $options = ['repoId' => $spec['id']];
        if ($canonicalVersion !== null) {
            $options['canonicalVersion'] = $canonicalVersion;
        }
        if ($allowedDeltas !== null) {
            $options['allowedDeltas'] = $allowedDeltas;
        }

        return $options;
    }

    /**
     * Read and parse the YAML document; any read or parse failure is the one
     * "not found or unreadable" error (upstream catches both together).
     */
    private static function readYaml(string $path): mixed
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new TargetsError('source file not found or unreadable');
        }
        if ((int) @filesize($path) > self::MAX_TARGETS_BYTES) {
            throw new TargetsError('source file is larger than ' . self::MAX_TARGETS_BYTES . ' bytes; not read');
        }
        set_error_handler(static fn(): bool => true);
        try {
            $text = file_get_contents($path);
        } finally {
            restore_error_handler();
        }
        if ($text === false) {
            throw new TargetsError('source file not found or unreadable');
        }
        try {
            return Yaml::parse($text, 0, self::MAX_YAML_NESTING, self::MAX_YAML_ALIASES);
        } catch (ParseException) {
            throw new TargetsError('source file not found or unreadable');
        }
    }
}
