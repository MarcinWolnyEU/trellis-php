<?php

declare(strict_types=1);

namespace Trellis\Standards;

use RuntimeException;

/**
 * Port of `ManifestError` from src/standards/manifest.ts — a manifest
 * load/verification failure, naming the offending file path (or the dotted
 * schema path of the first violation; empty when the manifest itself could
 * not be read).
 *
 * The manifest filename lives here ({@see self::MANIFEST_FILE}) rather than on
 * the loader that throws this error: the loader re-exports it as
 * {@see Manifest::MANIFEST_FILE}, so the dependency runs one way only
 * (`Manifest` → `ManifestError`).
 */
final class ManifestError extends RuntimeException
{
    /** The manifest filename every message names (upstream `MANIFEST_FILE`). */
    public const MANIFEST_FILE = 'manifest.yaml';

    public readonly string $path;

    public function __construct(string $message, string $path)
    {
        parent::__construct(
            $path !== '' ? sprintf('%s [%s]: %s', self::MANIFEST_FILE, $path, $message)
                : sprintf('%s: %s', self::MANIFEST_FILE, $message),
        );
        $this->path = $path;
    }
}
