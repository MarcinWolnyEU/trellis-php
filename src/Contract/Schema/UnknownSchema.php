<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

/** `z.unknown()` / `z.any()`: every value (including absent) passes untouched. */
final class UnknownSchema extends Schema
{
    protected function parseValue(Payload $payload): Payload
    {
        return $payload;
    }
}
