<?php

declare(strict_types=1);

namespace Trellis\Metrics;

use PhpParser\Node;
use PhpParser\Node\Expr\AssignOp\Coalesce as CoalesceAssign;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Stmt\Case_;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Switch_;
use PhpParser\Node\Stmt\TryCatch;
use PhpParser\Node\Stmt\While_;
use Trellis\Syntax\Ast;
use Trellis\Syntax\FunctionFacts;
use Trellis\Syntax\Functions;

/**
 * Port of src/metrics/complexity.ts — per-function cyclomatic complexity and
 * maximum nesting depth (SPEC §5.1; PHP rules: conventions §6.3).
 *
 * **Cyclomatic complexity (CC)** — `CC = 1 + decisions`, where `decisions`
 * counts exactly these php-parser nodes in the function's **own** subtree
 * (this table replaces upstream's TypeScript `SyntaxKind` table):
 *
 * | Decision                                         | php-parser node                                  | Counts |
 * | ------------------------------------------------ | ------------------------------------------------ | ------ |
 * | `if`                                             | `Stmt\If_`                                       | +1     |
 * | `elseif` clause                                  | `Stmt\ElseIf_`                                   | +1     |
 * | `else if` (an `else` whose body is an `if`)      | the inner `Stmt\If_`                             | +1     |
 * | `for`, `foreach`, `while`, `do`                  | `Stmt\For_`, `Stmt\Foreach_`, `Stmt\While_`, `Stmt\Do_` | +1 |
 * | each non-default `case` clause                   | `Stmt\Case_` with a condition                    | +1     |
 * | each condition of a non-default `match` arm      | `MatchArm` with `conds` (`1, 2 => …` counts 2)   | +1 per condition |
 * | `catch` clause (a multi-type `catch (A \| B $e)` is one clause) | `Stmt\Catch_`                     | +1     |
 * | ternary `?:`, including short `?:`               | `Expr\Ternary`                                   | +1     |
 * | binary `&&`, `\|\|`, `and`, `or`, `??`           | `BinaryOp\BooleanAnd`, `BooleanOr`, `LogicalAnd`, `LogicalOr`, `Coalesce` | +1 per operator |
 * | null-coalescing assignment `??=`                 | `AssignOp\Coalesce`                              | +1     |
 * | each nullsafe operator `?->` (call and fetch)    | `Expr\NullsafeMethodCall`, `Expr\NullsafePropertyFetch` | +1 |
 *
 * Explicitly **not** counted: a plain `else` (`Stmt\Else_`), a `default:`
 * clause / `default =>` arm (the fall-through, not a branch), `xor`
 * (`LogicalXor` evaluates both operands — no short circuit), `finally`,
 * `break`/`continue`, `throw`, `goto`, `!`, and nullable *type* markers
 * (`?int` — a `NullableType`, never a nullsafe operator). An `elseif` chain is
 * one `If_` with `ElseIf_` clauses, so each link counts once; `else if` is an
 * `Else_` holding an `If_`, which also counts once per link; `$a && $b && $c`
 * is two `BooleanAnd` nodes and counts twice; `$a?->b?->c` has two `?->`
 * operators and counts twice. PHP has no `&&=`/`||=` (upstream counts them)
 * and no nullsafe array access (`?.[` upstream).
 *
 * **Attribution** (SPEC §5.1): nested function-likes (closures, arrow
 * functions, methods of anonymous classes, …) are walked as opaque leaves
 * ({@see Functions::walkOwnNodes()}), so a nested function's decisions are
 * attributed to the nested function alone and never fold into the parent's
 * CC. Bodiless signatures (abstract methods) are not inventory entries at all
 * (syntax layer), so they contribute nothing.
 *
 * **Maximum nesting depth** — the deepest control-structure nesting inside
 * the function's own subtree, where descending into an `if`, any loop
 * (`for`/`foreach`/`while`/`do`), a `switch`, a `match`, or a `try` adds one
 * level. `case`/`default` clauses, `match` arms, `catch`/`finally` clauses,
 * `else`, and blocks add **no** level of their own (a `catch` body sits at the
 * `try`'s level). `elseif` clauses are part of their `if` node, so an
 * `elseif` body sits at the same level as the `if` body; an `else if` chain
 * nests (the inner `if` is inside the outer `if`'s `else`), so each link adds
 * one level — exactly upstream's `else if`. Nested functions are opaque; a
 * nested function's own depth starts at 0.
 *
 * A node's level is the number of nesting-structure ancestors strictly
 * between it and the owning function; a nesting structure's interior is one
 * level deeper than the structure itself and counts even when it holds no
 * child node (`for (;;) {}` has depth 1 — upstream's walk visits the keyword
 * tokens inside every structure, php-parser's AST has none).
 */
final class Complexity
{
    /** Node classes that each contribute one CC decision (see the class table); `Case_`/`MatchArm` are conditional. */
    private const BRANCH_CLASSES = [
        If_::class => true,
        ElseIf_::class => true,
        For_::class => true,
        Foreach_::class => true,
        While_::class => true,
        Do_::class => true,
        Catch_::class => true,
        Ternary::class => true,
        // Short-circuit binary operators and `??=`: one decision per operator.
        BooleanAnd::class => true,
        BooleanOr::class => true,
        LogicalAnd::class => true,
        LogicalOr::class => true,
        Coalesce::class => true,
        CoalesceAssign::class => true,
        // Nullsafe operators (`?->`), the peer of upstream's `?.` token.
        NullsafeMethodCall::class => true,
        NullsafePropertyFetch::class => true,
    ];

    /**
     * Node classes whose interior adds one nesting level (see the class
     * docblock). Lookups are by exact class: php-parser never subclasses its
     * concrete node classes.
     */
    private const NESTING_CLASSES = [
        If_::class => true,
        For_::class => true,
        Foreach_::class => true,
        While_::class => true,
        Do_::class => true,
        Switch_::class => true,
        Match_::class => true,
        TryCatch::class => true,
    ];

    /**
     * Measure one inventoried function over the shared parse (see the class
     * docblock for the exact decision table and nesting rule). Pure: same
     * tree, same numbers. Peer of upstream's `FunctionComplexity`:
     * `cc` = 1 + decisions (minimum 1, even for an empty body); `maxNesting` =
     * deepest control-structure nesting (0 for a body with no control
     * structures).
     *
     * @return array{cc: int, maxNesting: int}
     */
    public static function measureFunctionComplexity(FunctionFacts $fn): array
    {
        $decisions = 0;
        $maxNesting = 0;
        /** @var array<int, int> $interior node id => level of that node's children */
        $interior = [];
        Functions::walkOwnNodes($fn, static function (Node $node) use ($fn, &$decisions, &$maxNesting, &$interior): void {
            $decisions += self::decisionsOf($node);
            if ($node === $fn->node) {
                $interior[spl_object_id($node)] = 0;

                return;
            }
            $level = self::nestingOf($node, $fn->node, $interior);
            if (self::addsNesting($node)) {
                $level++;
            }
            $interior[spl_object_id($node)] = $level;
            if ($level > $maxNesting) {
                $maxNesting = $level;
            }
        });

        return ['cc' => 1 + $decisions, 'maxNesting' => $maxNesting];
    }

    /** CC decisions contributed by one node (0 for non-decisions). */
    private static function decisionsOf(Node $node): int
    {
        if (isset(self::BRANCH_CLASSES[$node::class])) {
            return 1;
        }
        if ($node instanceof Case_) {
            return $node->cond === null ? 0 : 1;
        }
        if ($node instanceof MatchArm) {
            return $node->conds === null ? 0 : count($node->conds);
        }

        return 0;
    }

    private static function addsNesting(Node $node): bool
    {
        return isset(self::NESTING_CLASSES[$node::class]);
    }

    /**
     * Nesting level of `$node`: the count of nesting-structure ancestors
     * strictly between `$node` and the owning function `$stop` (exclusive).
     * The pre-order walk visits a parent before its children, so the parent's
     * interior level is normally memoized; the upward walk is the fallback.
     *
     * @param array<int, int> $interior
     */
    private static function nestingOf(Node $node, Node $stop, array $interior): int
    {
        $parent = Ast::parentOf($node);
        if ($parent !== null && isset($interior[spl_object_id($parent)])) {
            return $interior[spl_object_id($parent)];
        }
        $depth = 0;
        $current = $parent;
        while ($current !== null && $current !== $stop) {
            if (self::addsNesting($current)) {
                $depth++;
            }
            $current = Ast::parentOf($current);
        }

        return $depth;
    }
}
