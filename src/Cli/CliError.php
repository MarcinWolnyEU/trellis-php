<?php

declare(strict_types=1);

namespace Trellis\Cli;

use RuntimeException;
use Throwable;

/**
 * Port of `CliError` from src/cli/output.ts — a handled CLI failure carrying
 * the exit code to use and an optional `{id?, file?}` detail. The top-level
 * handler ({@see Main::run()}) renders it on stderr in the caller's format
 * ({@see Output::renderError()}); the command never produced output.
 */
final class CliError extends RuntimeException
{
    /**
     * @param array{id?: string, file?: string} $detail
     */
    public function __construct(
        string $message,
        public readonly int $exitCode = ExitCodes::ERROR,
        public readonly array $detail = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $exitCode, $previous);
    }
}
