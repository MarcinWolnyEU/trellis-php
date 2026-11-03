<?php

declare(strict_types=1);

namespace Trellis\Tests\Metrics\Support;

use Trellis\Metrics\Duplication;
use Trellis\Metrics\RawGroup;
use Trellis\Metrics\TokenStream;

/**
 * Port of src/metrics/tests/legacy-duplication.ts — the frozen quadratic
 * reference engine, for bounded regression tests only; never imported by an
 * audit.
 *
 * Sliding-window hashing and maximal-match extension over the concatenated
 * token streams of one source set: every K-token window is hashed (rolling
 * 32-bit polynomial hash, collisions always verified token-by-token); every
 * pair of equal-hash windows is extended into a maximal match; matches merge
 * into raw groups by content identity (same length and verified-equal token
 * sequence — never transitive pairwise merging). The match-work budget counts
 * token comparisons in verification, extension and merging; the first trip
 * latches and detection stops with the groups found so far.
 *
 * PHP speed-up (results and step counts unchanged): runs of comparisons that
 * fit in the remaining budget are compared as `array_slice` chunks, counting
 * one step per compared token and one for the first mismatch, exactly like
 * the one-token loop; near the budget the loop goes token by token so the trip
 * lands on the same comparison.
 */
final class LegacyDuplication
{
    private const MASK = 0xFFFFFFFF;
    private const CHUNK = 16;

    private int $count = 0;
    private bool $exhausted = false;

    /** @var list<int> */
    private array $kinds = [];

    /** @var list<int> */
    private array $fileOf = [];

    /** @var list<int> */
    private array $fileStart = [];

    /** @var list<int> */
    private array $fileEnd = [];

    /** @var array<int, list<RawGroup>> */
    private array $byLength = [];

    private function __construct(private readonly int $maxMatchWork) {}

    /**
     * Detect clone groups in one source set's token streams. Budget exhaustion
     * returns the groups found so far plus the tripped exhaustion (no phase:
     * the historical engine predates phases).
     *
     * @param list<TokenStream> $streams
     * @param array{maxTokens: int, maxMatchWork: int} $budget
     * @return array{groups: list<array<string, mixed>>, tokenCount: int, exhaustion: array{kind: string, limit: int}|null}
     */
    public static function detectClones(array $streams, array $budget = Duplication::DEFAULT_DUPLICATION_BUDGET): array
    {
        $engine = new self($budget['maxMatchWork']);
        $engine->concatenate($streams);
        $tokenCount = count($engine->kinds);
        if ($tokenCount > $budget['maxTokens']) {
            return [
                'groups' => [],
                'tokenCount' => $tokenCount,
                'exhaustion' => ['kind' => 'token-count', 'limit' => $budget['maxTokens']],
            ];
        }
        $engine->collectRawGroups($engine->buildWindows());

        return [
            'groups' => LegacyDuplicationGroups::finalizeGroups($engine->byLength, $streams, $engine->fileStart),
            'tokenCount' => $tokenCount,
            'exhaustion' => $engine->exhausted ? ['kind' => 'match-work', 'limit' => $budget['maxMatchWork']] : null,
        ];
    }

    /** @param list<TokenStream> $streams */
    private function concatenate(array $streams): void
    {
        foreach ($streams as $file => $stream) {
            $this->fileStart[] = count($this->kinds);
            foreach ($stream->kinds as $kind) {
                $this->kinds[] = $kind;
                $this->fileOf[] = $file;
            }
            $this->fileEnd[] = count($this->kinds);
        }
    }

    /**
     * Map every K-token window hash to its start positions (per file, never
     * crossing boundaries), in first-seen hash order.
     *
     * @return array<int, list<int>>
     */
    private function buildWindows(): array
    {
        $window = Duplication::DUPLICATION_MIN_TOKENS;
        $power = 1;
        for ($i = 0; $i < $window; $i++) {
            $power = ($power * 31) & self::MASK;
        }
        $windows = [];
        foreach ($this->fileStart as $file => $start) {
            $last = $this->fileEnd[$file] - $window;
            if ($last < $start) {
                continue;
            }
            $hash = 0;
            for ($offset = 0; $offset < $window; $offset++) {
                $hash = ($hash * 31 + $this->kinds[$start + $offset]) & self::MASK;
            }
            for ($position = $start; $position <= $last; $position++) {
                if ($position > $start) {
                    $hash = ($hash * 31
                        - self::mul32($this->kinds[$position - 1], $power)
                        + $this->kinds[$position + $window - 1]) & self::MASK;
                }
                $windows[$hash][] = $position;
            }
        }

        return $windows;
    }

    /** @param array<int, list<int>> $windows */
    private function collectRawGroups(array $windows): void
    {
        foreach ($windows as $positions) {
            $count = count($positions);
            if ($count < 2) {
                continue;
            }
            for ($a = 0; $a < $count; $a++) {
                for ($b = $a + 1; $b < $count; $b++) {
                    if (!$this->extendPair($positions[$a], $positions[$b])) {
                        return;
                    }
                }
            }
        }
    }

    /** Extend one pair of window positions into the raw groups; false when the budget tripped. */
    private function extendPair(int $p, int $q): bool
    {
        $window = Duplication::DUPLICATION_MIN_TOKENS;
        if (!$this->equalRun($p, $q, $window, 1)) {
            // A verified mismatch (hash collision) skips the pair; exhaustion stops.
            return !$this->exhausted;
        }
        $fileP = $this->fileOf[$p];
        $fileQ = $this->fileOf[$q];
        $left = $this->extend($p - 1, $q - 1, min($p - $this->fileStart[$fileP], $q - $this->fileStart[$fileQ]), -1);
        if ($left === null) {
            return false;
        }
        $right = $this->extend(
            $p + $window,
            $q + $window,
            min($this->fileEnd[$fileP] - $p - $window, $this->fileEnd[$fileQ] - $q - $window),
            1,
        );
        if ($right === null) {
            return false;
        }
        $length = $window + $left + $right;
        $this->addMatch($fileP, $p - $left, $fileQ, $q - $left, $length);

        return !$this->exhausted;
    }

    /**
     * Verify `$length` tokens from `$p`/`$q` forward, one step each, stopping
     * at the first mismatch (counted). True when all are equal; false on
     * mismatch or exhaustion (`$this->exhausted` tells them apart).
     */
    private function equalRun(int $p, int $q, int $length, int $direction): bool
    {
        return $this->matchLength($p, $q, $length, $direction) === $length;
    }

    /** Count equal tokens walking in `$direction` (at most `$available`); null on exhaustion. */
    private function extend(int $p, int $q, int $available, int $direction): ?int
    {
        return $this->matchLength($p, $q, $available, $direction);
    }

    /**
     * Number of leading equal token pairs (up to `$available`) walking from
     * `$p`/`$q` in `$direction`, charging one step per comparison including
     * the first mismatch; null when the budget trips (latched).
     */
    private function matchLength(int $p, int $q, int $available, int $direction): ?int
    {
        $kinds = $this->kinds;
        $matched = 0;
        while ($matched < $available) {
            $chunk = min(self::CHUNK, $available - $matched);
            if ($chunk > 1 && $this->count + $chunk <= $this->maxMatchWork) {
                if ($direction > 0) {
                    $same = array_slice($kinds, $p + $matched, $chunk) === array_slice($kinds, $q + $matched, $chunk);
                } else {
                    $same = array_slice($kinds, $p - $matched - $chunk + 1, $chunk)
                        === array_slice($kinds, $q - $matched - $chunk + 1, $chunk);
                }
                if ($same) {
                    $this->count += $chunk;
                    $matched += $chunk;
                    continue;
                }
            }
            // Token by token (a mismatching chunk, or the budget edge).
            $end = $matched + $chunk;
            for (; $matched < $end; $matched++) {
                if (++$this->count > $this->maxMatchWork) {
                    $this->exhausted = true;

                    return null;
                }
                if ($kinds[$p + $direction * $matched] !== $kinds[$q + $direction * $matched]) {
                    return $matched;
                }
            }
        }

        return $matched;
    }

    /** Merge one match into the raw groups by content identity (never transitive merging). */
    private function addMatch(int $fileA, int $startA, int $fileB, int $startB, int $length): void
    {
        foreach ($this->byLength[$length] ?? [] as $group) {
            $matched = $this->matchLength($group->repStart, $startA, $length, 1);
            if ($matched === null) {
                return;
            }
            if ($matched === $length) {
                $group->members[$startA] = $fileA;
                $group->members[$startB] = $fileB;

                return;
            }
        }
        $this->byLength[$length][] = new RawGroup($length, $startA, $fileA, [$startA => $fileA, $startB => $fileB]);
    }

    private static function mul32(int $a, int $b): int
    {
        return (($a * ($b & 0xFFFF)) + ((($a * ($b >> 16)) & 0xFFFF) << 16)) & self::MASK;
    }
}
