<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

/** `.optional()`: an absent value (`Undefined::Value`) is accepted and stays absent. */
final class OptionalSchema extends Schema
{
    public function __construct(private readonly Schema $inner) {}

    protected function parseValue(Payload $payload): Payload
    {
        if ($this->inner->isOptionalIn()) {
            $input = $payload->value;
            $result = $this->inner->run($payload);
            if ($input === Undefined::Value && $result->issues !== []) {
                return new Payload(Undefined::Value);
            }

            return $result;
        }
        if ($payload->value === Undefined::Value) {
            return $payload;
        }

        return $this->inner->run($payload);
    }

    public function unwrap(): Schema
    {
        return $this->inner;
    }

    public function isOptionalIn(): bool
    {
        return true;
    }

    public function isOptionalOut(): bool
    {
        return true;
    }

    public function dump(mixed $value): mixed
    {
        return $value === Undefined::Value ? $value : $this->inner->dump($value);
    }
}
