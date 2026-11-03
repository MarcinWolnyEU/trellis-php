<?php

declare(strict_types=1);

namespace Trellis\Metrics;

use RuntimeException;

/**
 * Port of the `DuplicationLimitError` class of src/metrics/duplication-work.ts
 * (work accounting v2, docs/research/native-duplication).
 *
 * Internal structured control flow: only this error becomes located
 * `incomplete` evidence. Unexpected errors remain operational errors.
 */
final class DuplicationLimitError extends RuntimeException
{
    /**
     * @param array{phase: string, kind: string, limit: int} $exhaustion the DuplicationStop
     *        (`phase`: one of {@see DuplicationWork::PHASES}; `kind`: a limit key of
     *        {@see DuplicationWork::DUPLICATION_LIMITS}, `phase-work` or `cancelled`)
     */
    public function __construct(public readonly array $exhaustion)
    {
        parent::__construct(sprintf(
            'Duplication %s: %s (%d)',
            $exhaustion['phase'],
            $exhaustion['kind'],
            $exhaustion['limit'],
        ));
    }
}
