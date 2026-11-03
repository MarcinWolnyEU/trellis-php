<?php

declare(strict_types=1);

namespace Trellis\Standards;

use JsonException;
use Trellis\Support\BoundedRead;
use Trellis\Support\Containment;
use Trellis\Support\Path;

/**
 * Port of src/standards/brand.ts — the static CLI brand check
 * (docs/brand-standard.md), mapped to the PHP/Composer ecosystem. A small,
 * static, offline read of the parts of the brand standard that are cheap to
 * verify from files:
 *
 *   - `bin-pair`      — composer.json `bin` carries the long name (the package
 *                       name without vendor and `-cli`) plus a short alias.
 *                       Bin names are the entries' basenames, as Composer links
 *                       them into `vendor/bin/`.
 *   - `description`   — composer.json `description` is one plain line, no emoji.
 *   - `readme-badges` — README.md carries the Packagist version, CI, and
 *                       license badges.
 *   - `commands`      — src/ registers `prime`, `onboard`, and `setup`
 *                       commands through a symfony/console form:
 *                       `#[AsCommand(name: '…')]`, `->setName('…')`,
 *                       `new Command('…')`, or `static $defaultName = '…'`.
 *
 * Every miss is a finding `{rule, detail}`. Like drift, this is a separate
 * capability: it never feeds the sloppiness index and never throws on a
 * nonconforming repo — a missing file is itself a finding. Nothing in the
 * target is executed or autoloaded; sources are scanned as text.
 *
 * @phpstan-type BrandFinding array{rule: string, detail: string}
 * @phpstan-type BrandReport array{repo: string, rules: list<string>, findings: list<BrandFinding>}
 */
final class Brand
{
    /** The largest `src/` file the command check reads (1 MiB; trellis-php hardening). */
    public const MAX_SOURCE_BYTES = 1_048_576;
    /** The most `src/` bytes the command check reads in all (32 MiB; trellis-php hardening). */
    public const MAX_SOURCE_BYTES_TOTAL = 33_554_432;

    /** The brand rules this check verifies, in report order. */
    public const BRAND_RULES = ['bin-pair', 'description', 'readme-badges', 'commands'];

    /** Commands every brand-conforming CLI registers (`setup` hosts `setup claude`). */
    private const BRAND_COMMANDS = ['prime', 'onboard', 'setup'];

    /** README badge markers: Packagist version, CI workflow, license. */
    private const BADGES = [
        ['Packagist', '/img\.shields\.io\/packagist\/v\//'],
        ['CI', '/actions\/workflows\/[^)' . JsText::WS . ']+\/badge\.svg/u'],
        ['license', '/img\.shields\.io\/(?:badge\/license|packagist\/l\/)/i'],
    ];

    /** Directories never scanned for command registrations (vendored or test code). */
    private const SKIPPED_DIRS = ['vendor', 'third_party', 'node_modules', 'test', 'tests', 'Tests', '__tests__'];

    /**
     * Check one repo against the static parts of the CLI brand standard.
     *
     * @return BrandReport
     */
    public static function checkBrand(string $repoPath): array
    {
        $composer = self::readComposer($repoPath);
        $unread = self::refusal($repoPath, 'composer.json') ?? 'composer.json is missing or invalid';
        $results = $composer !== null
            ? [
                ['bin-pair', self::checkBinPair($composer)],
                ['description', self::checkDescription($composer)],
            ]
            : [
                ['bin-pair', $unread],
                ['description', $unread],
            ];
        $results[] = ['readme-badges', self::checkBadges($repoPath)];
        $results[] = ['commands', self::checkCommands($repoPath)];
        $findings = [];
        foreach ($results as [$rule, $detail]) {
            if ($detail !== null && $detail !== '') {
                $findings[] = ['rule' => $rule, 'detail' => $detail];
            }
        }

        return ['repo' => Path::basename(Path::resolve($repoPath)), 'rules' => self::BRAND_RULES, 'findings' => $findings];
    }

    /**
     * Read and parse `composer.json`, or `null` when absent/invalid. Any JSON
     * object or array is accepted (upstream's `typeof parsed === "object"`).
     *
     * @return array<mixed>|null
     */
    private static function readComposer(string $root): ?array
    {
        $text = self::readBounded($root, 'composer.json');
        if ($text === null) {
            return null;
        }
        try {
            $parsed = json_decode(JsText::decodeUtf8($text), true, 100000, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($parsed) ? $parsed : null;
    }

    /**
     * The package name without vendor and without trailing `-cli` / `-php`
     * suffixes: `acme/seeds-cli` → `seeds`, `marcinwolnyeu/trellis-php` →
     * `trellis`, `acme/ledger-cli-php` → `ledger`.
     */
    private static function longBinName(string $packageName): string
    {
        return (string) preg_replace('/(?:-(?:cli|php))+$/D', '', (string) preg_replace('#^[^/]+/#', '', $packageName));
    }

    /**
     * Bin names Composer would link into `vendor/bin/`: the basename of the
     * `bin` string or of each string entry of the `bin` array, deduplicated.
     *
     * @param array<mixed> $composer
     * @return list<string>
     */
    private static function binNames(array $composer): array
    {
        $bin = $composer['bin'] ?? null;
        $entries = is_string($bin) ? [$bin] : (is_array($bin) ? $bin : []);
        $names = [];
        foreach ($entries as $entry) {
            if (is_string($entry) && $entry !== '') {
                $name = Path::basename($entry);
                if (!in_array($name, $names, true)) {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    /** @param array<mixed> $composer */
    private static function checkBinPair(array $composer): ?string
    {
        $name = is_string($composer['name'] ?? null) ? $composer['name'] : '';
        $long = self::longBinName($name);
        $bins = self::binNames($composer);
        if (!in_array($long, $bins, true)) {
            return sprintf('bin lacks the long name "%s" (has: %s)', $long, $bins === [] ? 'none' : implode(', ', $bins));
        }
        if (count($bins) < 2) {
            return sprintf('bin "%s" has no short alias', $long);
        }

        return null;
    }

    /** @param array<mixed> $composer */
    private static function checkDescription(array $composer): ?string
    {
        $description = is_string($composer['description'] ?? null) ? JsText::trim($composer['description']) : '';
        if ($description === '') {
            return 'composer.json has no description';
        }
        if (str_contains($description, "\n")) {
            return 'description spans more than one line';
        }
        if (preg_match('/\p{Extended_Pictographic}/u', $description) === 1) {
            return sprintf('description contains emoji: "%s"', $description);
        }

        return null;
    }

    private static function checkBadges(string $root): ?string
    {
        $text = self::readBounded($root, 'README.md');
        if ($text === null) {
            return self::refusal($root, 'README.md') ?? 'README.md is missing';
        }
        $readme = JsText::decodeUtf8($text);
        $missing = [];
        foreach (self::BADGES as [$name, $pattern]) {
            if (preg_match($pattern, $readme) !== 1) {
                $missing[] = $name;
            }
        }

        return $missing !== [] ? 'README.md lacks badges: ' . implode(', ', $missing) : null;
    }

    /**
     * The bytes of top-level file `$name`, or `null` when it is absent, resolves outside the repository (a symlink out
     * of it) or is over {@see BoundedRead::MAX_BYTES} — trellis-php hardening: no read leaves the checked repository.
     */
    private static function readBounded(string $root, string $name): ?string
    {
        return BoundedRead::file($root, Path::join($root, $name));
    }

    /**
     * Why an existing top-level `$name` is not read, as a finding detail, or `null` when it is absent or readable.
     * The detail names neither the link target nor any text of the file.
     */
    private static function refusal(string $root, string $name): ?string
    {
        $file = Path::join($root, $name);
        if (!is_file($file) || self::readBounded($root, $name) !== null) {
            return null;
        }

        return sprintf('%s is not read: it resolves outside the repository or is larger than %d bytes', $name, BoundedRead::MAX_BYTES);
    }

    /**
     * All analyzable `.php` sources under `$dir` (not `.blade.php`), skipping
     * test files (`*Test.php`, `*TestCase.php`, `.test.`/`.spec.` markers),
     * test directories, vendored directories, and symlinked directories.
     *
     * @return list<string>
     */
    private static function sources(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $entries = scandir($dir);
        if ($entries === false) {
            return [];
        }
        sort($entries, SORT_STRING);
        $out = [];
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_dir($path)) {
                if (!is_link($path) && !in_array($name, self::SKIPPED_DIRS, true)) {
                    array_push($out, ...self::sources($path));
                }
            } elseif (self::isSourceFile($name)) {
                $out[] = $path;
            }
        }

        return $out;
    }

    private static function isSourceFile(string $name): bool
    {
        return str_ends_with($name, '.php')
            && !str_ends_with($name, '.blade.php')
            && !str_ends_with($name, 'Test.php')
            && !str_ends_with($name, 'TestCase.php')
            && !str_contains($name, '.test.')
            && !str_contains($name, '.spec.');
    }

    /**
     * The symfony/console registration forms for command `$name` (a fixed
     * word from {@see Brand::BRAND_COMMANDS}; `\b` keeps upstream's boundary,
     * so a namespaced `setup:claude` also registers the `setup` namespace).
     *
     * @return list<string>
     */
    private static function commandPatterns(string $name): array
    {
        $q = '["\']' . $name . '\b';

        return [
            '/\bAsCommand\s*\(\s*(?:name\s*:\s*)?' . $q . '/',
            '/\bAsCommand\s*\([^)]*?\bname\s*:\s*' . $q . '/',
            '/->\s*setName\s*\(\s*' . $q . '/',
            '/\bnew\s+\\\\?(?:[A-Za-z_][A-Za-z0-9_]*\\\\)*Command\s*\(\s*(?:name\s*:\s*)?' . $q . '/',
            '/\bstatic\s+(?:\??string\s+)?\$defaultName\s*=\s*' . $q . '/',
        ];
    }

    /**
     * The text of every `src/` source the command check may read: never outside the repository, never a file over
     * {@see self::MAX_SOURCE_BYTES}, never more than {@see self::MAX_SOURCE_BYTES_TOTAL} in all.
     */
    private static function sourceText(string $root): string
    {
        $texts = [];
        $budget = self::MAX_SOURCE_BYTES_TOTAL;
        foreach (self::sources(Path::join($root, 'src')) as $file) {
            $size = (int) @filesize($file);
            if ($size > min(self::MAX_SOURCE_BYTES, $budget) || !Containment::inside($root, $file)) {
                continue;
            }
            $content = (string) @file_get_contents($file, false, null, 0, self::MAX_SOURCE_BYTES);
            $texts[] = $content;
            $budget -= strlen($content);
        }

        return implode("\n", $texts);
    }

    private static function checkCommands(string $root): ?string
    {
        $text = self::sourceText($root);
        $missing = [];
        foreach (self::BRAND_COMMANDS as $name) {
            $registered = false;
            foreach (self::commandPatterns($name) as $pattern) {
                if (preg_match($pattern, $text) === 1) {
                    $registered = true;
                    break;
                }
            }
            if (!$registered) {
                $missing[] = $name;
            }
        }

        return $missing !== [] ? 'src/ registers no command: ' . implode(', ', $missing) : null;
    }
}
