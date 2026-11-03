<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

use stdClass;

/**
 * `z.record(key, value)` and `z.partialRecord(key, value)`.
 *
 * Every key parses against the key schema (string keys; PHP's integer keys
 * are read as their decimal strings) and every value against the value
 * schema. As in zod 4, a record over an enum/literal key schema is
 * **exhaustive** (every key required, unknown keys rejected) while
 * `partialRecord` and records over open key schemas are not. Output keeps the
 * input key order.
 */
final class RecordSchema extends Schema
{
    public function __construct(
        private readonly Schema $keySchema,
        private readonly Schema $valueSchema,
        private readonly bool $partial = false,
    ) {}

    protected function parseValue(Payload $payload): Payload
    {
        $input = $payload->value;
        if (!self::isObjectLike($input)) {
            self::addIssue($payload, ['code' => 'invalid_type', 'expected' => 'record', 'input' => $input]);

            return $payload;
        }
        $entries = self::objectEntries($input);
        if (!$this->partial && $this->keySchema instanceof ValueSet) {
            $payload->value = $this->parseExhaustive($payload, $entries, $this->keySchema->values());

            return $payload;
        }
        $output = [];
        foreach ($entries as $key => $value) {
            $key = (string) $key;
            $keyResult = $this->parseKey($key);
            if ($keyResult->issues !== []) {
                self::addIssue($payload, [
                    'code' => 'invalid_key',
                    'origin' => 'record',
                    'input' => $key,
                    'path' => [$key],
                ]);
                continue;
            }
            $result = $this->valueSchema->run(new Payload($value));
            if ($result->issues !== []) {
                array_push($payload->issues, ...self::prefixIssues($key, $result->issues));
            }
            if ($result->value !== Undefined::Value) {
                $output[(string) $keyResult->value] = $result->value;
            }
        }
        $payload->value = $output;

        return $payload;
    }

    /**
     * Parse one record key against the key schema; a numeric-looking key the
     * schema rejects as a string is retried as the number it spells, and the
     * retry wins when it parses cleanly.
     */
    private function parseKey(string $key): Payload
    {
        $keyResult = $this->keySchema->run(new Payload($key));
        if ($keyResult->issues !== [] && preg_match('/^-?\d+(?:\.\d+)?$/', $key) === 1) {
            $retry = $this->keySchema->run(new Payload(str_contains($key, '.') ? (float) $key : (int) $key));
            if ($retry->issues === []) {
                return $retry;
            }
        }

        return $keyResult;
    }

    public function keySchema(): Schema
    {
        return $this->keySchema;
    }

    public function valueSchema(): Schema
    {
        return $this->valueSchema;
    }

    public function dump(mixed $value): mixed
    {
        // Any array is a map here: a dumped value already has this shape, so a
        // list-shaped PHP array is an object with keys "0", "1", ….
        if (!is_array($value) && !$value instanceof stdClass) {
            return $value;
        }
        $output = [];
        foreach (self::objectEntries($value) as $key => $item) {
            $output[$key] = $this->valueSchema->dump($item);
        }

        return self::jsonObject($output);
    }

    /**
     * @param array<array-key, mixed> $entries
     * @param list<mixed> $keys
     * @return array<array-key, mixed>
     */
    private function parseExhaustive(Payload $payload, array $entries, array $keys): array
    {
        $output = [];
        $known = [];
        foreach ($keys as $key) {
            $key = Issues::templateString($key);
            $known[$key] = true;
            $present = array_key_exists($key, $entries);
            $result = $this->valueSchema->run(new Payload($present ? $entries[$key] : Undefined::Value));
            if ($result->issues !== []) {
                array_push($payload->issues, ...self::prefixIssues($key, $result->issues));
            }
            if ($result->value !== Undefined::Value) {
                $output[$key] = $result->value;
            }
        }
        $unrecognized = [];
        foreach (array_keys($entries) as $key) {
            if (!isset($known[(string) $key])) {
                $unrecognized[] = (string) $key;
            }
        }
        if ($unrecognized !== []) {
            self::addIssue($payload, ['code' => 'unrecognized_keys', 'keys' => $unrecognized, 'input' => $entries]);
        }

        return $output;
    }
}
