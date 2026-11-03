<?php

declare(strict_types=1);

namespace Trellis\Tests\Safeguards\Support;

use Trellis\Safeguards\Shell;
use Trellis\Safeguards\ToolCatalog;

/**
 * What the recognizers say about a command: the kind of check {@see Shell::recognizeCheck()} reads in it, and whether the command
 * pattern of a tool of {@see ToolCatalog} matches it. No upstream peer.
 */
final class Recognition
{
    /**
     * What `Shell::recognizeCheck()` says about each command, keyed by command.
     *
     * @param list<string> $commands
     * @return array<string, string|null>
     */
    public static function kinds(array $commands): array
    {
        return array_combine($commands, array_map(Shell::recognizeCheck(...), $commands));
    }

    /** Whether catalog tool `$name` recognizes `$command`. */
    public static function byTool(string $name, string $command): bool
    {
        return Shell::anyCandidateMatches(self::pattern($name), $command);
    }

    /**
     * Which of `$commands` the catalog tool `$name` recognizes, keyed by command.
     *
     * @param list<string> $commands
     * @return array<string, bool>
     */
    public static function byToolEach(string $name, array $commands): array
    {
        $pattern = self::pattern($name);
        $matches = [];
        foreach ($commands as $command) {
            $matches[$command] = Shell::anyCandidateMatches($pattern, $command);
        }

        return $matches;
    }

    /** The command pattern of catalog tool `$name`, a tool that has one. */
    private static function pattern(string $name): string
    {
        return array_values(array_filter(ToolCatalog::tools(), static fn(array $tool): bool => $tool['tool'] === $name))[0]['command'];
    }
}
