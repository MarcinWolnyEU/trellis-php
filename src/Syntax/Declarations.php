<?php

declare(strict_types=1);

namespace Trellis\Syntax;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;

/**
 * Declared namespaces and symbols of one parsed file (no upstream peer:
 * TypeScript modules are addressed by path; PHP code is addressed by
 * fully-qualified symbol names — conventions §6.5). This is the per-file
 * input of the dependency graph's global symbol table (FQCN → declaring
 * file); it reads the shared AST only.
 *
 * - `namespaces`: every `namespace` statement's name, distinct, in source
 *   order (`''` for an unnamed `namespace { }` block); a file without any
 *   namespace statement is `['']` (global code).
 * - `symbols`: every declaration anywhere in the file — including
 *   conditional declarations and declarations nested in function bodies,
 *   which PHP registers globally — in source order:
 *   `class` / `interface` / `trait` / `enum` (anonymous classes excluded),
 *   `function` (named functions; not methods), `const` (`const X = …;`
 *   statements, and `define('X', …)` with a literal name). Names are fully
 *   qualified without a leading `\` (`App\Http\Kernel`).
 */
final class Declarations
{
    private const CLASS_KINDS = [
        Stmt\Class_::class => 'class',
        Stmt\Interface_::class => 'interface',
        Stmt\Trait_::class => 'trait',
        Stmt\Enum_::class => 'enum',
    ];

    /**
     * @return array{namespaces: list<string>, symbols: list<array{kind: string, name: string, range: array{start: array{line: int, column: int}, end: array{line: int, column: int}}}>}
     */
    public static function collectDeclarations(SourceFile $sourceFile): array
    {
        $namespaces = [];
        $symbols = [];
        $stack = array_reverse($sourceFile->statements);
        while ($stack !== []) {
            $node = array_pop($stack);
            if ($node instanceof Stmt\Namespace_) {
                $namespaces[$node->name?->toString() ?? ''] = true;
            } else {
                self::collectSymbols($sourceFile, $node, $symbols);
            }
            $children = Ast::children($node);
            for ($i = count($children) - 1; $i >= 0; $i--) {
                $stack[] = $children[$i][1];
            }
        }

        return [
            'namespaces' => $namespaces === [] ? [''] : array_map('strval', array_keys($namespaces)),
            'symbols' => $symbols,
        ];
    }

    /**
     * Append the symbols `$node` itself declares (a named class-like, a
     * function, the constants of a `const` statement, a literal `define()`).
     *
     * @param list<array{kind: string, name: string, range: array{start: array{line: int, column: int}, end: array{line: int, column: int}}}> $symbols
     */
    private static function collectSymbols(SourceFile $sourceFile, Node $node, array &$symbols): void
    {
        if ($node instanceof Stmt\ClassLike && $node->name !== null && isset(self::CLASS_KINDS[$node::class])) {
            $symbols[] = self::symbol($sourceFile, self::CLASS_KINDS[$node::class], self::declaredName($node, $node->name->toString()), $node);
        } elseif ($node instanceof Stmt\Function_) {
            $symbols[] = self::symbol($sourceFile, 'function', self::declaredName($node, $node->name->toString()), $node);
        } elseif ($node instanceof Stmt\Const_) {
            foreach ($node->consts as $const) {
                $symbols[] = self::symbol($sourceFile, 'const', self::declaredName($const, $const->name->toString()), $const);
            }
        } elseif ($node instanceof FuncCall) {
            $defined = self::definedConstant($node);
            if ($defined !== null) {
                $symbols[] = self::symbol($sourceFile, 'const', $defined, $node);
            }
        }
    }

    /** The `namespacedName` property `NameResolver` sets on class-likes, functions and constants. */
    private static function declaredName(Stmt\ClassLike|Stmt\Function_|Node\Const_ $node, string $fallback): string
    {
        return $node->namespacedName instanceof Name ? $node->namespacedName->toString() : $fallback;
    }

    /** The literal constant name of a `define('Name', …)` call, else null. */
    private static function definedConstant(FuncCall $call): ?string
    {
        if (!$call->name instanceof Name || $call->name->toLowerString() !== 'define') {
            return null;
        }
        $first = $call->args[0] ?? null;
        if (!$first instanceof Arg || !$first->value instanceof String_) {
            return null;
        }
        $name = ltrim($first->value->value, '\\');

        return $name === '' ? null : $name;
    }

    /**
     * @return array{kind: string, name: string, range: array{start: array{line: int, column: int}, end: array{line: int, column: int}}}
     */
    private static function symbol(SourceFile $sourceFile, string $kind, string $name, Node $node): array
    {
        return ['kind' => $kind, 'name' => $name, 'range' => Parse::nodeRange($sourceFile, $node)];
    }
}
