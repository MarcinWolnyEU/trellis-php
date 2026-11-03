<?php

declare(strict_types=1);

namespace Trellis\Metrics;

use Trellis\Support\Path;

/**
 * Port of src/metrics/graph-assets.ts — literal include targets and exact
 * asset probing (SPEC §5.4, trellis-f6b0; conventions §6.5).
 *
 * Upstream probes relative/alias imports of non-source assets (`.css`,
 * `.svg`) for an exact existing file. The PHP peer is the literal
 * `include`/`require` target:
 *
 * - {@see self::includeTarget()} turns an evaluated literal include path
 *   (see {@see GraphImports}) into an absolute, normalized path — exactly
 *   PHP's string concatenation: `__DIR__ . 'x.php'` is the sibling
 *   `<dir>x.php`, not `<dir>/x.php`. A plain relative path resolves against
 *   the including file's directory (PHP would consult `include_path` and the
 *   working directory first — unknowable statically; the file's own
 *   directory is PHP's final fallback and the overwhelmingly common intent).
 * - {@see self::resolveAsset()} accepts **exact files only**: it never
 *   appends or substitutes extensions and never looks inside Composer's
 *   install dir (the caller classifies those as externals first). An
 *   existing file outside the analyzed inventory (`.phtml`/`.inc` templates,
 *   excluded build output) is `out-of-scope`; a missing one stays
 *   `unresolved`.
 */
final class GraphAssets
{
    /**
     * Absolute normalized POSIX path of a literal include from the file at
     * `$absFrom`.
     *
     * @param array{base: ?int, text: string} $path
     */
    public static function includeTarget(array $path, string $absFrom): string
    {
        $text = Path::toPosix($path['text']);
        $base = $path['base'];
        if ($base === null) {
            return Path::isAbsolute($text) ? Path::normalize($text) : Path::normalize(Path::dirname($absFrom) . '/' . $text);
        }
        if ($base < 0) {
            return Path::normalize($absFrom . $text);
        }
        $dir = Path::dirname($absFrom);
        for ($i = 0; $i < $base; $i++) {
            $dir = Path::dirname($dir);
        }

        return Path::normalize($dir . $text);
    }

    /** `$absPath` when it names an existing regular file, else null (exact match only). */
    public static function resolveAsset(string $absPath): ?string
    {
        if ($absPath === '' || str_contains($absPath, "\0")) {
            return null;
        }

        return is_file($absPath) ? $absPath : null;
    }
}
