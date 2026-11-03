<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

/**
 * The mutable parse payload (peer of zod's `ParsePayload`): the value being
 * normalized plus the raw issues collected so far.
 *
 * Raw issues are arrays with at least `code` and `path` (relative to the
 * schema that owns the payload); `continue: true` marks an issue that does
 * not abort later checks (zod v4 semantics). {@see Issues::finalize()} turns
 * them into public issues.
 *
 * @internal used by schema implementations only
 */
final class Payload
{
    /** @var list<array<string, mixed>> */
    public array $issues = [];

    public function __construct(public mixed $value) {}
}
