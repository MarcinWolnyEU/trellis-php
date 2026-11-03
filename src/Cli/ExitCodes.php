<?php

declare(strict_types=1);

namespace Trellis\Cli;

use PDOException;
use Throwable;
use Trellis\Audit\AuditRunError;
use Trellis\Compare\ReportArtifactError;
use Trellis\Config\ConfigError;
use Trellis\Contract\Schema\SchemaError;
use Trellis\Fleet\TargetsError;
use Trellis\Guides\GuideError;
use Trellis\Standards\DriftError;
use Trellis\Standards\ManifestError;
use Trellis\Store\MigrationError;
use Trellis\Store\StoreError;

/**
 * The stable process exit codes (SPEC §9, §12) — upstream's `EXIT` constant
 * of src/cli/output.ts, plus the PHP mapping of the core's operational error
 * classes (no upstream file: the contract is pinned by
 * src/cli/exit-codes.test.ts).
 *
 * `0` clean, `1` an operational/usage error (the command could not run, nothing
 * was emitted), `2` a tripped policy (the command ran and emitted its report,
 * but it failed the bar — also an incomparable `compare` pair or `drift`
 * detected). CI scripts can tell "trellis broke" (`1`) from "the repo failed
 * the bar" (`2`).
 */
final class ExitCodes
{
    /** Clean run. */
    public const OK = 0;

    /** A handled failure: bad usage, invalid data, or a surfaced core error. */
    public const ERROR = 1;

    /** A policy tripped — the report was emitted, but it failed the bar. */
    public const FAIL = 2;

    /**
     * The core's operational error classes — each one means the command could
     * not run and maps onto {@see self::ERROR}.
     */
    public const OPERATIONAL_ERRORS = [
        AuditRunError::class,
        ConfigError::class,
        ReportArtifactError::class,
        StoreError::class,
        MigrationError::class,
        PDOException::class,
        DriftError::class,
        ManifestError::class,
        GuideError::class,
        SchemaError::class,
        TargetsError::class,
    ];

    /** Whether `$error` is one of the core's operational errors ({@see self::OPERATIONAL_ERRORS}). */
    public static function isOperational(Throwable $error): bool
    {
        foreach (self::OPERATIONAL_ERRORS as $class) {
            if ($error instanceof $class) {
                return true;
            }
        }

        return false;
    }
}
