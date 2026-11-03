<?php

declare(strict_types=1);

namespace Trellis\Fleet;

use RuntimeException;

/**
 * Port of `TargetsError` from src/fleet/targets.ts — a `targets.yaml`
 * load/validation failure, naming the offending location (SPEC §11). An
 * operational error: the CLI maps it to exit `1`.
 *
 * The message reads `targets.yaml [<where>]: <message>`, or
 * `targets.yaml: <message>` when no location applies; `$where` keeps the
 * location (a dotted issue path, a duplicate target id, or `''`).
 *
 * The declaration filename lives here ({@see self::TARGETS_FILE}) rather than
 * on the loader that throws this error: the loader re-exports it as
 * {@see Targets::TARGETS_FILE}, so the dependency runs one way only
 * (`Targets` → `TargetsError`).
 */
final class TargetsError extends RuntimeException
{
    /** The fleet declaration filename every message names (upstream `TARGETS_FILE`). */
    public const TARGETS_FILE = 'targets.yaml';

    public function __construct(string $message, public readonly string $where = '')
    {
        parent::__construct(
            $where !== ''
                ? self::TARGETS_FILE . " [{$where}]: {$message}"
                : self::TARGETS_FILE . ": {$message}",
        );
    }
}
