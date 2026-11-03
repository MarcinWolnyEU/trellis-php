<?php

declare(strict_types=1);

namespace Trellis\Discovery;

/**
 * Port of src/discovery/classify.ts (SPEC §3.1, §3.3, §6.5; conventions §6.1).
 *
 * Source-set classification — documented defaults plus explicit per-repo
 * overrides from the audit configuration.
 *
 * Recognized PHP source: files ending in `.php`, except Blade templates
 * (`*.blade.php`). Everything else is unsupported surface (§3.3) — see
 * {@see self::UNSUPPORTED_SOURCE_EXTENSIONS}.
 *
 * Classification precedence (first match wins):
 * 0. config `source.exclude` — handled by the inventory walk; an excluded
 *    file is never classified at all.
 * 1. config `source.classify` — explicit overrides win over every default;
 *    patterns are evaluated in sorted order so ties are deterministic.
 * 2. `vendored` — any ancestor directory named `third_party` (committed
 *    third-party copies). Composer's install dir (`vendor/`, or a manifest's
 *    `config.vendor-dir`) is the peer of `node_modules`: the inventory walk
 *    ignores it and never reads it, so it never reaches classification.
 * 3. `generated` — any ancestor directory named `generated` / `__generated__`,
 *    or a basename marker `.gen.` / `.generated.`. (Framework runtime output —
 *    `var/**`, `storage/framework/**`, `bootstrap/cache/**` under a package
 *    root — never reaches classification: the inventory counts it as excluded
 *    build output, see {@see self::isFrameworkRuntime()}.)
 * 4. `declaration-only` (peer of `.d.ts`: declarations without bodies to
 *    measure) — basename `*.stub.php`, `.phpstorm.meta.php` (the file, or any
 *    file inside a `.phpstorm.meta.php/` directory), `_ide_helper*.php`, or
 *    any file under a directory named `stubs`.
 * 5. `test` — basename `*Test.php` / `*TestCase.php`, a `.test.` / `.spec.`
 *    marker, or any ancestor directory named `test` / `tests` / `Tests` /
 *    `__tests__`.
 * 6. `production` — everything else.
 */
final class Classify
{
    /**
     * File extensions counted as **unsupported** source surface (SPEC §3.3):
     * real source in languages (or template dialects) trellis-php does not
     * analyze. Upstream's non-language list with `.php` removed and the
     * TypeScript extensions added, plus PHP-adjacent template/test formats.
     * Reported as coverage, never as cleanliness. `.blade.php` is matched as
     * a double extension before the plain last-dot extension.
     */
    public const UNSUPPORTED_SOURCE_EXTENSIONS = [
        '.js',
        '.mjs',
        '.cjs',
        '.jsx',
        '.py',
        '.swift',
        '.go',
        '.rs',
        '.java',
        '.kt',
        '.kts',
        '.rb',
        '.c',
        '.h',
        '.cc',
        '.cpp',
        '.hpp',
        '.cs',
        '.scala',
        '.ts',
        '.tsx',
        '.mts',
        '.cts',
        '.blade.php',
        '.phtml',
        '.inc',
        '.phpt',
        '.twig',
    ];

    private const BLADE_SUFFIX = '.blade.php';
    private const TEST_BASENAME_RE = '/(?:Test|TestCase)\.php$|\.(?:test|spec)\.[^.]+$/D';
    private const GENERATED_BASENAME_RE = '/\.(?:gen|generated)\.[^.]+$/D';
    private const STUB_BASENAME_RE = '/\.stub\.php$|^_ide_helper.*\.php$|^\.phpstorm\.meta\.php$/D';

    private const VENDORED_DIRS = ['third_party'];
    private const GENERATED_DIRS = ['generated', '__generated__'];
    /** Framework runtime output, relative to a package root (Symfony `var/`, Laravel). */
    private const FRAMEWORK_CACHE_DIRS = ['var', 'storage/framework', 'bootstrap/cache'];
    private const DECLARATION_DIRS = ['stubs', '.phpstorm.meta.php'];
    private const TEST_DIRS = ['test', 'tests', 'Tests', '__tests__'];

    /** True when `$path` is analyzed PHP source (`.php`, but not `.blade.php`). Peer of `isTypeScriptSource`. */
    public static function isPhpSource(string $path): bool
    {
        return str_ends_with($path, '.php') && !str_ends_with(strtolower($path), self::BLADE_SUFFIX);
    }

    /** True when `$path` is unsupported source per {@see self::UNSUPPORTED_SOURCE_EXTENSIONS}. */
    public static function isUnsupportedSource(string $path): bool
    {
        $ext = self::unsupportedExtension($path);

        return $ext !== null && in_array($ext, self::UNSUPPORTED_SOURCE_EXTENSIONS, true);
    }

    /**
     * The lowercased extension `$path` is counted under — `.blade.php` for
     * Blade templates, else the text from the last dot; `null` without a dot.
     */
    public static function unsupportedExtension(string $path): ?string
    {
        $lower = strtolower($path);
        if (str_ends_with($lower, self::BLADE_SUFFIX)) {
            return self::BLADE_SUFFIX;
        }
        $dot = strrpos($path, '.');

        return $dot === false ? null : substr($lower, $dot);
    }

    /**
     * Classify one repo-relative PHP path into exactly one source set using
     * the precedence documented above. Pure: no filesystem access. Exclusion
     * is NOT checked here — excluded files never reach classification. Peer
     * of `classifyTsFile`.
     *
     * @param array{exclude?: list<string>, classify?: array<string, string>}|null $config upstream `SourceConfig`
     * @param string $packagePath root of the owning package (`.` = repo root): framework cache
     *        output is recognized relative to it
     * @return array{sourceSet: string, rule: string}
     */
    public static function classifyPhpFile(string $path, ?array $config = null, string $packagePath = '.'): array
    {
        $override = self::configOverride($path, $config['classify'] ?? []);
        if ($override !== null) {
            return $override;
        }
        $segments = explode('/', $path);
        $basename = array_pop($segments);
        $dirs = $segments;
        if (self::anyIn($dirs, self::VENDORED_DIRS)) {
            return ['sourceSet' => 'vendored', 'rule' => 'default:vendored-dir'];
        }
        if (self::anyIn($dirs, self::GENERATED_DIRS) || preg_match(self::GENERATED_BASENAME_RE, $basename) === 1) {
            return ['sourceSet' => 'generated', 'rule' => 'default:generated'];
        }
        if (self::anyIn($dirs, self::DECLARATION_DIRS) || preg_match(self::STUB_BASENAME_RE, $basename) === 1) {
            return ['sourceSet' => 'declaration-only', 'rule' => 'default:declaration'];
        }
        if (preg_match(self::TEST_BASENAME_RE, $basename) === 1 || self::anyIn($dirs, self::TEST_DIRS)) {
            return ['sourceSet' => 'test', 'rule' => 'default:test'];
        }

        return ['sourceSet' => 'production', 'rule' => 'default:production'];
    }

    /**
     * True when `$path` lies in a framework runtime dir (Symfony `var/`, Laravel
     * `storage/framework/`, `bootstrap/cache/`) directly under the package root
     * `$packagePath`. Such dirs hold caches, logs and tool state (e.g. PHPStan's
     * `var/phpstan`) — often thousands of generated PHP files — so the inventory
     * excludes them as build output: counted, never parsed. PHP-specific; no
     * upstream peer.
     */
    public static function isFrameworkRuntime(string $path, string $packagePath): bool
    {
        if ($packagePath !== '.' && $packagePath !== '') {
            if (!str_starts_with($path, $packagePath . '/')) {
                return false;
            }
            $path = substr($path, strlen($packagePath) + 1);
        }
        foreach (self::FRAMEWORK_CACHE_DIRS as $dir) {
            if (str_starts_with($path, $dir . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The first `source.classify` override (patterns in sorted order) whose
     * glob matches `$path`, or null when none does.
     *
     * @param array<string, string> $overrides pattern → source set
     * @return array{sourceSet: string, rule: string}|null
     */
    private static function configOverride(string $path, array $overrides): ?array
    {
        $patterns = array_map('strval', array_keys($overrides));
        usort($patterns, strcmp(...));
        foreach ($patterns as $pattern) {
            if (Glob::matchGlob($pattern, $path)) {
                return ['sourceSet' => $overrides[$pattern], 'rule' => 'config:classify:' . $pattern];
            }
        }

        return null;
    }

    /**
     * @param list<string> $dirs
     * @param list<string> $names
     */
    private static function anyIn(array $dirs, array $names): bool
    {
        foreach ($dirs as $dir) {
            if (in_array($dir, $names, true)) {
                return true;
            }
        }

        return false;
    }
}
