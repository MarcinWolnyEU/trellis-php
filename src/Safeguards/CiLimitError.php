<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use RuntimeException;

/**
 * A CI file exceeded a reading limit ({@see CiBudget}, the token cap of
 * {@see GroovyTokens}). Caught where a CI file is turned into an entry, so
 * the file is reported with an issue and reading stays total (no upstream
 * file).
 */
final class CiLimitError extends RuntimeException {}
