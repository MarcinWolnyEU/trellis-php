<?php

declare(strict_types=1);

namespace Trellis\Syntax;

use PhpParser\Node;

/**
 * Port of the `FunctionFacts` interface of src/syntax/types.ts (SPEC §5.1).
 *
 * One function-like node **with a body** in the inventory. Bodiless nodes
 * (abstract methods, interface methods, bodiless property hooks) never
 * appear here — see {@see Types}. `$node` is the live AST node in the file's
 * shared {@see SourceFile::$statements}, so analyzers walk the same parse
 * instead of re-parsing.
 */
final readonly class FunctionFacts
{
    /**
     * @param array{version: string, state: 'identified', scopes: list<array{kind: string, name: string, member: string}>, function: array{kind: string, name: string, member: string}}|array{version: string, state: 'ambiguous', reason: string} $identity
     *        scoped identity (hotspot identity v1 without `sourceSet` — the consumer adds the file's set)
     * @param string $kind one of {@see Types::FUNCTION_KINDS}
     * @param string $name display name per the naming rule: the declared name for functions/methods
     *        (`__construct` for constructors); the property name for property hooks; for closures and
     *        arrow functions the contextual variable name (`$name = fn …` → `name`); otherwise `(anonymous)`
     * @param 'declared'|'contextual'|'anonymous' $nameOrigin where {@see $name} came from (traceability)
     * @param Node\Stmt\Function_|Node\Stmt\ClassMethod|Node\Expr\Closure|Node\Expr\ArrowFunction|Node\PropertyHook $node
     *        the function-like AST node inside the shared parse
     * @param array{start: array{line: int, column: int}, end: array{line: int, column: int}} $range
     *        whole-node range (attributes/modifiers through closing brace), 1-based
     * @param array{start: array{line: int, column: int}, end: array{line: int, column: int}} $bodyRange
     *        body-only range: `{` through `}`; for an arrow function or a short (`=>`) hook, the expression
     * @param int $depth number of enclosing inventoried functions; `0` for top-level functions
     * @param int|null $parentIndex index into the file's `functions` list of the directly enclosing function
     * @param int $overloadSignatures bodiless same-named signatures in the same child list (0 in valid PHP)
     */
    public function __construct(
        public array $identity,
        public string $kind,
        public string $name,
        public string $nameOrigin,
        public Node $node,
        public array $range,
        public array $bodyRange,
        public int $depth,
        public ?int $parentIndex,
        public int $overloadSignatures,
    ) {}
}
