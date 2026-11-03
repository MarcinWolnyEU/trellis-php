<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

/**
 * Result of {@see Schema::safeParse()} — peer of zod's `SafeParseResult`:
 * `success` with the normalized `data`, or the `error` carrying every issue.
 */
final readonly class SafeParseResult
{
    private function __construct(
        public bool $success,
        public mixed $data,
        public ?SchemaError $error,
    ) {}

    public static function ok(mixed $data): self
    {
        return new self(true, $data, null);
    }

    public static function fail(SchemaError $error): self
    {
        return new self(false, null, $error);
    }

    /** @return list<array{path: list<string|int>, message: string, code: string}> */
    public function issues(): array
    {
        return $this->error?->issues() ?? [];
    }
}
