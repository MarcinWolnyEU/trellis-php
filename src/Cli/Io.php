<?php

declare(strict_types=1);

namespace Trellis\Cli;

use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use Trellis\Support\Untrusted;

/**
 * The CLI's two output streams (no upstream file: upstream writes to
 * `process.stdout` / `process.stderr` directly). stdout carries only the
 * report — machine-clean for `--json`; progress, notices, policy reasons and
 * errors go to stderr (SPEC §12). Every report write is raw
 * (`OUTPUT_RAW`): report text is never interpreted as console markup, and
 * every write but the progress line's passes a control-character guard.
 *
 * `$stderrIsTty` gates the interactive progress line (upstream
 * `process.stderr.isTTY`). {@see self::buffered()} gives tests an in-memory
 * pair.
 */
final readonly class Io
{
    public function __construct(
        public OutputInterface $stdout,
        public OutputInterface $stderr,
        public bool $stderrIsTty = false,
    ) {}

    /** The process streams (`STDOUT` / `STDERR`), undecorated. */
    public static function standard(): self
    {
        $stdout = self::processStream('stdout');
        $stderr = self::processStream('stderr');

        return new self(
            new StreamOutput($stdout, OutputInterface::VERBOSITY_NORMAL, false),
            new StreamOutput($stderr, OutputInterface::VERBOSITY_NORMAL, false),
            stream_isatty($stderr),
        );
    }

    /**
     * The process stream `stdout` / `stderr` (the CLI SAPI's `STDOUT` /
     * `STDERR` constants, else a fresh `php://` handle).
     *
     * @param 'stdout'|'stderr' $name
     * @return resource
     */
    public static function processStream(string $name)
    {
        $constant = strtoupper($name);
        if (\defined($constant)) {
            $stream = \constant($constant);
            if (\is_resource($stream)) {
                return $stream;
            }
        }
        $stream = fopen("php://{$name}", 'w');
        if ($stream === false) {
            throw new RuntimeException("cannot open php://{$name}");
        }

        return $stream;
    }

    /** An in-memory pair for in-process tests ({@see BufferedOutput::fetch()}). */
    public static function buffered(bool $stderrIsTty = false): self
    {
        return new self(
            new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, false),
            new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, false),
            $stderrIsTty,
        );
    }

    /**
     * Write `$text` to stdout through {@see Untrusted::guardStream()}: no raw control character but LF and TAB, no line
     * that starts a GitHub Actions workflow command (a JSON document is unchanged in value).
     */
    public function out(string $text): void
    {
        $this->stdout->write(Untrusted::guardStream($text), false, OutputInterface::OUTPUT_RAW);
    }

    /** Write `$text` to stderr through {@see Untrusted::guardStream()}. */
    public function err(string $text): void
    {
        $this->stderr->write(Untrusted::guardStream($text), false, OutputInterface::OUTPUT_RAW);
    }

    /**
     * Write trellis's own terminal control text verbatim to stderr: only the interactive progress line, which
     * rewrites itself with CR and an erase-to-end-of-line escape and carries no text from the audited workspace.
     */
    public function errControl(string $text): void
    {
        $this->stderr->write($text, false, OutputInterface::OUTPUT_RAW);
    }
}
