<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Why a CI file is not read, and which of the reasons is a limit (no upstream file; round 19). A file refused because it is over a limit
 * may hold the check an `absent` id looks for, so the level is `unknown` ({@see Wiring::unreadByLimit()}). Round 18 told the limits apart
 * by a pattern over the message, and the message of the YAML budget was not in it. The producers now build every limit message from the
 * constants and functions here, and {@see self::isLimit()} reads those and nothing else: a new limit has to be added here to be built at all.
 */
final class CiIssue
{
    /** A limit hit while a file's tree or commands were walked ({@see CiLimitError}), or a Jenkinsfile read. */
    public const TOO_LARGE = 'too large to read: ';
    /** The CI files of the repository spent the budget of commands. */
    public const COMMAND_BUDGET = 'not read: the commands of the CI files and composer scripts of this repository exceed the budget of ';
    /** The CI files of the repository spent the byte budget. */
    public const BYTE_BUDGET = 'not read: the CI files of this repository exceed the ';
    /** A command of a file is over the caps of one command ({@see Shell::unreadable()}). */
    public const COMMAND_PREFIX = 'a command ';

    /** The message of a file over the size limit. */
    public static function overSize(int $limit): string
    {
        return 'exceeds the ' . $limit . '-byte limit; not read';
    }

    /** Whether the reason a CI file was refused is a limit (a size, a budget, a walk, a command over the caps, or the YAML budget). */
    public static function isLimit(string $issue): bool
    {
        return str_starts_with($issue, self::TOO_LARGE)
            || str_starts_with($issue, self::COMMAND_BUDGET)
            || str_starts_with($issue, self::BYTE_BUDGET)
            || str_starts_with($issue, 'exceeds the ')
            || str_contains($issue, YamlCost::TOO_COMPLEX)
            || (str_starts_with($issue, self::COMMAND_PREFIX) && str_ends_with($issue, '; not read'));
    }
}
