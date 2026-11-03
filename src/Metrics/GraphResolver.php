<?php

declare(strict_types=1);

namespace Trellis\Metrics;

use JsonException;
use ReflectionClass;
use ReflectionFunction;
use Trellis\Discovery\SourceInventory;
use Trellis\Support\BoundedRead;
use Trellis\Support\Containment;
use Trellis\Support\Json;
use Trellis\Support\Path;
use Trellis\Syntax\SyntaxInventory;

/**
 * The resolver of one audit (port of the `GraphResolver` interface of
 * src/metrics/graph-resolve.ts): per-site resolution plus the manifests
 * actually consulted. Built by {@see GraphResolve::createGraphResolver()},
 * which documents the resolution order. Holds lazily-filled caches, so it
 * is a plain (mutable) class; its results are a pure function of the tree.
 *
 * @phpstan-type GraphResolution array{status: string, target?: string, packageName?: string, reason?: string, detail?: string}
 */
final class GraphResolver
{
    /** Dependency/install dir names never consulted (mirrors discovery's ignored dirs). */
    private const DEPENDENCY_DIR_NAMES = ['node_modules', 'vendor'];

    private const MANIFEST = 'composer.json';

    private const CLASS_KINDS = ['class', 'interface', 'trait', 'enum'];

    private string $root;

    /** @var array<string, true> inventoried repo-relative paths */
    private array $inventory = [];

    /** @var array<string, array<string, list<string>>> table kind ('class'|'function'|'const') → key → declaring files (sorted, distinct) */
    private array $symbols = ['class' => [], 'function' => [], 'const' => []];

    /** @var list<string> repo-relative dirs of every discovered package manifest (`''` = the root), sorted */
    private array $manifestDirs = [];

    /** @var list<string> repo-relative dependency dirs (ignored by discovery, or declared `config.vendor-dir`) */
    private array $dependencyDirs = [];

    /** @var array<string, ?string> abs dir → repo-relative dir of its governing manifest (`''` = root), or null */
    private array $governingByDir = [];

    /** @var array<string, array{status: string, manifest: array<mixed>}> repo-relative manifest dir → parsed manifest */
    private array $manifests = [];

    /** @var array<string, string> repo-relative manifest path → status, for every manifest consulted */
    private array $consulted = [];

    /** @var array<string, bool> */
    private array $internalCache = [];

    /** @var array<string, true>|null */
    private ?array $internalConstants = null;

    public function __construct(SourceInventory $source, SyntaxInventory $syntax)
    {
        $this->root = $source->root;
        foreach ($source->files as $file) {
            $this->inventory[$file['path']] = true;
        }
        foreach ($source->packages as $package) {
            if ($package['hasManifest']) {
                $this->manifestDirs[] = $package['path'] === '.' ? '' : $package['path'];
            }
        }
        foreach ($source->ignored as $entry) {
            if ($entry['reason'] === 'dependency-dir') {
                $this->dependencyDirs[] = $entry['path'];
            }
        }
        $this->indexSymbols($syntax);
    }

    /**
     * Resolve one site of the file at repo-relative `$fromPath`. Returns null
     * when the site is not an edge (a same-file symbol, or an undeclared name
     * left to PHP's global space).
     *
     * @param array{kind: string, typeOnly: bool, specifier: ?string, range: array<string, mixed>, fallback?: string, path?: array{base: ?int, text: string}} $site
     * @return GraphResolution|null
     */
    public function resolve(string $fromPath, array $site): ?array
    {
        $governing = $this->governingManifestDir($this->root . '/' . $fromPath);
        if ($site['kind'] === 'include') {
            return $this->resolveInclude($fromPath, $site, $governing);
        }

        return $this->resolveSymbol($fromPath, $site, $governing);
    }

    /**
     * The `composer.json` files consulted, sorted by path.
     *
     * @return list<array{path: string, status: string}>
     */
    public function configs(): array
    {
        $paths = array_map('strval', array_keys($this->consulted));
        usort($paths, strcmp(...));

        return array_map(fn(string $path): array => ['path' => $path, 'status' => $this->consulted[$path]], $paths);
    }

    /**
     * Fill the symbol table: every declared symbol of the syntax inventory,
     * class-likes in one case-insensitive `class` table, each key mapping to
     * its declaring files (sorted, distinct).
     */
    private function indexSymbols(SyntaxInventory $syntax): void
    {
        foreach ($syntax->files as $file) {
            foreach ($file->symbols as $symbol) {
                $table = in_array($symbol['kind'], self::CLASS_KINDS, true) ? 'class' : $symbol['kind'];
                if (!isset($this->symbols[$table])) {
                    continue;
                }
                $key = self::symbolKey($table, $symbol['name']);
                $files = $this->symbols[$table][$key] ?? [];
                if (!in_array($file->path, $files, true)) {
                    $files[] = $file->path;
                    usort($files, strcmp(...));
                }
                $this->symbols[$table][$key] = $files;
            }
        }
    }

    /**
     * @param array{kind: string, specifier: ?string, fallback?: string} $site
     * @return GraphResolution|null
     */
    private function resolveSymbol(string $from, array $site, ?string $governing): ?array
    {
        $kind = $site['kind'];
        $name = (string) $site['specifier'];
        $found = $this->lookup($kind, $name, $from, $governing);
        if ($found !== null) {
            return $found === [] ? null : $found;
        }
        if (isset($site['fallback'])) {
            $global = $this->lookup($kind, $site['fallback'], $from, $governing);

            return $global === [] ? null : $global; // undeclared: PHP's global space, not an edge
        }
        if ($kind !== 'class' && !str_contains($name, '\\')) {
            return null; // a global function/constant declared nowhere: built-in or PHP's global space
        }
        if ($this->isInternal($kind, $name)) {
            return ['status' => 'external', 'packageName' => $name];
        }

        return $this->resolveByPrefix($kind, $name, $governing);
    }

    /**
     * An undeclared, non-built-in symbol: `external` outside every local
     * autoload prefix; inside one (local intent) `out-of-scope` when a class
     * maps to an existing non-inventoried file, else `unresolved`.
     *
     * @return GraphResolution
     */
    private function resolveByPrefix(string $kind, string $name, ?string $governing): array
    {
        $match = $this->matchLocalPrefix($name, $governing);
        if ($match === null) {
            return ['status' => 'external', 'packageName' => $name];
        }
        if ($kind === 'class') {
            $outOfScope = $this->autoloadFile($match['entry'], $match['dir'], $name);
            if ($outOfScope !== null) {
                return ['status' => 'out-of-scope', 'target' => $outOfScope];
            }
        }

        return [
            'status' => 'unresolved',
            'reason' => 'no-target',
            'detail' => sprintf(
                "%s '%s' matches the %s prefix '%s' of %s but is declared in no analyzed file",
                $kind,
                $name,
                strtoupper($match['entry']['style']),
                $match['entry']['prefix'],
                $match['manifest'],
            ),
        ];
    }

    /**
     * Symbol-table lookup: `[]` for a same-file declaration (no edge), a
     * resolution for one or several declaring files, null when undeclared.
     * A class declared in several files resolves only when one of them is
     * the file Composer's autoloader maps the name to (that is resolution,
     * not a guess); otherwise it is `ambiguous-symbol`.
     *
     * @return array{}|GraphResolution|null
     */
    private function lookup(string $kind, string $name, string $from, ?string $governing): ?array
    {
        $files = $this->symbols[$kind][self::symbolKey($kind, $name)] ?? [];
        if ($files === []) {
            return null;
        }
        if (in_array($from, $files, true)) {
            return [];
        }
        if (count($files) === 1) {
            return ['status' => 'local', 'target' => $files[0]];
        }
        $autoloaded = $kind === 'class' ? $this->autoloadedDeclaration($name, $governing, $files) : null;
        if ($autoloaded !== null) {
            return ['status' => 'local', 'target' => $autoloaded];
        }

        return [
            'status' => 'unresolved',
            'reason' => 'ambiguous-symbol',
            'detail' => sprintf("%s '%s' is declared in %d analyzed files: %s", $kind, $name, count($files), implode(', ', $files)),
        ];
    }

    /**
     * @param array{specifier: ?string, path?: array{base: ?int, text: string}} $site
     * @return GraphResolution
     */
    private function resolveInclude(string $from, array $site, ?string $governing): array
    {
        if (!isset($site['path']) || $site['specifier'] === null) {
            return [
                'status' => 'unresolved',
                'reason' => 'non-literal-include',
                'detail' => 'include argument is not a literal path',
            ];
        }
        $absolute = GraphAssets::includeTarget($site['path'], $this->root . '/' . $from);
        $rel = $this->toRepoRelative($absolute);
        if ($rel === null) {
            return ['status' => 'unresolved', 'reason' => 'outside-root', 'detail' => 'resolves above the audited root'];
        }
        if ($this->isDependencyPath($rel, $governing)) {
            return ['status' => 'external', 'packageName' => $rel];
        }
        if (isset($this->inventory[$rel])) {
            return ['status' => 'local', 'target' => $rel];
        }
        if ($this->isAssetInside($absolute)) {
            return ['status' => 'out-of-scope', 'target' => $rel];
        }

        return [
            'status' => 'unresolved',
            'reason' => 'no-target',
            'detail' => sprintf("include path '%s' matched no file", $site['specifier']),
        ];
    }

    /**
     * The local autoload prefix `$name` falls under: the governing manifest
     * (`autoload` + `autoload-dev`) first, then every other workspace
     * package manifest (`autoload`) in path order.
     *
     * @return array{entry: array{style: string, prefix: string, dirs: list<string>}, dir: string, manifest: string}|null
     */
    private function matchLocalPrefix(string $name, ?string $governing): ?array
    {
        foreach ($this->prefixSources($governing) as [$dir, $withDev]) {
            $entry = GraphWorkspace::matchPrefix(GraphWorkspace::autoloadPrefixes($this->manifest($dir), $withDev), $name);
            if ($entry !== null) {
                return ['entry' => $entry, 'dir' => $dir, 'manifest' => self::manifestPath($dir)];
            }
        }

        return null;
    }

    /**
     * Of several declaring `$files`, the one Composer's autoloader maps class
     * `$name` to, or null: the governing manifest's mapping when it names a
     * declaring file; otherwise the other workspace manifests' mappings when
     * they agree on exactly one declaring file (order-independent — two
     * packages mapping the name to different declarations stay ambiguous).
     *
     * @param list<string> $files
     */
    private function autoloadedDeclaration(string $name, ?string $governing, array $files): ?string
    {
        $mapped = [];
        foreach ($this->prefixSources($governing) as [$dir, $withDev]) {
            $hit = $this->mappedDeclaration($dir, $withDev, $name, $files);
            if ($hit !== null && $dir === $governing) {
                return $hit;
            }
            if ($hit !== null) {
                $mapped[$hit] = true;
            }
        }

        return count($mapped) === 1 ? array_key_first($mapped) : null;
    }

    /**
     * The first of `$files` the manifest in `$dir` maps class `$name` to, in
     * Composer's lookup order, or null.
     *
     * @param list<string> $files
     */
    private function mappedDeclaration(string $dir, bool $withDev, string $name, array $files): ?string
    {
        $entries = GraphWorkspace::matchingPrefixes(GraphWorkspace::autoloadPrefixes($this->manifest($dir), $withDev), $name);
        foreach ($entries as $entry) {
            foreach (GraphWorkspace::autoloadCandidates($entry, $name) as $candidate) {
                $rel = $this->toRepoRelative(Path::normalize($this->root . '/' . ($dir === '' ? '' : $dir . '/') . $candidate));
                if ($rel !== null && in_array($rel, $files, true)) {
                    return $rel;
                }
            }
        }

        return null;
    }

    /**
     * Manifests whose autoload prefixes mark local intent, in lookup order:
     * the governing one (with `autoload-dev`), then every other discovered
     * package manifest (without) in path order.
     *
     * @return list<array{string, bool}>
     */
    private function prefixSources(?string $governing): array
    {
        $sources = $governing === null ? [] : [[$governing, true]];
        foreach ($this->manifestDirs as $dir) {
            if ($dir !== $governing) {
                $sources[] = [$dir, false];
            }
        }

        return $sources;
    }

    /**
     * Whether `$absolute` is an existing file that, with every symlink resolved, stays inside the root: a link through
     * a symlinked directory never tells the report whether a file outside the workspace exists (trellis-php hardening).
     */
    private function isAssetInside(string $absolute): bool
    {
        return GraphAssets::resolveAsset($absolute) !== null && Containment::inside($this->root, $absolute);
    }

    /**
     * The repo-relative path of an existing, non-inventoried file the
     * autoload entry maps class `$name` to, or null.
     *
     * @param array{style: string, prefix: string, dirs: list<string>} $entry
     */
    private function autoloadFile(array $entry, string $manifestDir, string $name): ?string
    {
        foreach (GraphWorkspace::autoloadCandidates($entry, $name) as $candidate) {
            $absolute = Path::normalize($this->root . '/' . ($manifestDir === '' ? '' : $manifestDir . '/') . $candidate);
            $rel = $this->toRepoRelative($absolute);
            if ($rel === null || isset($this->inventory[$rel]) || $this->isDependencyPath($rel, $manifestDir)) {
                continue;
            }
            if ($this->isAssetInside($absolute)) {
                return $rel;
            }
        }

        return null;
    }

    /**
     * Repo-relative dir of the nearest `composer.json` walking up from the
     * file at `$absFile` (stopping at the root), or null; cached per dir.
     * The governing manifest is consulted (and recorded) for every resolved
     * site, as upstream records every governing tsconfig.
     */
    private function governingManifestDir(string $absFile): ?string
    {
        $visited = [];
        $dir = Path::dirname($absFile);
        $found = null;
        while (true) {
            if (array_key_exists($dir, $this->governingByDir)) {
                $found = $this->governingByDir[$dir];
                break;
            }
            $visited[] = $dir;
            if (is_file($dir . '/' . self::MANIFEST)) {
                $found = $this->toRepoRelative($dir);
                break;
            }
            $parent = Path::dirname($dir);
            if ($dir === $this->root || $parent === $dir || !Path::isWithin($this->root, $parent)) {
                break;
            }
            $dir = $parent;
        }
        foreach ($visited as $seen) {
            $this->governingByDir[$seen] = $found;
        }
        if ($found !== null) {
            $this->manifest($found);
        }

        return $found;
    }

    /**
     * The decoded manifest in repo-relative `$dir` (lazily read, cached,
     * recorded as consulted); `[]` when unreadable.
     *
     * @return array<mixed>
     */
    private function manifest(string $dir): array
    {
        if (!isset($this->manifests[$dir])) {
            $decoded = self::decodeManifest($this->readText($this->root . '/' . self::manifestPath($dir)));
            $status = $decoded === null ? 'unreadable' : 'parsed';
            $manifest = $decoded ?? [];
            $this->manifests[$dir] = ['status' => $status, 'manifest' => $manifest];
            $this->consulted[self::manifestPath($dir)] = $status;
            $vendorDir = self::declaredVendorDir($dir, $manifest);
            if ($vendorDir !== null) {
                $this->dependencyDirs[] = $vendorDir;
            }
        }

        return $this->manifests[$dir]['manifest'];
    }

    /**
     * The text of the file at `$absolute`, `false` when it is not a readable file, resolves outside the audited root
     * (a symlink out of the workspace) or is over {@see BoundedRead::MAX_BYTES} (trellis-php hardening; warnings swallowed).
     */
    private function readText(string $absolute): string|false
    {
        return BoundedRead::file($this->root, $absolute) ?? false;
    }

    /**
     * The decoded manifest object, or null when the text is missing, is not
     * JSON, or is not a JSON object (`{}` decodes to `[]` and counts).
     *
     * @return array<mixed>|null
     */
    private static function decodeManifest(string|false $text): ?array
    {
        if ($text === false) {
            return null;
        }
        try {
            $decoded = Json::decode($text);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) && ($decoded === [] || !array_is_list($decoded)) ? $decoded : null;
    }

    /**
     * The repo-relative install dir a manifest in repo-relative `$dir`
     * declares as a relative `config.vendor-dir`, or null when absent, blank,
     * absolute or outside the tree.
     *
     * @param array<mixed> $manifest
     */
    private static function declaredVendorDir(string $dir, array $manifest): ?string
    {
        $vendorDir = $manifest['config']['vendor-dir'] ?? null;
        if (!is_string($vendorDir) || trim($vendorDir) === '' || Path::isAbsolute($vendorDir)) {
            return null;
        }
        $resolved = Path::normalize(($dir === '' ? '' : $dir . '/') . Path::toPosix($vendorDir));

        return $resolved === '.' || $resolved === '..' || str_starts_with($resolved, '../') ? null : $resolved;
    }

    /** True when repo-relative `$rel` lies inside a Composer/npm install dir (never consulted). */
    private function isDependencyPath(string $rel, ?string $governing): bool
    {
        if (isset($this->inventory[$rel])) {
            return false; // discovery walked it as source (e.g. a `vendor` dir inside an autoload root)
        }
        if ($governing !== null) {
            $this->manifest($governing); // registers its config.vendor-dir
        }
        $segments = explode('/', $rel);
        array_pop($segments);
        foreach ($segments as $segment) {
            if (in_array($segment, self::DEPENDENCY_DIR_NAMES, true)) {
                return true;
            }
        }
        foreach ($this->dependencyDirs as $dir) {
            if (str_starts_with($rel, $dir . '/')) {
                return true;
            }
        }

        return false;
    }

    /** True when `$name` is a class-like, function or constant built into the running PHP. */
    private function isInternal(string $kind, string $name): bool
    {
        $key = $kind . ':' . $name;
        if (!isset($this->internalCache[$key])) {
            $this->internalCache[$key] = match ($kind) {
                'class' => (class_exists($name, false) || interface_exists($name, false) || trait_exists($name, false)
                    || enum_exists($name, false)) && (new ReflectionClass($name))->isInternal(),
                'function' => function_exists($name) && (new ReflectionFunction($name))->isInternal(),
                default => isset($this->internalConstants()[$name]),
            };
        }

        return $this->internalCache[$key];
    }

    /** @return array<string, true> */
    private function internalConstants(): array
    {
        if ($this->internalConstants === null) {
            $this->internalConstants = [];
            foreach (get_defined_constants(true) as $category => $constants) {
                if ($category === 'user') {
                    continue;
                }
                foreach (array_keys($constants) as $constant) {
                    $this->internalConstants[(string) $constant] = true;
                }
            }
        }

        return $this->internalConstants;
    }

    /** Repo-relative POSIX path of `$absolute`, or null when above (or equal to) the root. */
    private function toRepoRelative(string $absolute): ?string
    {
        if (!Path::isWithin($this->root, $absolute)) {
            return null;
        }

        return Path::relative($this->root, $absolute);
    }

    private static function manifestPath(string $dir): string
    {
        return $dir === '' ? self::MANIFEST : $dir . '/' . self::MANIFEST;
    }

    /**
     * Table key: class-likes and functions are case-insensitive; a constant's
     * namespace is case-insensitive and its name case-sensitive.
     */
    private static function symbolKey(string $table, string $name): string
    {
        $name = ltrim($name, '\\');
        if ($table !== 'const') {
            return strtolower($name);
        }
        $pos = strrpos($name, '\\');

        return $pos === false ? $name : strtolower(substr($name, 0, $pos)) . substr($name, $pos);
    }
}
