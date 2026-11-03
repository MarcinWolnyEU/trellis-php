<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use WeakMap;

/**
 * Which PHPStan configuration file a run loads (no upstream file). PHPStan without `-c` loads the first of `phpstan.neon`,
 * `phpstan.neon.dist` and `phpstan.dist.neon` that exists, and only that one; with `-c file` it loads `file`. Either file may
 * `includes:` others, which are loaded too. {@see self::loads()} follows the includes that name a file inside the repository,
 * bounded in depth, files and bytes; a `%parameter%` path, one that leaves the root, a file that cannot be read and anything past
 * the bounds are not followed, so they never show that a file is loaded.
 */
final class PhpstanIncludes
{
    /** PHPStan's own search order for a configuration. */
    public const DEFAULTS = ['phpstan.neon', 'phpstan.neon.dist', 'phpstan.dist.neon'];
    /** @var WeakMap<SafeguardContext, array<string, bool>>|null */
    private static ?WeakMap $memo = null;
    private const MAX_DEPTH = 4;
    private const MAX_FILES = 16;
    private const MAX_BYTES = 262144;

    /**
     * Whether a run loads `$target`: with `-c $named`, or (`null`) with no `-c`, by PHPStan's search order.
     */
    public static function loads(SafeguardContext $ctx, ?string $named, string $target): bool
    {
        // a CI command asks again for every candidate of every command: once per question and context is enough
        self::$memo ??= new WeakMap();
        $memo = self::$memo[$ctx] ?? [];
        $key = ($named ?? "\0") . "\0" . $target;
        if (!isset($memo[$key])) {
            $memo[$key] = self::reads($ctx, $named, $target);
            self::$memo[$ctx] = $memo;
        }

        return $memo[$key];
    }

    private static function reads(SafeguardContext $ctx, ?string $named, string $target): bool
    {
        $entry = $named;
        if ($entry === null) {
            foreach (self::DEFAULTS as $default) {
                if ($ctx->fileExists($default)) {
                    $entry = $default;
                    break;
                }
            }
        }
        if ($entry === null) {
            return false;
        }
        $budget = ['files' => 0, 'bytes' => 0];

        return $entry === $target || self::includes($ctx, $entry, $target, 1, $budget);
    }

    /**
     * @param array{files: int, bytes: int} $budget
     */
    private static function includes(SafeguardContext $ctx, string $file, string $target, int $depth, array &$budget): bool
    {
        if ($depth > self::MAX_DEPTH || $budget['files'] >= self::MAX_FILES || $ctx->escapes($file)) {
            return false;
        }
        $text = $ctx->readText($file);
        $budget['files']++;
        $budget['bytes'] += $text === null ? 0 : strlen($text);
        if ($text === null || $budget['bytes'] > self::MAX_BYTES) {
            return false;
        }
        foreach (self::included($text, $file) as $included) {
            if ($included === $target || self::includes($ctx, $included, $target, $depth + 1, $budget)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The repository paths the `includes:` list of a neon text names, relative to the directory of `$file`.
     *
     * @return list<string>
     */
    private static function included(string $text, string $file): array
    {
        $found = [];
        $inside = false;
        foreach (preg_split('~\r?\n~', $text) ?: [] as $line) {
            if (preg_match('~^includes\s*:\s*$~', $line) === 1) {
                $inside = true;
            } elseif ($inside && preg_match('~^\s+-\s+["\']?([^"\'\s#]+)["\']?\s*(?:#.*)?$~', $line, $m) === 1) {
                $path = self::resolve($file, $m[1]);
                if ($path !== null) {
                    $found[] = $path;
                }
            } elseif ($inside && preg_match('~^\S~', $line) === 1) {
                $inside = false;
            }
        }

        return $found;
    }

    /** The repository path of `$name` written in `$file`, or `null` when it has a parameter, is absolute or leaves the root. */
    public static function resolve(string $file, string $name): ?string
    {
        if (preg_match('~[%\\\\]|^/|^[A-Za-z]:~', $name) === 1) {
            return null;
        }
        $dir = dirname($file);
        $parts = [];
        foreach (explode('/', ($dir === '.' ? '' : $dir . '/') . $name) as $part) {
            if ($part === '..' && array_pop($parts) === null) {
                return null;
            }
            if ($part !== '..' && $part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }

        return $parts === [] ? null : implode('/', $parts);
    }
}
