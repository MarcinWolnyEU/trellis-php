<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

/**
 * `.default(value)` and `.prefault(value)` (zod 4):
 *
 * - default — an absent input becomes the default value, returned as is
 *   (never re-validated);
 * - prefault — an absent input is replaced by the default value, which then
 *   parses through the inner schema (so nested defaults fill in).
 */
final class DefaultSchema extends Schema
{
    public function __construct(
        private readonly Schema $inner,
        private readonly mixed $defaultValue,
        private readonly bool $prefault,
    ) {}

    protected function parseValue(Payload $payload): Payload
    {
        if ($payload->value === Undefined::Value) {
            $payload->value = $this->defaultValue;
            if (!$this->prefault) {
                return $payload;
            }
        }
        $result = $this->inner->run($payload);
        if (!$this->prefault && $result->value === Undefined::Value) {
            $result->value = $this->defaultValue;
        }

        return $result;
    }

    public function unwrap(): Schema
    {
        return $this->inner;
    }

    public function defaultValue(): mixed
    {
        return $this->defaultValue;
    }

    public function isOptionalIn(): bool
    {
        return true;
    }

    public function dump(mixed $value): mixed
    {
        return $this->inner->dump($value);
    }
}
