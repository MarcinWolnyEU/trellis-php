<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

/** `z.boolean()`: PHP `bool` only (no truthy coercion). */
final class BooleanSchema extends Schema
{
    protected function parseValue(Payload $payload): Payload
    {
        if (!is_bool($payload->value)) {
            self::addIssue($payload, ['code' => 'invalid_type', 'expected' => 'boolean', 'input' => $payload->value]);
        }

        return $payload;
    }
}
