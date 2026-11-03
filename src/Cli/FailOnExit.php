<?php

declare(strict_types=1);

namespace Trellis\Cli;

use RuntimeException;

/**
 * Port of `FailOnExit` from src/cli/output.ts — signals a clean run whose
 * policy tripped (SPEC §12). Thrown by a command *after* it has already
 * emitted its report to stdout, so the top-level handler must not re-render
 * it: it only writes the reasons to stderr and exits with {@see self::$exitCode}.
 * Distinct from {@see CliError} (the command could not run and never
 * produced output).
 */
final class FailOnExit extends RuntimeException
{
    /**
     * @param list<string> $reasons
     */
    public function __construct(public readonly array $reasons, public readonly int $exitCode = ExitCodes::FAIL)
    {
        parent::__construct(implode('; ', $reasons), $exitCode);
    }
}
