<?php

declare(strict_types=1);

namespace Trellis\Cli;

use Closure;

/**
 * Port of src/cli/progress.ts — CLI progress rendering, the surface half of
 * the deterministic audit core's progress contract (SPEC §12, trellis-9a88).
 * The core (`Trellis\Audit\Audit::auditWorkspace()`) emits structured,
 * bounded events (`Trellis\Audit\Progress`); this class turns them into human
 * progress on **stderr**, keeping stdout reserved for the machine-clean
 * report. Rendering is a CLI concern only — core never logs — so the
 * api>cli>sdk seam stays intact.
 *
 * Defaults are TTY-aware. An interactive run renders a **single status line
 * that rewrites in place** (`\r`) — one line tracking the current phase plus
 * its progress (analyzer i/total during the measure phase);
 * {@see ProgressReporter::finish()} clears it before the report prints. A
 * piped run (CI) stays silent unless `--verbose`, which switches to a durable
 * line-per-event log (no in-place rewrite) that also surfaces per-analyzer
 * detail. `--quiet` always suppresses.
 */
final class Progress
{
    /** Spinner frames cycled on each event to signal liveliness during long waits. */
    public const SPINNER = ['⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏'];

    /** Clear from the cursor to the end of the line so a shorter status fully overwrites a longer one. */
    public const CLEAR_EOL = "\x1b[K";

    /**
     * Build the CLI progress handle, or `null` when progress should stay
     * silent (`quiet`, or a non-TTY run without `verbose`), so the caller can
     * omit `onProgress` entirely.
     *
     * A non-verbose TTY gets the in-place single-line reporter; `verbose` gets
     * the durable line-per-event log (with a no-op `finish`) on any stream.
     *
     * @param array{quiet?: bool, verbose?: bool, isTTY?: bool, write?: Closure(string): void} $opts
     *        `write` is the line sink (default: the process stderr), injected in tests
     */
    public static function createProgressReporter(array $opts): ?ProgressReporter
    {
        if (($opts['quiet'] ?? false) === true) {
            return null;
        }
        $verbose = ($opts['verbose'] ?? false) === true;
        if (!$verbose && ($opts['isTTY'] ?? false) !== true) {
            return null;
        }
        $write = $opts['write'] ?? static function (string $line): void {
            fwrite(Io::processStream('stderr'), $line);
        };
        if ($verbose) {
            return new ProgressReporter(
                static function (array $event) use ($write): void {
                    self::render($event, $write);
                },
                static function (): void {},
            );
        }

        return self::singleLineReporter($write);
    }

    /** Human label for a pipeline phase. */
    public static function phaseLabel(string $phase): string
    {
        return match ($phase) {
            'configure' => 'loading configuration',
            'discover' => 'discovering sources',
            'parse' => 'parsing',
            'measure' => 'measuring',
            'safeguards' => 'inspecting safeguards',
            'score' => 'scoring',
            'assemble' => 'assembling report',
            default => $phase,
        };
    }

    /**
     * Render one audit event to a durable progress line (the verbose log).
     *
     * @param array<string, mixed> $event
     * @param Closure(string): void $write
     */
    private static function render(array $event, Closure $write): void
    {
        switch ($event['type']) {
            case 'phase':
                $write('trellis: ' . self::phaseLabel($event['phase']) . "…\n");

                return;
            case 'source-discovered':
                $write("trellis: discovered {$event['files']} file(s) in {$event['packages']} package(s)\n");

                return;
            case 'syntax-built':
                $write("trellis: parsed {$event['files']} file(s) · {$event['functions']} function(s)\n");

                return;
            case 'analyzer':
                $write('trellis:   [' . ($event['index'] + 1) . "/{$event['total']}] {$event['id']}\n");

                return;
            case 'measured':
                $write("trellis: measured {$event['metrics']} metric(s) · {$event['findings']} finding(s)\n");

                return;
            case 'safeguards-inspected':
                $write("trellis: inspected {$event['results']} safeguard(s)\n");

                return;
            case 'scored':
                $write("trellis: sloppiness index {$event['index']}/100\n");

                return;
        }
    }

    /**
     * The interactive single-line reporter: every event rewrites one stderr
     * line in place (`\r`), so the run shows live activity without scrolling.
     *
     * @param Closure(string): void $write
     */
    private static function singleLineReporter(Closure $write): ProgressReporter
    {
        $state = new ProgressState();

        return new ProgressReporter(
            static function (array $event) use ($state, $write): void {
                $state->frame++;
                if ($event['type'] === 'phase') {
                    $state->phase = $event['phase'];
                } elseif ($event['type'] === 'analyzer') {
                    $state->analyzer = ['index' => $event['index'], 'total' => $event['total']];
                }
                $state->dirty = true;
                $text = $state->phase === 'measure' && $state->analyzer !== null
                    ? 'measuring (' . ($state->analyzer['index'] + 1) . "/{$state->analyzer['total']})"
                    : self::phaseLabel($state->phase);
                $spin = self::SPINNER[$state->frame % \count(self::SPINNER)];
                $write("\rtrellis: {$spin} {$text}…" . self::CLEAR_EOL);
            },
            static function () use ($state, $write): void {
                if ($state->dirty) {
                    $write("\r" . self::CLEAR_EOL);
                }
            },
        );
    }
}
