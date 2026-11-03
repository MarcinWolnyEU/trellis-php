<?php

declare(strict_types=1);

namespace Trellis\Syntax;

/**
 * One lexical scope of the identity traversal (the `Scope` record of
 * src/syntax/identity.ts). Mutable by design: sibling registration marks
 * earlier peers `duplicate` after the fact.
 *
 * @internal used only by {@see Identity}
 */
final class IdentityScope
{
    /**
     * Named child scopes, keyed by their JSON-encoded `[kind, name, member]`
     * tuple (`0` when `json_encode()` fails, e.g. on a non-UTF-8 name).
     *
     * @var array<int|string, list<IdentityScope>>
     */
    public array $children = [];

    /**
     * @param array{kind: string, name: string, member: string}|null $component
     */
    public function __construct(
        public readonly ?IdentityScope $parent,
        public readonly ?array $component,
        public ?string $reason,
    ) {}
}
