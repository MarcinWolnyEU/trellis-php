<?php

declare(strict_types=1);

namespace Trellis\Metrics;

/**
 * Port of src/metrics/graph-workspace.ts — workspace-package manifest
 * machinery for dependency resolution (SPEC §5.4, trellis-d214;
 * conventions §6.5) — the **pure** half: no filesystem, no resolver state.
 *
 * Upstream resolves a bare specifier naming a workspace package through that
 * package's `package.json` `exports`/`main`. Composer has no entry points:
 * a package declares **autoload prefixes** instead, so the PHP peer is the
 * Composer autoload machinery (documented supported subset):
 *
 * - `autoload` (and, for the governing manifest only, `autoload-dev`) —
 *   `psr-4` and `psr-0` maps of namespace prefix → directory (a string or a
 *   list of strings). Other autoload kinds (`classmap`, `files`,
 *   `exclude-from-classmap`) need no peer: declarations are found through
 *   the inventory's symbol table, not by scanning paths. Malformed shapes
 *   (non-object maps, non-string directories) contribute nothing — the peer
 *   of `unsupported-exports`, which can never resolve anything either.
 * - A symbol name **matches** a prefix when it starts with it
 *   (case-insensitively — PHP class names are case-insensitive); PSR-4
 *   entries are consulted before PSR-0 (Composer's lookup order) and the
 *   longest matching prefix wins within a style — the peer of upstream's
 *   "longest literal prefix wins" wildcard rule. An empty prefix (a fallback
 *   directory) matches every name.
 * - A match marks the symbol as **local intent**: it is resolved through the
 *   symbol table, or else reported `unresolved`, never `external`. The
 *   candidate file paths a match maps to ({@see self::autoloadCandidates()})
 *   are probed only to classify an undeclared class as `out-of-scope`.
 *
 * Prefix entry shape: `['style' => 'psr-4'|'psr-0', 'prefix' => string,
 * 'dirs' => list<string>]`.
 */
final class GraphWorkspace
{
    /** Autoload styles consulted, in Composer's lookup order. */
    private const STYLES = ['psr-4', 'psr-0'];

    /**
     * The PSR-4/PSR-0 prefix entries declared by one manifest, `autoload`
     * first, then (when `$withDev`) `autoload-dev`, in declaration order.
     *
     * @param array<mixed> $manifest decoded `composer.json`
     * @return list<array{style: string, prefix: string, dirs: list<string>}>
     */
    public static function autoloadPrefixes(array $manifest, bool $withDev): array
    {
        $entries = [];
        foreach ($withDev ? ['autoload', 'autoload-dev'] : ['autoload'] as $section) {
            $autoload = $manifest[$section] ?? null;
            if (!is_array($autoload)) {
                continue;
            }
            foreach (self::STYLES as $style) {
                array_push($entries, ...self::stylePrefixes($style, $autoload[$style] ?? null));
            }
        }

        return $entries;
    }

    /**
     * The entries of one `psr-4`/`psr-0` map, in declaration order; none
     * for a malformed map (not an object) and for prefixes without a usable
     * directory list.
     *
     * @return list<array{style: string, prefix: string, dirs: list<string>}>
     */
    private static function stylePrefixes(string $style, mixed $map): array
    {
        if (!is_array($map) || array_is_list($map) && $map !== []) {
            return [];
        }
        $entries = [];
        foreach ($map as $prefix => $dirs) {
            $list = self::dirList($dirs);
            if ($list !== []) {
                $entries[] = ['style' => $style, 'prefix' => (string) $prefix, 'dirs' => $list];
            }
        }

        return $entries;
    }

    /**
     * The entry `$symbol` falls under: PSR-4 before PSR-0, longest prefix
     * first, declaration order on ties; null when no prefix matches.
     *
     * @param list<array{style: string, prefix: string, dirs: list<string>}> $entries
     * @return array{style: string, prefix: string, dirs: list<string>}|null
     */
    public static function matchPrefix(array $entries, string $symbol): ?array
    {
        return self::matchingPrefixes($entries, $symbol)[0] ?? null;
    }

    /**
     * Every entry `$symbol` falls under, in Composer's lookup order (PSR-4
     * before PSR-0, longest prefix first, declaration order on ties).
     *
     * @param list<array{style: string, prefix: string, dirs: list<string>}> $entries
     * @return list<array{style: string, prefix: string, dirs: list<string>}>
     */
    public static function matchingPrefixes(array $entries, string $symbol): array
    {
        $matches = array_values(array_filter(
            $entries,
            static fn(array $entry): bool => strncasecmp($symbol, $entry['prefix'], strlen($entry['prefix'])) === 0,
        ));
        usort($matches, static function (array $a, array $b): int {
            if ($a['style'] !== $b['style']) {
                return $a['style'] === 'psr-4' ? -1 : 1;
            }

            return strlen($b['prefix']) <=> strlen($a['prefix']);
        });

        return $matches;
    }

    /**
     * The file paths (relative to the manifest's directory, POSIX) Composer
     * would try for class `$symbol` under a matching `$entry`.
     *
     * - PSR-4: `<dir>/<symbol minus prefix, \ → />.php`;
     * - PSR-0: `<dir>/<namespace, \ → />/<class name, _ → />.php` (the
     *   prefix stays part of the path).
     *
     * @param array{style: string, prefix: string, dirs: list<string>} $entry
     * @return list<string>
     */
    public static function autoloadCandidates(array $entry, string $symbol): array
    {
        if ($entry['style'] === 'psr-4') {
            $logical = str_replace('\\', '/', substr($symbol, strlen($entry['prefix']))) . '.php';
        } else {
            $pos = strrpos($symbol, '\\');
            $namespace = $pos === false ? '' : str_replace('\\', '/', substr($symbol, 0, $pos + 1));
            $class = $pos === false ? $symbol : substr($symbol, $pos + 1);
            $logical = $namespace . str_replace('_', '/', $class) . '.php';
        }
        $candidates = [];
        foreach ($entry['dirs'] as $dir) {
            $dir = rtrim(str_replace('\\', '/', $dir), '/');
            $candidates[] = $dir === '' || $dir === '.' ? $logical : $dir . '/' . $logical;
        }

        return $candidates;
    }

    /**
     * @return list<string>
     */
    private static function dirList(mixed $dirs): array
    {
        if (is_string($dirs)) {
            return [$dirs];
        }
        if (!is_array($dirs) || !array_is_list($dirs)) {
            return [];
        }
        foreach ($dirs as $dir) {
            if (!is_string($dir)) {
                return [];
            }
        }

        return $dirs;
    }
}
