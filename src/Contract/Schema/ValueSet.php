<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

/**
 * A schema accepting a closed set of primitive values (zod's `_zod.values`):
 * literals and enums. Discriminated unions and exhaustive records read it.
 */
interface ValueSet
{
    /** @return list<mixed> */
    public function values(): array;
}
