<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

use InvalidArgumentException;

/**
 * `z.discriminatedUnion(key, [objectA, objectB, …])`: the option is chosen by
 * the value at `key` (each option declares it as a literal or enum). An
 * unmatched discriminator yields zod 4.4's located issue at `[key]`:
 * `Invalid discriminator value. Expected '1.0.0' | '1.1.0' | '1.2.0'`.
 */
final class DiscriminatedUnionSchema extends Schema
{
    /** @var list<ObjectSchema> */
    private readonly array $options;

    /** @var list<array{0: mixed, 1: ObjectSchema}> */
    private readonly array $map;

    /** @param list<ObjectSchema> $options */
    public function __construct(private readonly string $discriminator, array $options)
    {
        $this->options = array_values($options);
        $map = [];
        foreach ($this->options as $index => $option) {
            $field = $option->shape()[$discriminator] ?? null;
            if (!$field instanceof ValueSet) {
                throw new InvalidArgumentException("Invalid discriminated union option at index \"{$index}\"");
            }
            foreach ($field->values() as $value) {
                foreach ($map as [$known]) {
                    if (self::sameValue($known, $value)) {
                        throw new InvalidArgumentException('Duplicate discriminator value "' . Issues::templateString($value) . '"');
                    }
                }
                $map[] = [$value, $option];
            }
        }
        $this->map = $map;
    }

    protected function parseValue(Payload $payload): Payload
    {
        $input = $payload->value;
        if (!self::isObjectLike($input)) {
            self::addIssue($payload, ['code' => 'invalid_type', 'expected' => 'object', 'input' => $input]);

            return $payload;
        }
        $option = $this->optionFor($input);
        if ($option !== null) {
            return $option->run($payload);
        }
        self::addIssue($payload, [
            'code' => 'invalid_union',
            'note' => 'No matching discriminator',
            'discriminator' => $this->discriminator,
            'options' => array_map(static fn(array $entry): mixed => $entry[0], $this->map),
            'input' => $input,
            'path' => [$this->discriminator],
        ]);

        return $payload;
    }

    public function discriminator(): string
    {
        return $this->discriminator;
    }

    /** @return list<ObjectSchema> */
    public function options(): array
    {
        return $this->options;
    }

    public function dump(mixed $value): mixed
    {
        if (!self::isObjectLike($value)) {
            return $value;
        }

        return $this->optionFor($value)?->dump($value) ?? $value;
    }

    private function optionFor(mixed $input): ?ObjectSchema
    {
        $entries = self::objectEntries($input);
        $discriminant = array_key_exists($this->discriminator, $entries)
            ? $entries[$this->discriminator]
            : Undefined::Value;
        foreach ($this->map as [$value, $option]) {
            if (self::sameValue($value, $discriminant)) {
                return $option;
            }
        }

        return null;
    }
}
