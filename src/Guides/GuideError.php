<?php

declare(strict_types=1);

namespace Trellis\Guides;

use RuntimeException;

/**
 * Port of `GuideError` from src/guides/index.ts (SPEC §12) — an unknown guide
 * name. The message lists the supported names; the CLI maps it to exit 1.
 */
final class GuideError extends RuntimeException {}
