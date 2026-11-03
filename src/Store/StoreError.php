<?php

declare(strict_types=1);

namespace Trellis\Store;

use RuntimeException;

/**
 * An **operational** failure to open the central history store (no upstream
 * peer — `bun:sqlite` is always present in upstream's runtime). Raised when
 * the PHP runtime lacks `ext-pdo_sqlite` (conventions §6.8: required only for
 * history, so `--history` / `trellis report` without it is an operational
 * error with an actionable message), or when the default database location
 * cannot be resolved. CLI callers map it to exit `1`.
 */
final class StoreError extends RuntimeException {}
