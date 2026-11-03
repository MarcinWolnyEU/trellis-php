<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Port of src/safeguards/agent-hooks.ts (SPEC §5.5, trellis-a97d): agent
 * hook inspection.
 *
 * One supported agent hook surface: the `hooks` map of **Claude Code**
 * `.claude/settings.json` (declarative JSON). Event entries carry
 * `{ matcher, hooks: [{ type, command }] }`; the hook *commands* are shell
 * and are never executed or interpreted.
 *
 * Evidence rules:
 *
 * - no settings file, or a settings file without a `hooks` map → `absent`;
 * - unparseable settings JSON → `unknown` (the surface cannot be read);
 * - a hook command referencing a committed repo-local script (e.g.
 *   `bash scripts/hooks/check.sh`, `php scripts/hooks/check.php`) is
 *   verifiable → `structurally-wired` when every local reference resolves;
 * - a command referencing a **missing** local path → located broken-reference
 *   finding; the surface is at most `configured`;
 * - commands that are arbitrary shell with no recognizable local reference
 *   (including bare `vendor/bin/…` tool calls — installed, not committed)
 *   stay explicitly unverified — when that is all the map contains, the
 *   surface is `unknown`.
 *
 * Presence of agent *instructions* (AGENTS.md, CLAUDE.md, …) is never a
 * safeguard surface and grants no evidence of anything.
 */
final class AgentHooks
{
    /** The supported agent hook surface (Claude Code). */
    public const CLAUDE_SETTINGS = '.claude/settings.json';

    /**
     * Inspect the Claude Code agent hook surface.
     *
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    public static function inspectAgentHooks(SafeguardContext $ctx): array
    {
        $raw = $ctx->readLossyText(self::CLAUDE_SETTINGS); // Claude Code decodes the file like Node: a bad byte becomes U+FFFD
        if ($raw === null) {
            return Types::absentOrRefused($ctx, self::CLAUDE_SETTINGS, 'agent hook settings');
        }
        $parsed = ConfigText::parseJson($raw);
        if (!$parsed['ok'] || !$parsed['object']) {
            return Types::surface('unknown', self::CLAUDE_SETTINGS, [
                self::CLAUDE_SETTINGS . ' is not parseable JSON; hooks are unverified',
            ]);
        }
        /** @var array<string, mixed> $settings */
        $settings = $parsed['value'];
        $commands = self::collectHookCommands($settings, $raw);
        if ($commands === []) {
            return Types::absent();
        }
        ['verified' => $verified, 'unverified' => $unverified, 'locations' => $locations, 'findings' => $findings]
            = self::classifyCommands($ctx, $commands);
        $notes = [];
        array_unshift($locations, ['path' => self::CLAUDE_SETTINGS]);
        if ($unverified > 0) {
            $notes[] = "{$unverified} hook command(s) are arbitrary shell — explicitly unverified";
        }
        if ($verified === 0 && $findings === []) {
            $count = count($commands);

            return [
                'level' => 'unknown',
                'locations' => $locations,
                'notes' => [
                    "no hook command references a verifiable repo-local script ({$count} command(s))",
                    ...$notes,
                ],
                'findings' => $findings,
            ];
        }
        $wired = $findings === [];
        [$real, $notListed] = Wiring::splitFindings($findings);
        $brokenCount = count($real) + $notListed;

        return [
            'level' => $wired ? 'structurally-wired' : 'configured',
            'locations' => $locations,
            'notes' => [
                $wired
                    ? "{$verified} hook command(s) reference committed repo-local scripts"
                    : "{$verified} hook command(s) verified; {$brokenCount} broken reference(s)",
                ...$notes,
            ],
            'findings' => $findings,
        ];
    }

    /**
     * Collect `{event, command, line}` for every hook entry in a parsed settings map.
     *
     * @param array<string, mixed> $settings
     * @return list<array{event: string, command: string, line: int}>
     */
    private static function collectHookCommands(array $settings, string $raw): array
    {
        $hooks = $settings['hooks'] ?? null;
        if (!is_array($hooks) || ($hooks !== [] && array_is_list($hooks))) {
            return [];
        }
        $commands = [];
        foreach ($hooks as $event => $entries) {
            if (is_array($entries) && array_is_list($entries)) {
                array_push($commands, ...self::commandsFromEvent((string) $event, $entries));
            }
        }

        return self::withLines($commands, $raw);
    }

    /**
     * Commands of one event entry list (`[{ matcher, hooks: [{ command }] }]`).
     *
     * @param list<mixed> $entries
     * @return list<array{event: string, command: string}>
     */
    private static function commandsFromEvent(string $event, array $entries): array
    {
        $commands = [];
        foreach ($entries as $entry) {
            $inner = is_array($entry) ? ($entry['hooks'] ?? null) : null;
            foreach (is_array($inner) && array_is_list($inner) ? $inner : [] as $hook) {
                $command = self::hookCommand($hook);
                if ($command !== null) {
                    $commands[] = ['event' => $event, 'command' => $command];
                }
            }
        }

        return $commands;
    }

    /** The command of one hook entry (`{ command }`), or `null` when it has none. */
    private static function hookCommand(mixed $hook): ?string
    {
        $command = is_array($hook) ? ($hook['command'] ?? null) : null;

        return is_string($command) && $command !== '' ? $command : null;
    }

    /** The most bytes of the settings file the line lookups may scan in all (a file of 46,000 hooks must not cost a scan per hook). */
    private const LOCATE_BYTES = 67_108_864;

    /**
     * The commands with the 1-based line of the first occurrence of each in `$raw`; a command that is not found, holds a
     * newline, or comes after the scan budget is spent is at line 1. Each distinct command is searched once, and the line
     * of a position comes from one table of the line starts, so the lookups stay linear.
     *
     * @param list<array{event: string, command: string}> $commands
     * @return list<array{event: string, command: string, line: int}>
     */
    private static function withLines(array $commands, string $raw): array
    {
        $starts = [0];
        for ($at = strpos($raw, "\n"); $at !== false; $at = strpos($raw, "\n", $at + 1)) {
            $starts[] = $at + 1;
        }
        $budget = self::LOCATE_BYTES;
        $lines = [];
        $located = [];
        foreach ($commands as $hook) {
            $needle = $hook['command'];
            if (!isset($lines[$needle])) {
                $line = 1;
                if ($budget > 0 && !str_contains($needle, "\n")) {
                    $pos = strpos($raw, $needle);
                    $budget -= $pos === false ? strlen($raw) : $pos + strlen($needle);
                    $line = $pos === false ? 1 : self::lineOf($starts, $pos);
                }
                $lines[$needle] = $line;
            }
            $located[] = ['event' => $hook['event'], 'command' => $needle, 'line' => $lines[$needle]];
        }

        return $located;
    }

    /**
     * The 1-based line that holds byte `$pos`, by binary search in the sorted line starts.
     *
     * @param list<int> $starts
     */
    private static function lineOf(array $starts, int $pos): int
    {
        $low = 0;
        $high = count($starts) - 1;
        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);
            if ($starts[$mid] <= $pos) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }

        return $low + 1;
    }
    /**
     * Per-command verification: count verified/unverified hooks, collect locations + findings.
     *
     * @param list<array{event: string, command: string, line: int}> $commands
     * @return array{verified: int, unverified: int, locations: list<array<string, mixed>>, findings: list<array<string, mixed>>}
     */
    private static function classifyCommands(SafeguardContext $ctx, array $commands): array
    {
        $locations = [];
        $findings = [];
        $more = 0;
        $verified = 0;
        $unverified = 0;
        foreach ($commands as $hook) {
            $localPaths = Shell::extractLocalPaths($hook['command'], $ctx->installedDirs);
            // A script that is a symlink to a place outside the repository is not committed content: unverified.
            if ($localPaths === [] || array_filter($localPaths, static fn(string $rel): bool => $ctx->escapes($rel)) !== []) {
                $unverified++;
                continue;
            }
            $broken = Wiring::brokenPathFindings(
                $ctx,
                ['path' => self::CLAUDE_SETTINGS, 'line' => $hook['line']],
                $hook['command'],
                "{$hook['event']} hook",
                $localPaths,
            );
            $room = max(0, Bounded::MAX_FINDINGS - count($findings));
            array_push($findings, ...array_slice($broken, 0, $room));
            $more += max(0, count($broken) - $room);
            if ($broken === []) {
                $verified++;
                foreach ($localPaths as $rel) {
                    $locations[] = ['path' => $rel];
                }
            }
        }

        if ($more > 0) {
            $findings[] = Wiring::moreFindings(self::CLAUDE_SETTINGS, $more);
        }

        return ['verified' => $verified, 'unverified' => $unverified, 'locations' => $locations, 'findings' => $findings];
    }
}
