<?php

declare(strict_types=1);

namespace Trellis\Tests\Cli\Support;

use Closure;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Trellis\Cli\Io;
use Trellis\Cli\Main;
use Trellis\Tests\Support\TempDir;

/**
 * CLI test harness — the peer of upstream's per-suite `runCli()` helpers.
 *
 * - {@see self::run()} runs `Trellis\Cli\Main::run()` **in-process** over
 *   buffered streams (the same entry `bin/trellis` calls), with temporary
 *   environment variables and working directory restored afterwards. Most
 *   ported suites use it: it exercises the identical command code without a
 *   PHP start-up per case.
 * - {@see self::spawn()} runs `php bin/trellis …` as a **real process**
 *   (`proc_open` with an argument vector — no shell, so it behaves the same on
 *   Windows and Linux), for the cases upstream proves at process level: exit
 *   statuses, stream separation, `--version`, the guide's no-write guarantee
 *   and the large-report pipe drain.
 *
 * Both return `{code, stdout, stderr}`.
 */
final class Cli
{
    /** The repository's CLI entrypoint. */
    public static function bin(): string
    {
        return dirname(__DIR__, 3) . '/bin/trellis';
    }

    /**
     * Run the CLI in-process.
     *
     * @param list<string> $args
     * @param array<string, string|null> $env variables to set (`null` unsets) for the run
     * @return array{code: int, stdout: string, stderr: string}
     */
    public static function run(array $args, array $env = [], ?string $cwd = null, bool $stderrIsTty = false): array
    {
        $io = Io::buffered($stderrIsTty);
        $restoreEnv = self::withEnv($env);
        $previousCwd = getcwd();
        if ($cwd !== null) {
            chdir($cwd);
        }
        try {
            $code = Main::run(['trellis', ...$args], $io);
        } finally {
            if ($cwd !== null && $previousCwd !== false) {
                chdir($previousCwd);
            }
            $restoreEnv();
        }
        \assert($io->stdout instanceof BufferedOutput && $io->stderr instanceof BufferedOutput);

        return ['code' => $code, 'stdout' => $io->stdout->fetch(), 'stderr' => $io->stderr->fetch()];
    }

    /**
     * Run `php bin/trellis …` as a child process. stdout and stderr are
     * captured through temp files (no pipe deadlock on large reports).
     *
     * @param list<string> $args
     * @param array<string, string|null> $env overrides of the inherited environment (`null` removes)
     * @param list<string> $phpOptions extra `php` options (e.g. `-d`, `memory_limit=…`)
     * @return array{code: int, stdout: string, stderr: string}
     */
    public static function spawn(array $args, array $env = [], ?string $cwd = null, array $phpOptions = []): array
    {
        $capture = TempDir::create('trellis-cli-capture-');
        try {
            $process = proc_open(
                [PHP_BINARY, ...$phpOptions, self::bin(), ...$args],
                [
                    0 => ['file', self::nullDevice(), 'r'],
                    1 => ['file', "{$capture}/stdout", 'w'],
                    2 => ['file', "{$capture}/stderr", 'w'],
                ],
                $pipes,
                $cwd,
                self::childEnv($env),
            );
            if (!\is_resource($process)) {
                throw new RuntimeException('could not spawn the trellis CLI');
            }
            $code = proc_close($process);

            return [
                'code' => $code,
                'stdout' => (string) file_get_contents("{$capture}/stdout"),
                'stderr' => (string) file_get_contents("{$capture}/stderr"),
            ];
        } finally {
            TempDir::remove($capture);
        }
    }

    /**
     * The child environment: the inherited one with `$overrides` applied.
     *
     * @param array<string, string|null> $overrides
     * @return array<string, string>
     */
    public static function childEnv(array $overrides): array
    {
        $env = getenv();
        foreach ($overrides as $name => $value) {
            foreach (array_keys($env) as $existing) {
                // Windows environment names are case-insensitive.
                if (strcasecmp($existing, $name) === 0) {
                    unset($env[$existing]);
                }
            }
            if ($value !== null) {
                $env[$name] = $value;
            }
        }

        return $env;
    }

    /** `/dev/null` or `NUL`. */
    public static function nullDevice(): string
    {
        return \DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    }

    /**
     * Apply environment variables for an in-process run; returns the restorer.
     *
     * @param array<string, string|null> $env
     * @return Closure(): void
     */
    public static function withEnv(array $env): Closure
    {
        $previous = [];
        foreach ($env as $name => $value) {
            $previous[$name] = getenv($name);
            putenv($value === null ? $name : "{$name}={$value}");
        }

        return static function () use ($previous): void {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        };
    }
}
