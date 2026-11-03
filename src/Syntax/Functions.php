<?php

declare(strict_types=1);

namespace Trellis\Syntax;

use LogicException;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\StaticVar;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Interface_;

/**
 * Port of src/syntax/functions.ts (SPEC §5.1; conventions §6.2).
 *
 * Function inventory over one shared parse.
 *
 * Inventoried: named functions (`Stmt\Function_`), methods with a body
 * (`Stmt\ClassMethod`, `__construct` as `constructor`), closures
 * (`Expr\Closure`), arrow functions (`Expr\ArrowFunction`) and property hook
 * bodies (`PropertyHook`, PHP 8.4: `get` → `get-accessor`, `set` →
 * `set-accessor`) — each exactly once, in pre-order (a function always
 * precedes its nested functions in the result). Methods of anonymous classes
 * are entries.
 *
 * **Nesting / attribution rule** (binding, SPEC §5.1): every function is
 * attributed to its innermost enclosing function via `depth`/`parentIndex`,
 * and a nested function's body is *never* part of the parent's measurable
 * subtree. Analyzers enforce this mechanically by walking parents with
 * {@see self::walkOwnNodes()}, which descends everywhere except into nested
 * function-likes — those are yielded once, as opaque leaves.
 *
 * **Bodiless rule** (peer of upstream's overload rule): a function-like node
 * without a body (an abstract method, a bodiless property hook) is not an
 * inventory entry. Signatures are counted per *container child list* (a
 * file's statements, a class's members, …): each same-named signature bumps
 * the count the following implementation records in `overloadSignatures`,
 * and every signature also bumps the file-level `signatureCount`. Interface
 * methods are types, not callable implementations: ignored entirely (not
 * counted), like upstream's interface members.
 *
 * All walks use explicit stacks, so pathologically deep ASTs cannot exhaust
 * the call stack (or Xdebug's nesting limit).
 *
 * @phpstan-type InventoryFact array{kind: string, name: string, nameOrigin: 'declared'|'contextual'|'anonymous', node: Function_|ClassMethod|Closure|ArrowFunction|PropertyHook, range: array{start: array{line: int, column: int}, end: array{line: int, column: int}}, bodyRange: array{start: array{line: int, column: int}, end: array{line: int, column: int}}, depth: int, parentIndex: int|null, overloadSignatures: int}
 */
final class Functions
{
    /**
     * The inventory kind of a function-like node, `null` for any other node
     * (and for a property hook other than `get`/`set`, which PHP rejects).
     */
    public static function kindOf(Node $node): ?string
    {
        return match (true) {
            $node instanceof Function_ => 'function-declaration',
            $node instanceof ClassMethod => $node->name->toLowerString() === '__construct' ? 'constructor' : 'method',
            $node instanceof Closure => 'function-expression',
            $node instanceof ArrowFunction => 'arrow-function',
            $node instanceof PropertyHook => match ($node->name->toLowerString()) {
                'get' => 'get-accessor',
                'set' => 'set-accessor',
                default => null,
            },
            default => null,
        };
    }

    /**
     * Inventory every body-bearing function in `$sourceFile` (see the class
     * docblock for the nesting and bodiless rules). Runs over the shared
     * parse — it never re-reads or re-parses the file. Peer of upstream's
     * `FileFunctions` result.
     *
     * @return array{functions: list<FunctionFacts>, signatureCount: int}
     */
    public static function collectFunctions(SourceFile $sourceFile): array
    {
        ['facts' => $facts, 'signatureCount' => $signatures] = self::inventoryFacts($sourceFile);

        return ['functions' => self::withIdentities($sourceFile, $facts), 'signatureCount' => $signatures];
    }

    /**
     * The pre-order inventory walk: one fact per body-bearing function, plus
     * the file's bodiless-signature count (see the class docblock for the
     * nesting and bodiless rules).
     *
     * @return array{facts: list<InventoryFact>, signatureCount: int}
     */
    private static function inventoryFacts(SourceFile $sourceFile): array
    {
        /** @var list<InventoryFact> $facts */
        $facts = [];
        $enclosing = [];
        $signatures = 0;

        // Frames over child lists: each child list gets a fresh `pending`
        // map, so a class's signatures never mix with the enclosing scope's.
        $frames = [['children' => $sourceFile->statements, 'index' => 0, 'pending' => [], 'opened' => false]];
        while ($frames !== []) {
            $top = count($frames) - 1;
            $frame = $frames[$top];
            if ($frame['index'] >= count($frame['children'])) {
                if ($frame['opened']) {
                    array_pop($enclosing);
                }
                array_pop($frames);
                continue;
            }
            $child = $frame['children'][$frame['index']];
            $frames[$top]['index']++;

            $kind = self::inventoryKind($child);
            if ($kind === null) {
                $frames[] = ['children' => self::childNodes($child), 'index' => 0, 'pending' => [], 'opened' => false];
                continue;
            }
            /** @var Function_|ClassMethod|Closure|ArrowFunction|PropertyHook $child inventoryKind() is non-null only for these */
            if (!self::hasBody($child)) {
                // Bodiless abstract method / hook signature — never inventoried.
                $signatures++;
                $key = self::nameOf($child)['name'];
                $frames[$top]['pending'][$key] = ($frames[$top]['pending'][$key] ?? 0) + 1;
                continue;
            }
            $named = self::nameOf($child);
            $facts[] = [
                'kind' => $kind,
                'name' => $named['name'],
                'nameOrigin' => $named['nameOrigin'],
                'node' => $child,
                'range' => Parse::nodeRange($sourceFile, $child),
                'bodyRange' => self::bodyRange($sourceFile, $child),
                'depth' => count($enclosing),
                'parentIndex' => $enclosing === [] ? null : $enclosing[count($enclosing) - 1],
                'overloadSignatures' => $frames[$top]['pending'][$named['name']] ?? 0,
            ];
            $enclosing[] = count($facts) - 1;
            $frames[] = ['children' => self::childNodes($child), 'index' => 0, 'pending' => [], 'opened' => true];
        }

        return ['facts' => $facts, 'signatureCount' => $signatures];
    }

    /**
     * Attach each fact's scoped identity ({@see Identity}) and freeze it as
     * a {@see FunctionFacts}, keeping inventory order.
     *
     * @param list<InventoryFact> $facts
     * @return list<FunctionFacts>
     */
    private static function withIdentities(SourceFile $sourceFile, array $facts): array
    {
        $identities = Identity::collectFunctionIdentities($sourceFile, $facts);
        $functions = [];
        foreach ($facts as $fact) {
            $identity = $identities[spl_object_id($fact['node'])] ?? null;
            if ($identity === null) {
                throw new LogicException('inventoried function lacks identity');
            }
            $functions[] = new FunctionFacts(
                identity: $identity,
                kind: $fact['kind'],
                name: $fact['name'],
                nameOrigin: $fact['nameOrigin'],
                node: $fact['node'],
                range: $fact['range'],
                bodyRange: $fact['bodyRange'],
                depth: $fact['depth'],
                parentIndex: $fact['parentIndex'],
                overloadSignatures: $fact['overloadSignatures'],
            );
        }

        return $functions;
    }

    /**
     * Call `$visit($node)` for every node in `$fn`'s **own** subtree: the
     * function node itself and everything inside it, in pre-order (document
     * order), except that a nested function-like node (any php-parser
     * `FunctionLike`, with or without a body) is yielded once and *not*
     * descended into. This is the mechanical form of the attribution rule — a
     * parent's analyzer can never accidentally absorb a nested function's
     * branches (SPEC §5.1). Anonymous classes are descended (their methods
     * are the opaque leaves). Only `Node` instances are visited; nodes carry
     * their `parent` attribute for upward walks.
     *
     * @param callable(Node): void $visit
     */
    public static function walkOwnNodes(FunctionFacts $fn, callable $visit): void
    {
        $stack = [$fn->node];
        while ($stack !== []) {
            $node = array_pop($stack);
            $visit($node);
            if ($node !== $fn->node && Ast::isFunctionLike($node)) {
                continue;
            }
            $children = Ast::children($node);
            for ($i = count($children) - 1; $i >= 0; $i--) {
                $stack[] = $children[$i][1];
            }
        }
    }

    /** {@see self::kindOf()}, except interface methods are not inventory candidates at all. */
    private static function inventoryKind(Node $node): ?string
    {
        if ($node instanceof ClassMethod && Ast::parentOf($node) instanceof Interface_) {
            return null;
        }

        return self::kindOf($node);
    }

    private static function hasBody(Node $node): bool
    {
        return match (true) {
            $node instanceof ClassMethod => $node->stmts !== null,
            $node instanceof PropertyHook => $node->body !== null,
            default => true,
        };
    }

    /** @return list<Node> */
    private static function childNodes(Node $node): array
    {
        return array_map(static fn(array $pair): Node => $pair[1], Ast::children($node));
    }

    /**
     * Name + origin for one function-like, per the documented naming rule.
     *
     * @return array{name: string, nameOrigin: 'declared'|'contextual'|'anonymous'}
     */
    private static function nameOf(Node $fn): array
    {
        if ($fn instanceof Function_ || $fn instanceof ClassMethod) {
            return ['name' => $fn->name->toString(), 'nameOrigin' => 'declared'];
        }
        if ($fn instanceof PropertyHook) {
            $property = Ast::hookPropertyName($fn);

            return $property === null
                ? ['name' => '(anonymous)', 'nameOrigin' => 'anonymous']
                : ['name' => $property, 'nameOrigin' => 'declared'];
        }
        $contextual = self::contextualName($fn);

        return $contextual === null
            ? ['name' => '(anonymous)', 'nameOrigin' => 'anonymous']
            : ['name' => $contextual, 'nameOrigin' => 'contextual'];
    }

    /**
     * Contextual name for a closure/arrow function — the peer of upstream's
     * variable-declarator name: the plain variable it is directly assigned to
     * (`$name = fn …`) or the `static $name = …` it initializes, without `$`.
     */
    private static function contextualName(Node $fn): ?string
    {
        $parent = Ast::parentOf($fn);
        if ($parent instanceof Assign && $parent->expr === $fn
            && $parent->var instanceof Variable && is_string($parent->var->name)) {
            return $parent->var->name;
        }
        if ($parent instanceof StaticVar && $parent->default === $fn && is_string($parent->var->name)) {
            return $parent->var->name;
        }

        return null;
    }

    /**
     * Body-only range: for an arrow function or a short (`=>`) hook its
     * expression; otherwise from the `{` that follows the signature
     * (attributes, name, parameters, `use` list, return type) through the
     * node's closing `}`.
     *
     * @return array{start: array{line: int, column: int}, end: array{line: int, column: int}}
     */
    private static function bodyRange(SourceFile $sourceFile, Node $fn): array
    {
        if ($fn instanceof ArrowFunction) {
            return Parse::nodeRange($sourceFile, $fn->expr);
        }
        if ($fn instanceof PropertyHook && $fn->body instanceof Node\Expr) {
            return Parse::nodeRange($sourceFile, $fn->body);
        }
        $after = $fn->getStartTokenPos();
        foreach (Ast::children($fn) as [$name, $child]) {
            if ($name !== 'stmts' && $name !== 'body') {
                $after = max($after, $child->getEndTokenPos());
            }
        }
        $end = $fn->getEndTokenPos();
        $tokens = $sourceFile->tokens;
        for ($i = $after + 1; $i <= $end && isset($tokens[$i]); $i++) {
            if ($tokens[$i]->text === '{') {
                return Parse::rangeAt($sourceFile, $tokens[$i]->pos, $fn->getEndFilePos() + 1);
            }
        }

        return Parse::nodeRange($sourceFile, $fn);
    }
}
