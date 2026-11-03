<?php

declare(strict_types=1);

namespace Trellis\Config;

use RuntimeException;

/**
 * An unreadable or invalid audit configuration — the operational error
 * upstream raises as a plain `Error` from src/config/load.ts (CLI exit `1`).
 * The message names the file and every offending key.
 */
final class ConfigError extends RuntimeException {}
