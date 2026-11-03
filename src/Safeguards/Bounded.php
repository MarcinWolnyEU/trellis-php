<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Trellis\Support\Untrusted;

/**
 * An accumulator for the surfaces one inspector finds per command or script (no upstream file). The budgets bound
 * the input; this bounds what is built from it: at most {@see self::MAX_SURFACES} surfaces are kept, the rest are only
 * counted, and the highest evidence level over **all** of them is remembered, so a wired match past the cap still
 * wires. {@see self::all()} returns the kept surfaces plus, when some were dropped, one surface that carries their
 * level and the exact counts of what they would have added (`hidden`), which {@see Hooks::mergeSurfaces()} sums and
 * {@see Inspect} turns into "and N more" notes, so each number equals what is not listed. The cap is above anything in
 * the real-repository corpus (at most 63 locations).
 *
 * It also holds the one bound on the text of the report: {@see self::text()}.
 */
final class Bounded
{
    /** The most surfaces kept per inspector (each adds at least one location and one note). */
    public const MAX_SURFACES = 100;
    /** The most locations and the most notes one result lists (the real corpus peaks at 63 locations and a handful of notes). */
    public const MAX_LOCATIONS = 200;
    public const MAX_NOTES = 40;
    /** The most findings one inspection reports (the real corpus peaks at 45). */
    public const MAX_FINDINGS = 200;
    /** The longest note, summary or fact (2 KiB; a longer one is cut and marked, which adds at most 36 bytes). A result's `notes` field joins up to 43 notes. */
    public const MAX_TEXT = 2048;

    /** @var list<array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}> */
    private array $kept = [];
    private int $dropped = 0;
    private int $droppedLocations = 0;
    private int $droppedNotes = 0;
    private int $droppedRank = 0;
    private string $droppedLevel = 'absent';

    /** @param array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>} $surface */
    public function add(array $surface): void
    {
        if (count($this->kept) < self::MAX_SURFACES) {
            $this->kept[] = $surface;

            return;
        }
        $this->dropped++;
        $this->droppedLocations += count($surface['locations']);
        $this->droppedNotes += count($surface['notes']);
        $rank = Types::EVIDENCE_RANK[$surface['level']];
        if ($rank > $this->droppedRank) {
            $this->droppedRank = $rank;
            $this->droppedLevel = $surface['level'];
        }
    }

    /** Whether some added surface (kept or dropped) is `structurally-wired`. */
    public function hasWired(): bool
    {
        foreach ($this->kept as $surface) {
            if ($surface['level'] === 'structurally-wired') {
                return true;
            }
        }

        return $this->droppedLevel === 'structurally-wired';
    }

    /**
     * The kept surfaces, and one more standing for the dropped ones.
     *
     * @return list<array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>, hidden?: array{matches: int, locations: int, notes: int}}>
     */
    public function all(): array
    {
        if ($this->dropped === 0) {
            return $this->kept;
        }

        return [...$this->kept, [
            'level' => $this->droppedLevel,
            'locations' => [],
            'notes' => [],
            'findings' => [],
            'hidden' => ['matches' => $this->dropped, 'locations' => $this->droppedLocations, 'notes' => $this->droppedNotes],
        ]];
    }

    /** `$text` as it may appear in the report: valid UTF-8, at most {@see self::MAX_TEXT} bytes ({@see Untrusted::text()}). */
    public static function text(string $text): string
    {
        return Untrusted::text($text, self::MAX_TEXT);
    }

    /** `$text` with every byte that is not valid UTF-8 replaced by U+FFFD ({@see Untrusted::scrubbed()}). */
    public static function scrubbed(string $text): string
    {
        return Untrusted::scrubbed($text);
    }

    /**
     * Every string below `$value` through {@see self::text()}.
     */
    public static function bound(mixed $value): mixed
    {
        return Untrusted::textDeep($value, self::MAX_TEXT);
    }
}
