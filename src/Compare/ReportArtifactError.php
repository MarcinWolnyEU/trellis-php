<?php

declare(strict_types=1);

namespace Trellis\Compare;

use RuntimeException;
use Throwable;

/**
 * Port of `ReportArtifactError` (src/compare/load.ts) — an **operational**
 * failure to load a saved report artifact (SPEC §9 exit-code distinction:
 * callers map it to exit `1`, never to the policy exit `2`). The message is
 * `<path>: <reason>`.
 */
final class ReportArtifactError extends RuntimeException
{
    /**
     * @param string $path the artifact path that failed to load
     */
    public function __construct(public readonly string $path, string $message, ?Throwable $previous = null)
    {
        parent::__construct("{$path}: {$message}", 0, $previous);
    }
}
