<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The composer scripts of the manifest that are not read (no upstream file: upstream's `scripts` of a `package.json` holds strings
 * only, and skips what it does not understand; see docs/parity/safeguards.md, "Round 17"). A script that cannot be read keeps its
 * name and line, with no commands and the reason in `unreadable`, so nothing in it is matched or followed; {@see Scripts} makes
 * the check kinds that nothing else wires `unknown` for it, where a skipped script made them `absent`.
 *
 * @phpstan-type Entry array{name: string, body: string, line: int, commands: list<string>, unreadable?: string}
 */
final class ScriptEntries
{
    /** Why a script's value is not read, for a script that is not a string or a list of strings. */
    public const NOT_TEXT = 'its value is not a string or a list of strings';

    /** The script key Symfony Flex keeps its recipe commands under, as an object (`"cache:clear": "symfony-cmd"`). */
    private const FLEX_AUTO_SCRIPTS = 'auto-scripts';

    /**
     * The entry as it is read: its commands charged to the budget and checked for size. A script that cannot be read is an unread
     * entry and the rest of the manifest is read as before. Charged per script, all or nothing: a script the budget refuses costs
     * nothing, and one that is over the caps was charged before it was found to be.
     *
     * @param array{name: string, body: string, line: int, commands: list<string>} $entry
     * @return Entry
     */
    public static function readable(array $entry, ?CiFiles $files): array
    {
        $reason = self::unreadableReason($entry['commands'], $files);

        return $reason === null ? $entry : self::unreadable($entry['name'], $entry['line'], $reason);
    }

    /**
     * The entry of a script whose value is not a string or a list of strings.
     *
     * @return Entry
     */
    public static function notTextEntry(string $name, int $line): array
    {
        return self::unreadable($name, $line, self::NOT_TEXT);
    }

    /**
     * The entry of a script whose value is not a string: unread, except for Symfony Flex's `auto-scripts` object (`"command":
     * "symfony-cmd"`), which is data for Flex and never a check: it is not an entry, as before round 17, so a Symfony project does
     * not read `unknown` for it.
     *
     * @return Entry|null
     */
    public static function notText(string $name, string $value, int $index): ?array
    {
        return $name === self::FLEX_AUTO_SCRIPTS && str_starts_with(ltrim($value), '{') ? null : self::notTextEntry($name, $index + 1);
    }

    /**
     * A repeated key is read as its last value (`json_decode`, so composer): an earlier entry of the name of a script that is not
     * read is dropped, so a good first value can not stand for a script whose real, last value is not read.
     *
     * @param list<Entry> $entries
     * @return list<Entry>
     */
    public static function lastKeyWins(array $entries): array
    {
        $lastUnread = [];
        foreach ($entries as $index => $entry) {
            if (isset($entry['unreadable'])) {
                $lastUnread[$entry['name']] = $index;
            }
        }

        return array_values(array_filter(
            $entries,
            static fn(array $entry, int $index): bool => ($lastUnread[$entry['name']] ?? $index) <= $index,
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    /**
     * Why these commands are not read (the budget is spent, or one is over the caps), or `null`; charges them when they are read.
     *
     * @param list<string> $commands
     */
    private static function unreadableReason(array $commands, ?CiFiles $files): ?string
    {
        $refusal = $files?->chargeCommands(array_map(static fn(string $command): array => ['text' => $command], $commands));
        if ($refusal !== null) {
            return $refusal;
        }
        foreach ($commands as $command) {
            $reason = Shell::unreadable($command);
            if ($reason !== null) {
                return "a command {$reason}; not read";
            }
        }

        return null;
    }

    /**
     * A script that is not read: its name and line, no commands, the reason. The name is the raw key text and is only ever shown
     * cut ({@see Scripts}); it can not match a reference, because it has no commands to be reached through.
     *
     * @return Entry
     */
    private static function unreadable(string $name, int $line, string $reason): array
    {
        return ['name' => $name, 'body' => '', 'line' => $line, 'commands' => [], 'unreadable' => $reason];
    }
}
