<?php

declare(strict_types=1);

namespace Trellis\Cli;

use Symfony\Component\Console\Exception\ExceptionInterface as ConsoleException;
use Symfony\Component\Console\Input\ArgvInput;
use Throwable;
use Trellis\Support\Untrusted;

/**
 * Port of src/cli/main.ts — the thin CLI entrypoint (SPEC §13.1). This
 * surface parses args and shapes output only — all behaviour lives in the
 * domain core under `src/`. The command set is the full SPEC §12 surface,
 * each registered from its own class. Global `--json` / `--md` flags select
 * machine/report output (human terminal output is the default), and every
 * handled failure routes through {@see CliError} for consistent rendering and
 * a stable exit code ({@see ExitCodes}).
 *
 * Handling (upstream's `run()`):
 *
 * - {@see FailOnExit} — a tripped policy: the report is already on stdout,
 *   so only the reasons go to stderr (`trellis: <reason>`), exit `2`;
 * - {@see CliError} — rendered in the caller's format
 *   ({@see Output::renderError()}: a JSON `{"error": …}` envelope for
 *   `--json`, else `trellis: <message>`), its exit code (`1`);
 * - a symfony/console usage error (unknown option or command, missing
 *   argument — commander's `CommanderError`) — `trellis: <message>`, exit `1`;
 * - a core operational error escaping a command
 *   ({@see ExitCodes::OPERATIONAL_ERRORS}) — rendered like a `CliError`,
 *   exit `1`;
 * - anything else is an internal error: rendered as `trellis: internal error
 *   (<class>): <message>`, exit `1` (upstream rethrows and Bun exits `1`).
 */
final class Main
{
    /**
     * Build the program with every SPEC §12 command registered.
     */
    public static function buildProgram(Io $io): TrellisApplication
    {
        $program = new TrellisApplication();
        $program->addCommands([
            new AuditCommand($io),
            new BrandCommand($io),
            new CompareCommand($io),
            new DriftCommand($io),
            new FleetCommand($io),
            new GuideCommand($io),
            new ReportCommand($io),
            new StandardsCommand($io),
        ]);

        return $program;
    }

    /**
     * Parse `$argv` (element 0 is the program name) and run; translate
     * handled failures into a stable exit code.
     *
     * @param list<string> $argv
     */
    public static function run(array $argv, ?Io $io = null): int
    {
        $io ??= Io::standard();
        $program = self::buildProgram($io);
        try {
            return $program->run(new ArgvInput($argv), $io->stdout);
        } catch (FailOnExit $error) {
            foreach ($error->reasons as $reason) {
                $io->err('trellis: ' . Untrusted::visible($reason) . "\n");
            }

            return $error->exitCode;
        } catch (CliError $error) {
            return Output::renderError($io, $error, self::formatFromArgv($argv));
        } catch (ConsoleException $error) {
            $io->err('trellis: ' . Untrusted::visible($error->getMessage()) . "\n");

            return ExitCodes::ERROR;
        } catch (Throwable $error) {
            $message = ExitCodes::isOperational($error)
                ? $error->getMessage()
                : 'internal error (' . $error::class . '): ' . $error->getMessage();

            return Output::renderError($io, new CliError($message, ExitCodes::ERROR, [], $error), self::formatFromArgv($argv));
        }
    }

    /**
     * Best-effort output format from raw argv, used only to render a thrown
     * {@see CliError} in the caller's chosen format.
     *
     * @param list<string> $argv
     */
    private static function formatFromArgv(array $argv): string
    {
        try {
            return Output::resolveFormat(\in_array('--json', $argv, true), \in_array('--md', $argv, true));
        } catch (CliError) {
            return 'human';
        }
    }
}
