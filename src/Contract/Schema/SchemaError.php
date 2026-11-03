<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

use RuntimeException;

/**
 * Validation failure thrown by {@see Schema::parse()} — peer of zod's
 * `ZodError`.
 *
 * `issues()` lists every violation as `{path, message, code}` with the path
 * from the parsed root (`['policy', 'requireEvidence', 0]`) and zod v4's
 * English messages. The exception message is the upstream user-facing
 * rendering ({@see Issues::format()}): `policy.maxIndex: Too big: …; …`.
 */
final class SchemaError extends RuntimeException
{
    /**
     * @param list<array{path: list<string|int>, message: string, code: string}> $issues
     */
    public function __construct(private readonly array $issues)
    {
        parent::__construct(Issues::format($issues));
    }

    /** @return list<array{path: list<string|int>, message: string, code: string}> */
    public function issues(): array
    {
        return $this->issues;
    }
}
