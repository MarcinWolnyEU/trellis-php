<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

use InvalidArgumentException;

/**
 * `z.enum([...])`: one of a closed list of string values. `options()` mirrors
 * zod's `.options`; `exclude()` / `extract()` derive narrower enums.
 */
final class EnumSchema extends Schema implements ValueSet
{
    /** @var list<string> */
    private readonly array $options;

    /** @param list<string> $options */
    public function __construct(array $options)
    {
        $this->options = array_values($options);
    }

    protected function parseValue(Payload $payload): Payload
    {
        if (!in_array($payload->value, $this->options, true)) {
            self::addIssue($payload, ['code' => 'invalid_value', 'values' => $this->options, 'input' => $payload->value]);
        }

        return $payload;
    }

    /** @return list<string> */
    public function options(): array
    {
        return $this->options;
    }

    public function values(): array
    {
        return $this->options;
    }

    /**
     * `.exclude([...])`: the enum without `$values`.
     *
     * @param list<string> $values
     */
    public function exclude(array $values): self
    {
        foreach ($values as $value) {
            if (!in_array($value, $this->options, true)) {
                throw new InvalidArgumentException("Key {$value} not found in enum");
            }
        }

        return new self(array_values(array_filter(
            $this->options,
            static fn(string $option): bool => !in_array($option, $values, true),
        )));
    }

    /**
     * `.extract([...])`: the enum restricted to `$values`.
     *
     * @param list<string> $values
     */
    public function extract(array $values): self
    {
        foreach ($values as $value) {
            if (!in_array($value, $this->options, true)) {
                throw new InvalidArgumentException("Key {$value} not found in enum");
            }
        }

        return new self(array_values($values));
    }
}
