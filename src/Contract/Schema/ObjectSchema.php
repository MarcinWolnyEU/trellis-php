<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

use InvalidArgumentException;
use LogicException;
use stdClass;

/**
 * `z.object(shape)` (unknown keys stripped), `z.strictObject(shape)` (unknown
 * keys rejected with one `unrecognized_keys` issue) and `z.looseObject(shape)`
 * (unknown keys passed through).
 *
 * Input is a map-shaped PHP array, an empty array, or `stdClass`; a non-empty
 * list is a JSON array and is rejected. Output is rebuilt in **shape key
 * order** (zod builds a fresh object from the shape), absent optional keys
 * stay absent and defaults are filled.
 */
final class ObjectSchema extends Schema
{
    public const STRIP = 'strip';
    public const STRICT = 'strict';
    public const LOOSE = 'loose';

    /**
     * @param array<string, Schema> $shape
     */
    public function __construct(private readonly array $shape, private readonly string $mode = self::STRIP)
    {
        foreach ($shape as $key => $schema) {
            if (!$schema instanceof Schema) {
                throw new InvalidArgumentException("Invalid element at key \"{$key}\": expected a schema");
            }
        }
    }

    protected function parseValue(Payload $payload): Payload
    {
        $input = $payload->value;
        if (!self::isObjectLike($input)) {
            self::addIssue($payload, ['code' => 'invalid_type', 'expected' => 'object', 'input' => $input]);

            return $payload;
        }
        $entries = self::objectEntries($input);
        $output = [];
        foreach ($this->shape as $key => $schema) {
            $value = $this->parseProperty($payload, $key, $schema, $entries);
            if ($value !== Undefined::Value) {
                $output[$key] = $value;
            }
        }
        $payload->value = $this->withUnknownKeys($payload, $output, $entries, $input);

        return $payload;
    }

    /**
     * Run one shape key's schema over its entry, adding its issues (prefixed
     * with the key) to `$payload`. Returns the parsed value, or
     * `Undefined::Value` when the key stays absent from the output: an absent
     * optional key, or an absent required one (reported `nonoptional` when its
     * schema raised nothing itself).
     *
     * @param array<int|string, mixed> $entries
     */
    private function parseProperty(Payload $payload, int|string $key, Schema $schema, array $entries): mixed
    {
        $present = array_key_exists($key, $entries);
        $result = $schema->run(new Payload($present ? $entries[$key] : Undefined::Value));
        if ($result->issues !== []) {
            if ($schema->isOptionalIn() && $schema->isOptionalOut() && !$present) {
                return Undefined::Value;
            }
            array_push($payload->issues, ...self::prefixIssues($key, $result->issues));
        }
        if (!$present && !$schema->isOptionalIn()) {
            if ($result->issues === []) {
                $payload->issues[] = [
                    'code' => 'invalid_type',
                    'expected' => 'nonoptional',
                    'input' => Undefined::Value,
                    'path' => [$key],
                ];
            }

            return Undefined::Value;
        }

        return $result->value;
    }

    /**
     * Apply the mode to the keys outside the shape: a stripping object drops
     * them, a strict one reports them in one `unrecognized_keys` issue, a loose
     * one passes them through after the shape keys, in input order.
     *
     * @param array<int|string, mixed> $output
     * @param array<int|string, mixed> $entries
     * @return array<int|string, mixed>
     */
    private function withUnknownKeys(Payload $payload, array $output, array $entries, mixed $input): array
    {
        if ($this->mode === self::STRIP) {
            return $output;
        }
        $unknown = array_diff_key($entries, $this->shape);
        if ($this->mode !== self::STRICT) {
            return $output + $unknown;
        }
        if ($unknown !== []) {
            $keys = array_map(strval(...), array_keys($unknown));
            self::addIssue($payload, ['code' => 'unrecognized_keys', 'keys' => $keys, 'input' => $input]);
        }

        return $output;
    }

    /** @return array<string, Schema> */
    public function shape(): array
    {
        return $this->shape;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->shape);
    }

    public function mode(): string
    {
        return $this->mode;
    }

    /**
     * `.extend(shape)`: added keys append to the shape (an overridden key keeps
     * its position); existing checks are kept, as in zod — overriding a key of
     * a refined object is rejected.
     *
     * @param array<string, Schema> $shape
     */
    public function extend(array $shape): self
    {
        if ($this->checks !== []) {
            foreach (array_keys($shape) as $key) {
                if (array_key_exists($key, $this->shape)) {
                    throw new LogicException(
                        'Cannot overwrite keys on object schemas containing refinements.',
                    );
                }
            }
        }
        $extended = new self(array_replace($this->shape, $shape), $this->mode);
        $extended->checks = $this->checks;

        return $extended;
    }

    /** `.strict()`: reject unknown keys. */
    public function strict(): self
    {
        return $this->withMode(self::STRICT);
    }

    /** `.passthrough()` / `.loose()`: keep unknown keys. */
    public function passthrough(): self
    {
        return $this->withMode(self::LOOSE);
    }

    /** `.strip()`: drop unknown keys. */
    public function strip(): self
    {
        return $this->withMode(self::STRIP);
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
            $output[$key] = isset($this->shape[$key]) ? $this->shape[$key]->dump($item) : $item;
        }

        return self::jsonObject($output);
    }

    private function withMode(string $mode): self
    {
        $copy = new self($this->shape, $mode);
        $copy->checks = $this->checks;

        return $copy;
    }
}
