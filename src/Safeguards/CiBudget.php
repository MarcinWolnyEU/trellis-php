<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;

/**
 * The work a CI walker may spend on one file (no upstream file): a count of
 * visited nodes, of collected commands and of command bytes. YAML aliases let a
 * small file describe an exponentially large tree, and one parsed string can
 * appear thousands of times in it; walking or lexing it would never finish, so
 * every step is charged **before** it is taken, and every alias visit is
 * charged again. A file over budget gets an issue ({@see CiLimitError})
 * instead of being read.
 *
 * The bytes are also charged to the inspection ({@see CiFiles::chargeVisited()})
 * when it is given, so many files near their own limit cannot add up.
 */
final class CiBudget
{
    public const MAX_NODES = 200_000;
    public const MAX_COMMANDS = 20_000;
    /** The most bytes of command text one file may make a walker or the logical-command pass look at, a repeated string counted each time. */
    public const MAX_BYTES = 2_097_152;
    /** The most `uses:` values and externals one file may list (the real corpus peaks at 681 for a whole repository). */
    public const MAX_USES = 10_000;

    private int $nodes = 0;
    private int $commands = 0;
    private int $bytes = 0;
    private int $uses = 0;
    /** @var array<array-key, array<int, array<string, array{0: list<string>, 1: list<array{text: string, first: int, hint: string}>, 2: array{0: int, 1: int, 2: int}}>>> the values read once ({@see self::once()}) */
    private array $read = [];

    public function __construct(private readonly ?CiFiles $files = null) {}

    /** Charge `$count` visited nodes. */
    public function node(int $count = 1): void
    {
        $this->nodes += $count;
        if ($this->nodes > self::MAX_NODES) {
            throw new CiLimitError('the file describes more than ' . self::MAX_NODES . ' nodes');
        }
    }

    /** Charge one collected command. */
    public function command(): void
    {
        $this->commands++;
        if ($this->commands > self::MAX_COMMANDS) {
            throw new CiLimitError('the file describes more than ' . self::MAX_COMMANDS . ' commands');
        }
    }

    /** Charge one `uses:` value or external. */
    public function use(): void
    {
        $this->uses++;
        if ($this->uses > self::MAX_USES) {
            throw new CiLimitError('the file lists more than ' . self::MAX_USES . ' uses and externals');
        }
        $this->files?->chargeUse();
    }

    /** Charge `$count` bytes of text about to be copied, scanned or lexed. */
    public function bytes(int $count): void
    {
        $this->bytes += $count;
        if ($this->bytes > self::MAX_BYTES) {
            throw new CiLimitError('the file describes more than ' . self::MAX_BYTES . ' bytes of commands');
        }
        $this->files?->chargeVisited($count);
    }

    /**
     * The logical commands of a value ({@see CiCommands::logical()}, `$read`), worked out once for this budget, the pass of one file, for each text,
     * modes and names (round 29: an alias of a script of 100 KB in 20 steps was read again for each, 13.7 s; one script in 4,096 jobs, 2 s). A value
     * read again charges this budget, and the work meter, what its first reading charged (its bytes, nodes and commands; the bytes of its names), so
     * a limit falls on the same file; the names are compared whole, so only the same value is taken for one read before.
     *
     * @param list<string> $names
     * @param Closure(): list<array{text: string, first: int, hint: string}> $read
     * @return list<array{text: string, first: int, hint: string}>
     */
    public function once(string $text, int $modes, array $names, Closure $read): array
    {
        $bytes = $names === [] ? 0 : array_sum(array_map(strlen(...), $names));
        $key = count($names) . ':' . $bytes;
        $known = $this->read[$text][$modes][$key] ?? null;
        if ($known !== null && $known[0] === $names) {
            [$charged, $nodes, $commands] = $known[2];
            $this->bytes($charged);
            $this->node($nodes);
            for ($i = 0; $i < $commands; $i++) {
                $this->command();
            }
            CiRegex::bytes($bytes);

            return $known[1];
        }
        $before = [$this->bytes, $this->nodes, $this->commands];
        $logical = $read();
        $this->read[$text][$modes][$key] = [$names, $logical, [$this->bytes - $before[0], $this->nodes - $before[1], $this->commands - $before[2]]];

        return $logical;
    }

    /**
     * What has been charged so far.
     *
     * @return array{nodes: int, commands: int, bytes: int, uses: int}
     */
    public function spent(): array
    {
        return ['nodes' => $this->nodes, 'commands' => $this->commands, 'bytes' => $this->bytes, 'uses' => $this->uses];
    }
}
