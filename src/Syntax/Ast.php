<?php

declare(strict_types=1);

namespace Trellis\Syntax;

use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Param;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Stmt\Property;

/**
 * Generic php-parser AST helpers shared by the syntax layer (no upstream
 * peer: TypeScript nodes expose `getChildren()`/`forEachChild` directly).
 *
 * Children are enumerated in sub-node declaration order, which for
 * php-parser is source order, so pre-order walks visit nodes in document
 * order.
 *
 * Structural lookups that both the function inventory ({@see Functions})
 * and the identity traversal ({@see Identity}) need live here, so neither
 * of those two depends on the other for them.
 */
final class Ast
{
    /**
     * Direct child nodes of `$node` with the sub-node name that holds each
     * (arrays flattened, `null` holes skipped).
     *
     * @return list<array{string, Node}>
     */
    public static function children(Node $node): array
    {
        $children = [];
        foreach ($node->getSubNodeNames() as $name) {
            $value = $node->{$name};
            if ($value instanceof Node) {
                $children[] = [$name, $value];
            } elseif (is_array($value)) {
                foreach ($value as $item) {
                    if ($item instanceof Node) {
                        $children[] = [$name, $item];
                    }
                }
            }
        }

        return $children;
    }

    /**
     * True for every function-like node php-parser knows — `Stmt\Function_`,
     * `Stmt\ClassMethod`, `Expr\Closure`, `Expr\ArrowFunction` and
     * `PropertyHook` — with or without a body. These are the opaque leaves of
     * {@see Functions::walkOwnNodes()}.
     */
    public static function isFunctionLike(Node $node): bool
    {
        return $node instanceof FunctionLike;
    }

    /** The node's `parent` attribute (set by the shared parse), or null at the top level. */
    public static function parentOf(Node $node): ?Node
    {
        $parent = $node->getAttribute('parent');

        return $parent instanceof Node ? $parent : null;
    }

    /**
     * The name of the property a hook belongs to (a declared property or a
     * promoted constructor parameter), `null` when it has no static name.
     * Both the inventory's display name and the hook's identity use it.
     */
    public static function hookPropertyName(PropertyHook $hook): ?string
    {
        $owner = self::parentOf($hook);
        if ($owner instanceof Property && $owner->props !== []) {
            return $owner->props[0]->name->toString();
        }
        if ($owner instanceof Param && $owner->var instanceof Variable && is_string($owner->var->name)) {
            return $owner->var->name;
        }

        return null;
    }
}
