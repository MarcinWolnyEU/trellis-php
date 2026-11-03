<?php

declare(strict_types=1);

namespace Trellis\Scripts;

use Generator;
use JsonException;
use RuntimeException;

/**
 * Shared plumbing for the gate and report scripts in scripts/ (no upstream
 * peer: each upstream Bun script carried its own copy of these helpers).
 * Factored out so trellis-php's own duplication gate (`composer check:dups`)
 * does not flag the scripts against each other.
 *
 * Scripts are plain `php scripts/<name>.php` entry points, not autoloaded:
 * each one `require_once`s this file, defines one `Trellis\Scripts\*` class,
 * and runs its `main()` only when it is the entry script
 * ({@see self::isMain()}, the peer of Bun's `import.meta.main`). Pest tests
 * `require_once` the same files and call the classes directly.
 */
final class ScriptSupport
{
    /** Directory names never descended into by {@see self::walk()}. */
    public const DEFAULT_EXCLUDED_SEGMENTS = ['vendor', 'node_modules', '__golden__'];

    /** True when `$file` is the script PHP was asked to run (not an include). */
    public static function isMain(string $file): bool
    {
        return PHP_SAPI === 'cli' && (get_included_files()[0] ?? null) === $file;
    }

    /**
     * The entry script's arguments (without the script path).
     *
     * @return list<string>
     */
    public static function argv(): array
    {
        $argv = $_SERVER['argv'] ?? [];

        if (!is_array($argv)) {
            return [];
        }

        return array_values(array_filter(array_slice($argv, 1), is_string(...)));
    }

    /**
     * Parse `--flag value` / `--flag` arguments against a spec: `value` keeps
     * the last occurrence, `list` collects every occurrence, `bool` is a
     * presence switch. Bare words are collected under the `''` key.
     *
     * @param list<string> $argv
     * @param array<string, 'value'|'list'|'bool'> $spec
     * @return array<string, string|bool|list<string>>
     */
    public static function parseArgs(array $argv, array $spec): array
    {
        $out = [];
        $count = count($argv);
        for ($i = 0; $i < $count; $i++) {
            $arg = $argv[$i];
            $kind = $spec[$arg] ?? null;
            if ($kind === 'bool') {
                $out[$arg] = true;
            } elseif ($kind === 'value' && isset($argv[$i + 1])) {
                $out[$arg] = $argv[++$i];
            } elseif ($kind === 'list' && isset($argv[$i + 1])) {
                self::appendTo($out, $arg, $argv[++$i]);
            } elseif ($kind === null && !str_starts_with($arg, '--')) {
                self::appendTo($out, '', $arg);
            }
        }

        return $out;
    }

    /**
     * Append `$item` to the list collected under `$key` of parsed arguments.
     *
     * @param array<string, string|bool|list<string>> $out
     */
    private static function appendTo(array &$out, string $key, string $item): void
    {
        $list = $out[$key] ?? [];
        $out[$key] = [...(is_array($list) ? $list : []), $item];
    }

    /**
     * A string-valued flag from {@see self::parseArgs()} output, or null.
     *
     * @param array<string, string|bool|list<string>> $args
     */
    public static function value(array $args, string $flag): ?string
    {
        $value = $args[$flag] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * A list-valued flag from {@see self::parseArgs()} output (empty if absent).
     *
     * @param array<string, string|bool|list<string>> $args
     * @return list<string>
     */
    public static function values(array $args, string $flag): array
    {
        $value = $args[$flag] ?? [];

        return is_array($value) ? $value : [];
    }

    /**
     * Drop absent options (null, or an empty list) so callers' `??` defaults
     * apply — the peer of upstream's `if (args.x) options.x = …` chains.
     *
     * @param array<string, string|list<string>|null> $options
     * @return array<string, string|list<string>>
     */
    public static function present(array $options): array
    {
        return array_filter($options, static fn(string|array|null $v): bool => $v !== null && $v !== []);
    }

    /**
     * The ratchet scripts' shared CLI (`--budget P.json --repo-root R --root
     * src --root scripts`) as scan options; `$budgetKey` names the budget-path
     * option of the calling script.
     *
     * @param list<string> $argv
     * @return array<string, string|list<string>>
     */
    public static function scanOptions(array $argv, string $budgetKey): array
    {
        $args = self::parseArgs($argv, ['--budget' => 'value', '--root' => 'list', '--repo-root' => 'value']);

        return self::present([
            $budgetKey => self::value($args, '--budget'),
            'repoRoot' => self::value($args, '--repo-root'),
            'scanRoots' => self::values($args, '--root'),
        ]);
    }

    /**
     * The shared verdict of the ratchet scripts (file sizes, debt markers):
     * stale budget entries and failures go to stderr under their headings,
     * either one fails the run, otherwise `$ok` is printed. Returns the exit
     * code.
     *
     * @param array{0: string, 1: list<string>, 2: string} $stale heading, entries, footer
     * @param array{0: string, 1: list<string>, 2: string} $failures heading, lines, footer
     * @param resource|null $err the diagnostics stream (default STDERR)
     */
    public static function ratchetVerdict(array $stale, array $failures, string $ok, mixed $err = null): int
    {
        $err = is_resource($err) ? $err : STDERR;
        [$staleHeading, $staleEntries, $staleFooter] = $stale;
        [$failureHeading, $failureLines, $failureFooter] = $failures;
        if ($staleEntries !== []) {
            fwrite($err, $staleHeading . "\n");
            foreach ($staleEntries as $entry) {
                fwrite($err, "  - {$entry}\n");
            }
            fwrite($err, $staleFooter . "\n\n");
        }
        if ($failureLines !== []) {
            fwrite($err, $failureHeading . "\n");
            foreach ($failureLines as $line) {
                fwrite($err, "  {$line}\n");
            }
            fwrite($err, "\n" . $failureFooter . "\n");

            return 1;
        }
        if ($staleEntries !== []) {
            return 1;
        }
        echo $ok, "\n";

        return 0;
    }

    /**
     * Every regular file under `$dir`, depth-first in sorted name order,
     * skipping excluded directory names. A missing directory yields nothing.
     *
     * @param list<string> $excludedSegments
     * @return Generator<int, string>
     */
    public static function walk(string $dir, array $excludedSegments = self::DEFAULT_EXCLUDED_SEGMENTS): Generator
    {
        if (!is_dir($dir)) {
            return;
        }
        $entries = scandir($dir);
        if ($entries === false) {
            return;
        }
        sort($entries, SORT_STRING);
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || in_array($entry, $excludedSegments, true)) {
                continue;
            }
            $full = $dir . '/' . $entry;
            if (is_dir($full)) {
                yield from self::walk($full, $excludedSegments);
            } elseif (is_file($full)) {
                yield $full;
            }
        }
    }

    /**
     * Every `.php` file under the scan roots (each resolved against
     * `$repoRoot`), as repo-relative path => absolute path, skipping excluded
     * directory names and files under any of `$excludePathPrefixes` — the
     * shared file walk of the ratchet scripts (file sizes, debt markers).
     *
     * @param list<string> $roots
     * @param list<string> $excludedSegments
     * @param list<string> $excludePathPrefixes
     * @return Generator<string, string>
     */
    public static function phpFiles(string $repoRoot, array $roots, array $excludedSegments, array $excludePathPrefixes): Generator
    {
        foreach ($roots as $root) {
            foreach (self::walk(self::resolve($repoRoot, $root), $excludedSegments) as $abs) {
                $rel = self::relative($repoRoot, $abs);
                if (str_ends_with($rel, '.php') && !self::hasPrefix($rel, $excludePathPrefixes)) {
                    yield $rel => $abs;
                }
            }
        }
    }

    /**
     * Whether `$path` starts with any of `$prefixes`.
     *
     * @param list<string> $prefixes
     */
    public static function hasPrefix(string $path, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** `$path` relative to `$root`, with forward slashes. */
    public static function relative(string $root, string $path): string
    {
        $root = rtrim(str_replace('\\', '/', $root), '/') . '/';
        $path = str_replace('\\', '/', $path);

        return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
    }

    /** Resolve `$path` against `$base` unless it is already absolute. */
    public static function resolve(string $base, string $path): string
    {
        $absolute = str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('~^[A-Za-z]:[\\\\/]~', $path) === 1;

        return $absolute ? $path : rtrim($base, '/\\') . '/' . $path;
    }

    /** The file's contents, or null when it does not exist or cannot be read. */
    public static function readIfExists(string $path): ?string
    {
        if (!is_file($path)) {
            return null;
        }
        $text = @file_get_contents($path);

        return $text === false ? null : $text;
    }

    /**
     * Decode a JSON object (associative array); `$source` names it in errors.
     *
     * @return array<mixed>
     * @throws RuntimeException when the text is not a JSON object
     */
    public static function decodeObject(string $json, string $source): array
    {
        try {
            $value = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException("{$source}: invalid JSON ({$e->getMessage()})", 0, $e);
        }
        if (!is_array($value)) {
            throw new RuntimeException("{$source}: expected a JSON object");
        }

        return $value;
    }

    /**
     * Whether a decoded (associative) JSON value is an object: a string-keyed
     * array, or the empty array (`{}` and `[]` both decode to `[]`).
     *
     * @phpstan-assert-if-true array<mixed> $value
     */
    public static function isJsonObject(mixed $value): bool
    {
        return is_array($value) && (!array_is_list($value) || $value === []);
    }

    /**
     * Read and decode a JSON object file.
     *
     * @return array<mixed>
     * @throws RuntimeException when the file is missing or not a JSON object
     */
    public static function readJson(string $path): array
    {
        $text = self::readIfExists($path);
        if ($text === null) {
            throw new RuntimeException("{$path}: file not found");
        }

        return self::decodeObject($text, $path);
    }

    /**
     * A composer.json `scripts` map, each script normalized to its list of
     * commands (Composer accepts a string or an array of strings). A missing
     * or unreadable composer.json yields an empty map.
     *
     * @return array<string, list<string>>
     */
    public static function loadComposerScripts(string $composerJsonPath): array
    {
        $text = self::readIfExists($composerJsonPath);
        $manifest = $text === null ? null : json_decode($text, true);
        $scripts = is_array($manifest) && is_array($manifest['scripts'] ?? null) ? $manifest['scripts'] : [];
        $out = [];
        foreach ($scripts as $name => $body) {
            $commands = is_array($body) ? $body : [$body];
            $out[(string) $name] = array_values(array_filter($commands, is_string(...)));
        }

        return $out;
    }

    /**
     * Write `$text` to `$path` unless the file already holds exactly that or
     * this is a dry run; returns the verdict the data updaters print
     * (`updated`, `would change` or `unchanged`).
     */
    public static function writeIfChanged(string $path, string $text, bool $dryRun): string
    {
        $changed = !is_file($path) || file_get_contents($path) !== $text;
        if ($changed && !$dryRun) {
            file_put_contents($path, $text);
        }

        return $changed ? ($dryRun ? 'would change' : 'updated') : 'unchanged';
    }

    /** Append markdown to `$GITHUB_STEP_SUMMARY` when CI provides one. */
    public static function appendStepSummary(string $markdown): void
    {
        $summary = getenv('GITHUB_STEP_SUMMARY');
        if (is_string($summary) && $summary !== '') {
            file_put_contents($summary, $markdown . "\n", FILE_APPEND);
        }
    }

    /** JS `Number.prototype.toFixed()` for display (`'%.Nf'`, `.` separator). */
    public static function fixed(float $value, int $digits): string
    {
        return number_format($value, $digits, '.', '');
    }
}
