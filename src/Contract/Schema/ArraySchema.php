<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

/**
 * `z.array(element)`: a PHP list (`array_is_list`) whose items each parse
 * against `element`; `min` / `max` bound the item count. A map-shaped PHP
 * array (or `stdClass`) is a JSON object and is rejected, as in zod.
 */
final class ArraySchema extends Schema
{
    public function __construct(private readonly Schema $element) {}

    protected function parseValue(Payload $payload): Payload
    {
        $input = $payload->value;
        if (!is_array($input) || !array_is_list($input)) {
            self::addIssue($payload, ['code' => 'invalid_type', 'expected' => 'array', 'input' => $input]);

            return $payload;
        }
        $output = [];
        foreach ($input as $index => $item) {
            $result = $this->element->run(new Payload($item));
            if ($result->issues !== []) {
                array_push($payload->issues, ...self::prefixIssues($index, $result->issues));
            }
            $output[] = $result->value === Undefined::Value ? null : $result->value;
        }
        $payload->value = $output;

        return $payload;
    }

    public function element(): Schema
    {
        return $this->element;
    }

    /** `.min(n)`: at least `$minimum` items. */
    public function min(int $minimum, ?string $message = null): self
    {
        return $this->withCheck(LengthChecks::min($minimum, $message));
    }

    /** `.max(n)`: at most `$maximum` items. */
    public function max(int $maximum, ?string $message = null): self
    {
        return $this->withCheck(LengthChecks::max($maximum, $message));
    }

    public function dump(mixed $value): mixed
    {
        if (!is_array($value) || !array_is_list($value)) {
            return $value;
        }

        return array_map($this->element->dump(...), $value);
    }
}
