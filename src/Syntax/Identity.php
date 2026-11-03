<?php

declare(strict_types=1);

namespace Trellis\Syntax;

use LogicException;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\PropertyItem;
use PhpParser\Node\StaticVar;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\VarLikeIdentifier;

/**
 * Port of src/syntax/identity.ts (docs/hotspot-identity.md; conventions §6.2).
 *
 * Named lexical ancestry from the shared AST; no source offsets or ordinal
 * identities. The vocabulary and schema are upstream's hotspot identity v1;
 * PHP forms map as:
 *
 * - named function → `function-declaration` (member `none`); closure →
 *   `function-expression`; `fn` → `arrow-function`; method → `method`
 *   (`static` → member `static`, else `instance`); `__construct` →
 *   `constructor` (declared name, member `instance`); property hook
 *   `get`/`set` → `get-accessor`/`set-accessor` named by the property
 *   (member `instance`).
 * - Scopes: `namespace` (one scope named by the full namespace, e.g.
 *   `App\Http`; global code has no namespace scope); class/interface/trait/
 *   enum → `class` (short name). Upstream's `object` scope has no PHP
 *   producer (array literals never name a scope).
 * - Bindings (direct only — PHP has no parenthesized-expression nodes):
 *   `$name = …` / `static $name = …` → `name`, member `none`;
 *   `$this->prop = …` → `prop`, member `instance`; `self::$prop = …` /
 *   `static::$prop = …` → `prop`, member `static`; a property default →
 *   the property name, member per the property's `static` modifier. A
 *   computed target (`$$v`, `$this->{$p}`, `self::${'p'}`) is
 *   `computed-name`; any other position (call argument, return, array
 *   item, destructuring) is `anonymous` for a function and `unnamed-scope`
 *   for an anonymous class (bound through its `new class` expression).
 * - `block-scope`: loops (`for`/`foreach`/`while`/`do`, head included),
 *   `catch` clauses, and the statement lists of `if`/`elseif`/`else`,
 *   `try`, `finally`, `switch` cases, braced `declare` and bare `{}` blocks
 *   — never a function body, never an `if` condition.
 *
 * If several ambiguity causes apply, the outermost wins. Duplicate detection
 * (same `[kind, name, member]` among siblings) runs over all functions before
 * any identity is resolved and taints every descendant; it never removes
 * inventory entries. Names compare exactly (PHP's case-insensitivity of
 * function/class names is not folded: identity keys are textual).
 *
 * @phpstan-type ScopedIdentity array{version: string, state: 'identified', scopes: list<array{kind: string, name: string, member: string}>, function: array{kind: string, name: string, member: string}}|array{version: string, state: 'ambiguous', reason: string}
 */
final class Identity
{
    /** Mirrors the contract's `HOTSPOT_IDENTITY_VERSION` (src/contract/hotspot-identity.ts). */
    public const HOTSPOT_IDENTITY_VERSION = '1.0.0';

    /** Loops and catch clauses are block scopes as a whole (head included). */
    private const BLOCK_NODES = [
        Stmt\For_::class,
        Stmt\Foreach_::class,
        Stmt\While_::class,
        Stmt\Do_::class,
        Stmt\Catch_::class,
    ];

    /** Statements whose listed sub-node is a non-function-body block. */
    private const BLOCK_SUBNODES = [
        Stmt\If_::class => 'stmts',
        Stmt\ElseIf_::class => 'stmts',
        Stmt\Else_::class => 'stmts',
        Stmt\TryCatch::class => 'stmts',
        Stmt\Finally_::class => 'stmts',
        Stmt\Switch_::class => 'cases',
        Stmt\Declare_::class => 'stmts',
        Stmt\Block::class => 'stmts',
    ];

    /**
     * Pure second traversal of the existing AST; all body-bearing functions
     * remain in the inventory. Returns identities keyed by
     * `spl_object_id($node)` of each function node.
     *
     * @param list<array{node: Node, kind: string}> $functions
     * @return array<int, ScopedIdentity>
     */
    public static function collectFunctionIdentities(SourceFile $sourceFile, array $functions): array
    {
        $facts = [];
        foreach ($functions as $fn) {
            $facts[spl_object_id($fn['node'])] = $fn;
        }
        $root = new IdentityScope(null, null, null);
        /** @var array<int, IdentityScope> $scopes */
        $scopes = [];

        $stack = [];
        for ($i = count($sourceFile->statements) - 1; $i >= 0; $i--) {
            $stack[] = [$sourceFile->statements[$i], $root];
        }
        while ($stack !== []) {
            [$node, $parent] = array_pop($stack);
            $id = spl_object_id($node);
            $fn = $facts[$id] ?? null;
            $description = $fn === null ? self::containerScope($node) : self::functionScope($fn['node'], $fn['kind']);
            $scope = $description === null ? $parent : self::addScope($parent, $description);
            if ($fn !== null) {
                $scopes[$id] = $scope;
            }
            self::pushChildren($stack, $node, $scope);
        }

        $identities = [];
        foreach ($scopes as $id => $scope) {
            $identities[$id] = self::resolveIdentity($scope);
        }

        return $identities;
    }

    /**
     * Push `$node`'s children onto the traversal stack (reversed, so they pop
     * in document order) with the scope each one is entered under: the
     * node's own scope, or a fresh `block-scope` for every child of its
     * block sub-node ({@see self::BLOCK_SUBNODES}).
     *
     * @param list<array{Node, IdentityScope}> $stack
     */
    private static function pushChildren(array &$stack, Node $node, IdentityScope $scope): void
    {
        $blockSubNode = self::BLOCK_SUBNODES[$node::class] ?? null;
        $children = Ast::children($node);
        for ($i = count($children) - 1; $i >= 0; $i--) {
            [$name, $child] = $children[$i];
            $childParent = $name === $blockSubNode
                ? self::addScope($scope, ['reason' => 'block-scope'])
                : $scope;
            $stack[] = [$child, $childParent];
        }
    }

    /**
     * @return array{component?: array{kind: string, name: string, member: string}, reason?: string}
     */
    private static function functionScope(Node $node, string $kind): array
    {
        if ($node instanceof ClassMethod) {
            if ($kind === 'constructor') {
                return ['component' => ['kind' => $kind, 'name' => $node->name->toString(), 'member' => 'instance']];
            }

            return ['component' => [
                'kind' => $kind,
                'name' => $node->name->toString(),
                'member' => $node->isStatic() ? 'static' : 'instance',
            ]];
        }
        if ($node instanceof Function_) {
            return ['component' => ['kind' => $kind, 'name' => $node->name->toString(), 'member' => 'none']];
        }
        if ($node instanceof PropertyHook) {
            $property = Ast::hookPropertyName($node);

            return $property === null
                ? ['reason' => 'anonymous']
                : ['component' => ['kind' => $kind, 'name' => $property, 'member' => 'instance']];
        }
        if ($node instanceof Closure || $node instanceof ArrowFunction) {
            return self::namedScope($kind, self::binding($node), 'anonymous');
        }

        throw new LogicException('not a function-like node: ' . $node::class);
    }

    /**
     * @return array{component?: array{kind: string, name: string, member: string}, reason?: string}|null
     */
    private static function containerScope(Node $node): ?array
    {
        if ($node instanceof ClassLike) {
            if ($node->name !== null) {
                return ['component' => ['kind' => 'class', 'name' => $node->name->toString(), 'member' => 'none']];
            }
            $new = Ast::parentOf($node);

            return self::namedScope('class', $new instanceof New_ ? self::binding($new) : null, 'unnamed-scope');
        }
        if ($node instanceof Namespace_) {
            return $node->name === null
                ? null
                : ['component' => ['kind' => 'namespace', 'name' => $node->name->toString(), 'member' => 'none']];
        }
        if (in_array($node::class, self::BLOCK_NODES, true)) {
            return ['reason' => 'block-scope'];
        }

        return null;
    }

    /**
     * @param array{name: string, member: string}|array{reason: string}|null $binding
     * @return array{component?: array{kind: string, name: string, member: string}, reason?: string}
     */
    private static function namedScope(string $kind, ?array $binding, string $missing): array
    {
        if ($binding === null) {
            return ['reason' => $missing];
        }
        if (isset($binding['reason'])) {
            return ['reason' => $binding['reason']];
        }

        return ['component' => ['kind' => $kind, 'name' => $binding['name'], 'member' => $binding['member']]];
    }

    /**
     * Direct binding of an expression (closure, arrow function, `new class`):
     * see the class docblock. `null` when the expression is not directly bound.
     *
     * @return array{name: string, member: string}|array{reason: string}|null
     */
    private static function binding(Node $node): ?array
    {
        $parent = Ast::parentOf($node);
        if ($parent instanceof Assign && $parent->expr === $node) {
            return self::assignmentTarget($parent->var);
        }
        if ($parent instanceof StaticVar && $parent->default === $node) {
            return is_string($parent->var->name)
                ? ['name' => $parent->var->name, 'member' => 'none']
                : ['reason' => 'computed-name'];
        }
        if ($parent instanceof PropertyItem && $parent->default === $node) {
            $property = Ast::parentOf($parent);
            $static = $property instanceof Property && ($property->flags & Modifiers::STATIC) !== 0;

            return ['name' => $parent->name->toString(), 'member' => $static ? 'static' : 'instance'];
        }

        return null;
    }

    /**
     * @return array{name: string, member: string}|array{reason: string}|null
     */
    private static function assignmentTarget(Node $target): ?array
    {
        if ($target instanceof Variable) {
            return is_string($target->name)
                ? ['name' => $target->name, 'member' => 'none']
                : ['reason' => 'computed-name'];
        }
        if ($target instanceof PropertyFetch) {
            return self::thisPropertyTarget($target);
        }
        if ($target instanceof StaticPropertyFetch) {
            return self::ownStaticPropertyTarget($target);
        }

        return null;
    }

    /**
     * `$this->prop = …` binds `prop` (member `instance`); any other object is not a binding.
     *
     * @return array{name: string, member: string}|array{reason: string}|null
     */
    private static function thisPropertyTarget(PropertyFetch $target): ?array
    {
        if (!$target->var instanceof Variable || $target->var->name !== 'this') {
            return null;
        }

        return $target->name instanceof Identifier
            ? ['name' => $target->name->toString(), 'member' => 'instance']
            : ['reason' => 'computed-name'];
    }

    /**
     * `self::$prop = …` / `static::$prop = …` binds `prop` (member `static`); any other class is not a binding.
     *
     * @return array{name: string, member: string}|array{reason: string}|null
     */
    private static function ownStaticPropertyTarget(StaticPropertyFetch $target): ?array
    {
        if (!$target->class instanceof Name || !in_array($target->class->toLowerString(), ['self', 'static'], true)) {
            return null;
        }

        return $target->name instanceof VarLikeIdentifier
            ? ['name' => $target->name->toString(), 'member' => 'static']
            : ['reason' => 'computed-name'];
    }

    /**
     * Register all siblings before resolving ancestry, so collisions taint descendants too.
     *
     * @param array{component?: array{kind: string, name: string, member: string}, reason?: string} $description
     */
    private static function addScope(IdentityScope $parent, array $description): IdentityScope
    {
        $scope = new IdentityScope($parent, $description['component'] ?? null, $description['reason'] ?? null);
        if ($scope->component !== null) {
            $key = json_encode([$scope->component['kind'], $scope->component['name'], $scope->component['member']]);
            $parent->children[$key][] = $scope;
            $peers = $parent->children[$key];
            if (count($peers) > 1) {
                $scope->reason = 'duplicate';
                $peers[0]->reason = 'duplicate';
            }
        }

        return $scope;
    }

    /**
     * @return ScopedIdentity
     */
    private static function resolveIdentity(IdentityScope $scope): array
    {
        $ancestry = [];
        for ($current = $scope; $current->parent !== null; $current = $current->parent) {
            $ancestry[] = $current;
        }
        $ancestry = array_reverse($ancestry);
        foreach ($ancestry as $entry) {
            if ($entry->reason !== null) {
                return ['version' => self::HOTSPOT_IDENTITY_VERSION, 'state' => 'ambiguous', 'reason' => $entry->reason];
            }
        }
        $components = [];
        foreach ($ancestry as $entry) {
            if ($entry->component !== null) {
                $components[] = $entry->component;
            }
        }
        $component = array_pop($components);
        if ($component === null || in_array($component['kind'], ['class', 'object', 'namespace'], true)) {
            throw new LogicException('function identity requires a function scope');
        }

        return [
            'version' => self::HOTSPOT_IDENTITY_VERSION,
            'state' => 'identified',
            'scopes' => $components,
            'function' => $component,
        ];
    }
}
