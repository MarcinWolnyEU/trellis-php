<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

/**
 * Peer of JavaScript `undefined` inside the schema engine (no upstream file —
 * zod relies on the language value).
 *
 * PHP has no value for "absent": an object key that is missing is fed to its
 * property schema as `Undefined::Value`, which is how `optional()`,
 * `default()` and `prefault()` tell an absent key from an explicit `null`.
 * It never appears in parsed output: an `Undefined::Value` result becomes an
 * absent key.
 */
enum Undefined
{
    case Value;
}
