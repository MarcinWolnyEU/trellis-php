<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

use Closure;

/**
 * One check attached to a schema (peer of zod's `$ZodCheck`): it runs after
 * the schema's own type parse and may push issues onto the payload.
 *
 * Checks are skipped once an aborting issue exists, except checks with a
 * `when` predicate (zod's length checks), which run unless an issue was
 * *explicitly* aborting (`continue: false`).
 *
 * @internal used by schema implementations only
 */
final readonly class Check
{
    /**
     * @param Closure(Payload): void $check
     * @param (Closure(Payload): bool)|null $when
     */
    public function __construct(
        public Closure $check,
        public ?Closure $when = null,
    ) {}
}
