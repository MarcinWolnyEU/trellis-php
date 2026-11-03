<?php

declare(strict_types=1);

namespace Trellis\Standards;

use RuntimeException;

/**
 * Port of `DriftError` from src/standards/drift.ts — a drift run failure
 * (e.g. an unavailable canonical version). The CLI maps it to exit 1.
 */
final class DriftError extends RuntimeException {}
