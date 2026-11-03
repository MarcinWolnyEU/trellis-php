<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

/**
 * The `ctx` handed to {@see Schema::superRefine()} callbacks — peer of zod's
 * `RefinementCtx`. `addIssue()` records a `custom` issue at a path relative
 * to the refined schema (upstream: `ctx.addIssue({ code: "custom", message,
 * path })`).
 */
final class RefinementContext
{
    public function __construct(private readonly Payload $payload) {}

    /**
     * Add a custom issue. A `$fatal` issue aborts later checks (zod's
     * `fatal: true`); by default refinement issues let later checks run.
     *
     * @param list<string|int> $path relative to the refined value
     */
    public function addIssue(string $message, array $path = [], bool $fatal = false): void
    {
        $this->payload->issues[] = [
            'code' => 'custom',
            'message' => $message,
            'path' => $path,
            'continue' => !$fatal,
        ];
    }

    /** The value being refined (as parsed so far). */
    public function value(): mixed
    {
        return $this->payload->value;
    }
}
