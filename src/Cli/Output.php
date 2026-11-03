<?php

declare(strict_types=1);

namespace Trellis\Cli;

use Trellis\Support\Json;
use Trellis\Support\Untrusted;

/**
 * Port of src/cli/output.ts — shared CLI output + error scaffolding (SPEC
 * §12, §13.1).
 *
 * Every command resolves an output format (`human` | `json` | `md`) from the
 * global `--json` / `--md` flags, then hands three pre-rendered variants
 * ({@see Rendered}) to {@see self::emit()}, which writes the right one to
 * stdout. Failures route through {@see CliError} so the top-level handler in
 * {@see Main} renders them consistently (respecting the caller's format) and
 * exits with a stable code ({@see ExitCodes}). Commands hold no other I/O
 * logic — they parse args, call core, and shape these three strings.
 */
final class Output
{
    /** The output formats: human-readable terminal text (default), machine JSON, or a markdown report. */
    public const FORMATS = ['human', 'json', 'md'];

    /**
     * Resolve the output format from the (possibly global) `--json` / `--md`
     * flags; both at once is a usage error.
     *
     * @throws CliError
     */
    public static function resolveFormat(bool $json, bool $md): string
    {
        if ($json && $md) {
            throw new CliError('choose at most one of --json or --md', ExitCodes::ERROR);
        }
        if ($json) {
            return 'json';
        }

        return $md ? 'md' : 'human';
    }

    /** Render the variant matching `$format` to its serialized string (no trailing-newline guarantee). */
    public static function renderFor(string $format, Rendered $rendered): string
    {
        return match ($format) {
            'json' => $rendered->json(),
            'md' => $rendered->md(),
            default => $rendered->human(),
        };
    }

    /** Write the variant matching `$format` to stdout, with a single trailing newline. */
    public static function emit(Io $io, string $format, Rendered $rendered): void
    {
        $io->out(self::withNewline(self::renderFor($format, $rendered)));
    }

    /**
     * Resolve the file format for `--out <path>`: an explicit `--json` /
     * `--md` (`$override`) wins, else the extension decides (`.json` → JSON,
     * `.md` → markdown), else the human terminal text is written verbatim.
     */
    public static function formatForPath(string $path, string $override): string
    {
        if ($override === 'json' || $override === 'md') {
            return $override;
        }
        if (str_ends_with($path, '.json')) {
            return 'json';
        }

        return str_ends_with($path, '.md') ? 'md' : 'human';
    }

    /**
     * Write the `$format` variant to `$path` (one trailing newline); throws
     * {@see CliError} on an I/O failure, and when `$path` is a symbolic link
     * (trellis-php hardening: an audited checkout can commit the report's
     * file name as a link to any file the user can write, so the write never
     * follows one).
     *
     * @throws CliError
     */
    public static function writeReportFile(string $path, string $format, Rendered $rendered): void
    {
        self::assertNotLink($path);
        $text = self::withNewline(self::renderFor($format, $rendered));
        $reason = null;
        set_error_handler(static function (int $errno, string $message) use (&$reason): bool {
            $reason = $message;

            return true;
        });
        try {
            $written = is_dir($path) ? false : file_put_contents($path, $text);
        } finally {
            restore_error_handler();
        }
        if ($written === false) {
            $reason = $reason === null
                ? (is_dir($path) ? 'illegal operation on a directory' : 'write failed')
                : self::cleanReason($reason);

            throw new CliError("could not write report to {$path}: {$reason}", ExitCodes::ERROR);
        }
    }

    /**
     * Refuse an output target that is a symbolic link (dangling or not), so
     * the report never lands wherever a link committed to an audited checkout
     * points.
     *
     * @throws CliError
     */
    public static function assertNotLink(string $path): void
    {
        if (is_link($path)) {
            throw new CliError("could not write report to {$path}: it is a symbolic link, which trellis never writes through", ExitCodes::ERROR);
        }
    }

    /**
     * Render a {@see CliError} to stderr in the caller's format and return its
     * exit code. JSON callers get `{"error": {message, id?, file?}}`; everyone
     * else gets a `trellis: <message>` line.
     */
    public static function renderError(Io $io, CliError $error, string $format): int
    {
        if ($format === 'json') {
            $io->err(Json::pretty(['error' => ['message' => $error->getMessage(), ...$error->detail]]) . "\n");
        } else {
            $io->err('trellis: ' . Untrusted::visible($error->getMessage()) . "\n");
        }

        return $error->exitCode;
    }

    private static function withNewline(string $text): string
    {
        return str_ends_with($text, "\n") ? $text : "{$text}\n";
    }

    /** `file_put_contents(x): Failed to open stream: No such file or directory` → the cause. */
    private static function cleanReason(string $message): string
    {
        $cause = preg_replace('/^[a-z_]+\([^)]*\):\s*/', '', $message) ?? $message;

        return lcfirst($cause);
    }
}
