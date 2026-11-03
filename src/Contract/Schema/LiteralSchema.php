<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

use InvalidArgumentException;

/** `z.literal(value)`: exactly one (or one of several) primitive values. */
final class LiteralSchema extends Schema implements ValueSet
{
    /** @var list<mixed> */
    private readonly array $values;

    /** @param list<mixed> $values */
    public function __construct(array $values)
    {
        if ($values === []) {
            throw new InvalidArgumentException('Cannot create literal schema with no valid values');
        }
        $this->values = array_values($values);
    }

    protected function parseValue(Payload $payload): Payload
    {
        foreach ($this->values as $value) {
            if (self::sameValue($value, $payload->value)) {
                return $payload;
            }
        }
        self::addIssue($payload, ['code' => 'invalid_value', 'values' => $this->values, 'input' => $payload->value]);

        return $payload;
    }

    public function values(): array
    {
        return $this->values;
    }

    /** The single literal value (zod's `.value`). */
    public function value(): mixed
    {
        return $this->values[0];
    }
}
