<?php

declare(strict_types=1);

namespace Trellis\Audit;

use RuntimeException;

/**
 * Port of `AuditRunError` (src/audit/run.ts): an operational failure in the
 * audit run service — bad options or contradictory configuration sources
 * (exit `1` class, never a policy failure).
 */
final class AuditRunError extends RuntimeException {}
