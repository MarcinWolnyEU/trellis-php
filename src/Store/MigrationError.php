<?php

declare(strict_types=1);

namespace Trellis\Store;

use RuntimeException;

/** Port of `MigrationError` (src/store/migrate.ts) — a failure loading or applying a migration. */
final class MigrationError extends RuntimeException {}
