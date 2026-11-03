<?php

declare(strict_types=1);

namespace Trellis\Cli;

use Closure;

/**
 * PHP process tuning for the CLI entry point (no upstream peer — Bun needs
 * none). Process state belongs to the entry point, never to the core: the
 * SDK leaves the caller's settings alone.
 *
 * - **Memory.** The duplication engine's suffix structures need headroom on
 *   large workspaces (docs/parity/duplication.md): `bin/trellis` raises
 *   `memory_limit` to {@see self::MEMORY_LIMIT} unless the current limit is
 *   already higher or unlimited (`-1`). `TRELLIS_MEMORY_LIMIT` overrides the
 *   value verbatim (e.g. `512M`, `4G`, `-1`).
 * - **Cycle collector.** The audit allocates millions of short-lived arrays
 *   with no reference cycles; PHP's cycle collector rescans them repeatedly
 *   (token collection measured 8.5× faster with it off). The audit and fleet
 *   commands run their core call inside {@see self::withoutGc()}, which
 *   restores the previous state and collects once afterwards.
 */
final class Runtime
{
    /** The raised default memory limit. */
    public const MEMORY_LIMIT = '2G';

    /** The env override for the memory limit. */
    public const MEMORY_ENV = 'TRELLIS_MEMORY_LIMIT';

    /**
     * Raise `memory_limit` for the CLI (see the class docblock) and return the
     * limit in effect afterwards. An override that is not an ini quantity
     * (`-1`, or digits with an optional K/M/G suffix) is ignored with a stderr
     * warning, falling back to the default rule.
     *
     * @param (Closure(string): void)|null $warn the warning sink (default: the process stderr)
     */
    public static function raiseMemoryLimit(?string $override = null, ?Closure $warn = null): string
    {
        $override = $override === null ? null : trim($override);
        if ($override !== null && $override !== '') {
            if (preg_match('/^(-1|\d+[KMG]?)$/i', $override) === 1) {
                @ini_set('memory_limit', $override);

                return ini_get('memory_limit');
            }
            $warn ??= static function (string $line): void {
                fwrite(Io::processStream('stderr'), $line);
            };
            $warn('trellis: ignoring invalid ' . self::MEMORY_ENV . " \"{$override}\" (expected -1 or e.g. 512M, 2G)\n");
        }
        $current = ini_get('memory_limit');
        $bytes = self::bytes($current);
        if ($bytes === -1 || $bytes >= self::bytes(self::MEMORY_LIMIT)) {
            return $current;
        }
        @ini_set('memory_limit', self::MEMORY_LIMIT);

        return ini_get('memory_limit');
    }

    /** Memory held back so the out-of-memory handler can still format its message. */
    private static ?string $reserve = null;

    /**
     * Turn PHP's uncatchable out-of-memory fatal error into an operational
     * failure: an actionable `Error:`/`Hint:` pair on stderr and exit code 1
     * (SPEC §9: operational errors exit 1, never PHP's 255).
     */
    public static function installMemoryExhaustionHandler(): void
    {
        self::$reserve = str_repeat("\0", 256 * 1024);
        register_shutdown_function(static function (): void {
            if (self::$reserve === null) {
                return; // already handled by an earlier registration
            }
            self::$reserve = null;
            $error = error_get_last();
            if ($error === null || $error['type'] !== E_ERROR
                || !str_starts_with($error['message'], 'Allowed memory size')) {
                return;
            }
            fwrite(Io::processStream('stderr'), self::memoryExhaustionMessage(ini_get('memory_limit')));
            exit(ExitCodes::ERROR);
        });
    }

    /** The stderr text for an exhausted memory limit. */
    public static function memoryExhaustionMessage(string $limit): string
    {
        return "Error: trellis ran out of memory (memory_limit {$limit}).\n"
            . 'Hint: exclude generated or cached PHP (tool caches, compiled containers) via '
            . "source.exclude in trellis.yaml, or raise the limit with " . self::MEMORY_ENV . "=4G (or -1).\n";
    }

    /** An ini quantity in bytes (`-1` = unlimited). */
    public static function bytes(string $quantity): int
    {
        $quantity = trim($quantity);
        if ($quantity === '' || $quantity === '-1') {
            return -1;
        }

        return @ini_parse_quantity($quantity);
    }

    /**
     * Run `$work` with the cycle collector disabled, restoring the previous
     * state (and collecting once) afterwards.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public static function withoutGc(Closure $work): mixed
    {
        $enabled = gc_enabled();
        gc_disable();
        try {
            return $work();
        } finally {
            if ($enabled) {
                gc_enable();
                gc_collect_cycles();
            }
        }
    }
}
