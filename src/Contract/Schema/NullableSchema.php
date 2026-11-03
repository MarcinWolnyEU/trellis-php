<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

/** `.nullable()`: `null` is accepted as is; anything else parses against the inner schema. */
final class NullableSchema extends Schema
{
    public function __construct(private readonly Schema $inner) {}

    protected function parseValue(Payload $payload): Payload
    {
        if ($payload->value === null) {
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
        return $this->inner->isOptionalIn();
    }

    public function isOptionalOut(): bool
    {
        return $this->inner->isOptionalOut();
    }

    public function dump(mixed $value): mixed
    {
        return $value === null ? null : $this->inner->dump($value);
    }
}
