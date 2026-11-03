<?php

declare(strict_types=1);

namespace Trellis\Metrics;

use Closure;
use RangeException;

/**
 * Port of src/metrics/duplication-work.ts — work accounting v2, frozen in
 * docs/research/native-duplication (trellis-271c).
 *
 * Every charge precedes the operation. Numeric allocation also charges zero
 * initialization. Phases share one total ceiling; phase counters and
 * configurable lower phase limits let tests force each failure. The first
 * limit/cancellation stop latches and is rethrown unchanged by every later
 * charge. Cancellation is checked before and after each phase and within
 * 1,024 charged units.
 *
 * Options (all optional): the six {@see self::DUPLICATION_LIMITS} keys (callers
 * may lower them; non-integer, negative or above-ceiling values throw
 * `RangeException` — never interpreted as disabling a guard), `phaseLimits`
 * (`array<phase, int>`, each at most `maxMatchWork`) and `isCancelled`
 * (`Closure(): bool`).
 *
 * PHP additions:
 *
 * - {@see self::token()} — the collector's token-ceiling control (upstream
 *   builds an equivalent adapter object inside `collectFiles`), so this class
 *   is the {@see TokenCollectionWork} handed to the collector and the
 *   {@see \Trellis\Syntax\SyntaxWork} handed to line classification.
 * - {@see self::prepay()} / {@see self::prepayDown()} — **block charging** for
 *   O(n) slot passes. A PHP method call costs about as much as the slot
 *   operation itself, so hot passes pay for a block of at most 1,024 units
 *   with one call before running it, and settle data-dependent units that the
 *   previous block discovered (induced placements, prefix-extension and
 *   substring comparisons) with the next payment. Per-operation unit weights
 *   are upstream's, so a completed run's totals equal per-operation charging;
 *   a limit trips at most one block later than per-operation charging would,
 *   always in the same phase. Allocations are still reserved before they
 *   happen.
 */
final class DuplicationWork implements TokenCollectionWork
{
    /** Frozen hard ceilings per source set (SPEC §5.3). */
    public const DUPLICATION_LIMITS = [
        'maxTokens' => 2_000_000,
        'maxMatchWork' => 100_000_000,
        'maxStreams' => 100_000,
        'maxWorkingCells' => 32_000_000,
        'maxGroups' => 200_000,
        'maxOccurrences' => 1_000_000,
    ];

    /** The `DuplicationPhase` union, in pipeline order. */
    public const PHASES = ['input', 'index', 'extraction', 'materialization', 'finalization'];

    /** Largest block {@see self::prepay()} pays for in one call. */
    private const BLOCK_UNITS = 1024;

    /** @var array{maxTokens: int, maxMatchWork: int, maxStreams: int, maxWorkingCells: int, maxGroups: int, maxOccurrences: int} */
    public readonly array $limits;

    /** @var array<string, int> */
    public readonly array $phaseLimits;

    /** @var array{input: int, index: int, extraction: int, materialization: int, finalization: int} */
    public array $counts = ['input' => 0, 'index' => 0, 'extraction' => 0, 'materialization' => 0, 'finalization' => 0];

    /** @var 'input'|'index'|'extraction'|'materialization'|'finalization' */
    public string $phase = 'input';

    public int $total = 0;
    public int $liveCells = 0;
    public int $peakCells = 0;
    public int $groups = 0;
    public int $occurrences = 0;
    public int $inputTokens = 0;

    private int $nextCheckpoint = 0;
    private ?DuplicationLimitError $failure = null;
    private ?Closure $isCancelled;

    /**
     * @param array{maxTokens?: int, maxMatchWork?: int, maxStreams?: int, maxWorkingCells?: int, maxGroups?: int, maxOccurrences?: int, phaseLimits?: array<string, int>, isCancelled?: Closure(): bool} $options
     */
    public function __construct(array $options = [])
    {
        $limits = self::DUPLICATION_LIMITS;
        foreach (self::DUPLICATION_LIMITS as $key => $ceiling) {
            if (array_key_exists($key, $options)) {
                $limits[$key] = self::checkedLimit($options[$key], $ceiling);
            }
        }
        $this->limits = $limits;
        $phaseLimits = $options['phaseLimits'] ?? [];
        $checked = [];
        foreach (self::PHASES as $phase) {
            if (array_key_exists($phase, $phaseLimits)) {
                $checked[$phase] = self::checkedLimit($phaseLimits[$phase], $limits['maxMatchWork']);
            }
        }
        $this->phaseLimits = $checked;
        $this->isCancelled = $options['isCancelled'] ?? null;
    }

    /** Latch and throw the located stop (the first stop wins). */
    public function stop(string $kind, int $limit): never
    {
        $this->failure ??= new DuplicationLimitError(['phase' => $this->phase, 'kind' => $kind, 'limit' => $limit]);
        throw $this->failure;
    }

    public function checkpoint(): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        if ($this->isCancelled !== null && (bool) ($this->isCancelled)()) {
            $this->stop('cancelled', 0);
        }
        $this->nextCheckpoint = $this->total + self::BLOCK_UNITS;
    }

    /** @param 'input'|'index'|'extraction'|'materialization'|'finalization' $phase */
    public function enter(string $phase): void
    {
        $this->checkpoint();
        $this->phase = $phase;
        $this->checkpoint();
    }

    public function charge(int $units = 1): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        if ($this->total + $units > $this->limits['maxMatchWork']) {
            $this->stop('maxMatchWork', $this->limits['maxMatchWork']);
        }
        $phaseLimit = $this->phaseLimits[$this->phase] ?? $this->limits['maxMatchWork'];
        if ($this->counts[$this->phase] + $units > $phaseLimit) {
            $this->stop('phase-work', $phaseLimit);
        }
        if ($this->total + $units >= $this->nextCheckpoint) {
            $this->checkpoint();
        }
        $this->total += $units;
        $this->counts[$this->phase] += $units;
    }

    /**
     * Block charging for an ascending slot pass: pay `$units` per slot for
     * slots [`$from`, end) — at most {@see self::BLOCK_UNITS} units, at least
     * one slot — plus `$owed` data-dependent units settled from the previous
     * block. Returns the exclusive block end (`<= $to`).
     */
    public function prepay(int $from, int $to, int $units, int $owed = 0): int
    {
        $stop = min($to, $from + max(1, intdiv(self::BLOCK_UNITS, max(1, $units))));
        $this->charge(($stop - $from) * $units + $owed);

        return $stop;
    }

    /**
     * Block charging for a descending slot pass: pay for slots `$from` down to
     * the block's lowest slot (`>= $floor`). Returns the next unpaid slot
     * (lowest paid slot − 1).
     */
    public function prepayDown(int $from, int $floor, int $units, int $owed = 0): int
    {
        $lowest = max($floor, $from - max(1, intdiv(self::BLOCK_UNITS, max(1, $units))) + 1);
        $this->charge(($from - $lowest + 1) * $units + $owed);

        return $lowest - 1;
    }

    public function reserve(int $cells): void
    {
        if ($this->liveCells + $cells > $this->limits['maxWorkingCells']) {
            $this->stop('maxWorkingCells', $this->limits['maxWorkingCells']);
        }
        $this->charge($cells);
        $this->liveCells += $cells;
        $this->peakCells = max($this->peakCells, $this->liveCells);
    }

    public function release(int $cells): void
    {
        $this->liveCells -= $cells;
    }

    /**
     * Reserve and zero-initialize `$length` numeric cells (upstream's
     * `Uint32Array`): a packed PHP int list.
     *
     * @return list<0>
     */
    public function array(int $length): array
    {
        $this->reserve($length);

        return $length === 0 ? [] : array_fill(0, $length, 0);
    }

    public function retainGroup(): void
    {
        if ($this->groups >= $this->limits['maxGroups']) {
            $this->stop('maxGroups', $this->limits['maxGroups']);
        }
        $this->charge();
        $this->groups += 1;
    }

    public function retainOccurrence(): void
    {
        if ($this->occurrences >= $this->limits['maxOccurrences']) {
            $this->stop('maxOccurrences', $this->limits['maxOccurrences']);
        }
        $this->charge();
        $this->occurrences += 1;
    }

    /**
     * The collector's per-token control (upstream's `control.token` in
     * `collectFiles`): count the observed token, stop on the first token beyond
     * `maxTokens`, and reserve its kind and two line slots.
     */
    public function token(): void
    {
        $this->inputTokens += 1;
        if ($this->inputTokens > $this->limits['maxTokens']) {
            $this->stop('maxTokens', $this->limits['maxTokens']);
        }
        $this->reserve(3);
    }

    /**
     * Batch form of {@see self::token()} for a collected block: the observed
     * count stops at the first token beyond `maxTokens` (a lower bound on the
     * incomplete input, exactly as per-token checking reports it).
     */
    public function tokens(int $count): void
    {
        if ($count <= 0) {
            return;
        }
        if ($this->inputTokens + $count > $this->limits['maxTokens']) {
            $this->inputTokens = max($this->inputTokens, $this->limits['maxTokens'] + 1);
            $this->stop('maxTokens', $this->limits['maxTokens']);
        }
        $this->inputTokens += $count;
        $this->reserve(3 * $count);
    }

    /**
     * A {@see SyntaxWork} view for shared syntax helpers (line
     * classification): charges are settled into this guard in blocks of at
     * most 1,024 units, reservations immediately (after settling).
     */
    public function syntaxWork(): DuplicationSyntaxWork
    {
        return new DuplicationSyntaxWork($this);
    }

    /** Finite nonnegative integer up to `$ceiling` (an integral float is accepted, like a JS number). */
    private static function checkedLimit(mixed $value, int $ceiling): int
    {
        if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) <= 2 ** 53) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < 0 || $value > $ceiling) {
            throw new RangeException("Duplication limit must be an integer from 0 to {$ceiling}");
        }

        return $value;
    }
}
