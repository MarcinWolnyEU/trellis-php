<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

/**
 * `z.tuple([a, b, …])`: a fixed-length list whose positions parse against
 * their own schemas (zod's too_small / too_big length issues included).
 */
final class TupleSchema extends Schema
{
    /** @var list<Schema> */
    private readonly array $items;

    /** @param list<Schema> $items */
    public function __construct(array $items)
    {
        $this->items = array_values($items);
    }

    protected function parseValue(Payload $payload): Payload
    {
        $input = $payload->value;
        if (!is_array($input) || !array_is_list($input)) {
            self::addIssue($payload, ['code' => 'invalid_type', 'expected' => 'tuple', 'input' => $input]);

            return $payload;
        }
        if (!$this->checkLength($payload, $input)) {
            return $payload;
        }
        $payload->value = $this->parseItems($payload, $input);

        return $payload;
    }

    /**
     * Add zod's length issues: `too_small` when required positions are
     * missing (false: the items are not parsed), `too_big` when the input has
     * extra positions (the items are still parsed).
     *
     * @param list<mixed> $input
     */
    private function checkLength(Payload $payload, array $input): bool
    {
        $required = $this->optionalStart(true);
        if (count($input) < $required) {
            self::addIssue($payload, [
                'code' => 'too_small', 'minimum' => $required, 'inclusive' => true, 'origin' => 'array', 'input' => $input,
            ]);

            return false;
        }
        if (count($input) > count($this->items)) {
            self::addIssue($payload, [
                'code' => 'too_big', 'maximum' => count($this->items), 'inclusive' => true, 'origin' => 'array',
                'input' => $input,
            ]);
        }

        return true;
    }

    /**
     * Parse each position against its schema, prefixing issues with the
     * index; the output stops at the first absent position that yields no
     * value (an absent optional tail is not padded).
     *
     * @param list<mixed> $input
     * @return list<mixed>
     */
    private function parseItems(Payload $payload, array $input): array
    {
        $optionalOutStart = $this->optionalStart(false);
        $output = [];
        foreach ($this->items as $index => $schema) {
            $present = $index < count($input);
            $result = $schema->run(new Payload($present ? $input[$index] : Undefined::Value));
            if ($result->issues !== []) {
                if (!$present && $index >= $optionalOutStart) {
                    break;
                }
                array_push($payload->issues, ...self::prefixIssues($index, $result->issues));
            }
            if ($result->value === Undefined::Value && !$present) {
                break;
            }
            $output[] = $result->value === Undefined::Value ? null : $result->value;
        }

        return $output;
    }

    /** @return list<Schema> */
    public function items(): array
    {
        return $this->items;
    }

    public function dump(mixed $value): mixed
    {
        if (!is_array($value) || !array_is_list($value)) {
            return $value;
        }
        foreach ($value as $index => $item) {
            if (isset($this->items[$index])) {
                $value[$index] = $this->items[$index]->dump($item);
            }
        }

        return $value;
    }

    private function optionalStart(bool $in): int
    {
        for ($i = count($this->items) - 1; $i >= 0; $i--) {
            $optional = $in ? $this->items[$i]->isOptionalIn() : $this->items[$i]->isOptionalOut();
            if (!$optional) {
                return $i + 1;
            }
        }

        return 0;
    }
}
