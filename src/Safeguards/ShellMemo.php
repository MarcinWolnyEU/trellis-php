<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The memo of {@see ShellSegments::analyse()} (no upstream file): one entry per distinct command, holding only the
 * candidates a recognizer can use. An inspection resets it when it starts and never clears it again — its budgets
 * ({@see CiFiles}: at most 8,000 commands and 1 MiB of command text, composer scripts included) bound what it
 * holds, and the entries are the keys plus the distinct candidates of a command (at most
 * {@see ShellSegments::MAX_RETAINED}; a command with more is marked unread and has none) — so every pass over the
 * commands (the inspector makes about fourteen) is a lookup and no command is analysed twice. The size limit below
 * is only a safety net for a process that calls the recognizers directly for a very long time.
 */
final class ShellMemo
{
    /** The most bytes the memo may hold before the safety net clears it (never reached inside an inspection). */
    public const MAX_BYTES = 33_554_432;

    /** @var array<string, array{gating: list<string>, masked: list<string>}> */
    private static array $entries = [];
    private static int $bytes = 0;
    /** @var array<string, true> commands that have no candidates because they were too complex */
    private static array $unread = [];

    /** @return array{gating: list<string>, masked: list<string>}|null */
    public static function get(string $command): ?array
    {
        return self::$entries[$command] ?? null;
    }

    /**
     * @param array{gating: list<string>, masked: list<string>} $result
     * @return array{gating: list<string>, masked: list<string>}
     */
    public static function remember(string $command, array $result): array
    {
        $bytes = strlen($command) + 128 + array_sum(array_map('strlen', $result['gating'])) + array_sum(array_map('strlen', $result['masked']));
        if (self::$bytes + $bytes > self::MAX_BYTES) {
            self::reset();
        }
        self::$bytes += $bytes;

        return self::$entries[$command] = $result;
    }

    /** Record that `$command` was too complex to analyse (not merely free of tool words). */
    public static function markUnread(string $command): void
    {
        self::$unread[$command] = true;
    }

    public static function isUnread(string $command): bool
    {
        return isset(self::$unread[$command]);
    }

    /** Forget everything: an inspection starts from nothing. */
    public static function reset(): void
    {
        self::$unread = [];
        self::$entries = [];
        self::$bytes = 0;
    }
}
