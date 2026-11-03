<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp\Mul;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\While_;
use PhpParser\NodeFinder;
use Trellis\Syntax\Ast;
use Trellis\Syntax\FunctionFacts;
use Trellis\Syntax\Functions;
use Trellis\Syntax\Parse;

/**
 * Inventory `$text` (parsed as `a.php`) and return the function facts.
 *
 * @return array{functions: list<FunctionFacts>, signatureCount: int}
 */
function syntaxInventoryOf(string $text): array
{
    return Functions::collectFunctions(Parse::parseSource('a.php', $text)->sourceFile);
}

/**
 * Compact `kind:name` projection for readable assertions.
 *
 * @param list<FunctionFacts> $functions
 * @return list<string>
 */
function syntaxKindsAndNames(array $functions): array
{
    return array_map(static fn(FunctionFacts $fn): string => $fn->kind . ':' . $fn->name, $functions);
}

/** Count nodes of `$class` in `$fn`'s own subtree. */
function syntaxCountOwn(FunctionFacts $fn, string $class): int
{
    $count = 0;
    Functions::walkOwnNodes($fn, function (Node $node) use ($class, &$count): void {
        if ($node instanceof $class) {
            $count++;
        }
    });

    return $count;
}

describe('collectFunctions kinds', function () {
    test('inventories functions, closures, arrows, methods, constructors and property hooks', function () {
        ['functions' => $functions, 'signatureCount' => $signatures] = syntaxInventoryOf(implode("\n", [
            '<?php',
            'function declared(int $a) { return $a; }',
            '$arrow = fn (int $x) => $x * 2;',
            '$namedExpr = function () { return 1; };',
            'class Greeter {',
            "\tpublic function __construct(private string \$name) {}",
            "\tpublic string \$display { get { return \$this->name; } set(string \$v) { \$this->name = \$v; } }",
            "\tpublic function greet(): string { return 'hi ' . \$this->name; }",
            '}',
            '',
        ]));
        expect(syntaxKindsAndNames($functions))->toBe([
            'function-declaration:declared',
            'arrow-function:arrow',
            'function-expression:namedExpr',
            'constructor:__construct',
            'get-accessor:display',
            'set-accessor:display',
            'method:greet',
        ])->and($signatures)->toBe(0);
        foreach ($functions as $fn) {
            expect($fn->depth)->toBe(0)->and($fn->parentIndex)->toBeNull();
        }
    });

    test('inventories anonymous-class methods and hooks with their declared names', function () {
        ['functions' => $functions] = syntaxInventoryOf(
            "<?php\n\$o = new class { public function run() { return 1; } public int \$v { get { return 2; } set(int \$x) {} } };\n",
        );
        expect(syntaxKindsAndNames($functions))->toBe(['method:run', 'get-accessor:v', 'set-accessor:v']);
    });

    test('inventories enum and trait methods; a hook on a promoted parameter nests in the constructor', function () {
        ['functions' => $functions] = syntaxInventoryOf(implode("\n", [
            '<?php',
            'enum Suit { case Hearts; public function label(): string { return "h"; } }',
            'trait Greets { public function hello() {} }',
            'class P { public function __construct(public string $x { get => strtoupper($this->x); }) {} }',
        ]));
        expect(syntaxKindsAndNames($functions))->toBe(['method:label', 'method:hello', 'constructor:__construct', 'get-accessor:x'])
            ->and($functions[3]->depth)->toBe(1)
            ->and($functions[3]->parentIndex)->toBe(2);
    });
});

describe('collectFunctions naming rule', function () {
    test('names anonymous callbacks from context or marks them anonymous', function () {
        ['functions' => $functions] = syntaxInventoryOf(implode("\n", [
            '<?php',
            '$fromVar = function () { return 1; };',
            '$handler = fn () => 2;',
            'array_map(function ($i) { touch($i); }, $items);',
            "\$button->on('click', fn () => fire());",
            'return function () { return 3; };',
            '',
        ]));
        expect(syntaxKindsAndNames($functions))->toBe([
            'function-expression:fromVar',
            'arrow-function:handler',
            'function-expression:(anonymous)',
            'arrow-function:(anonymous)',
            'function-expression:(anonymous)',
        ])->and(array_map(fn(FunctionFacts $fn) => $fn->nameOrigin, $functions))->toBe([
            'contextual',
            'contextual',
            'anonymous',
            'anonymous',
            'anonymous',
        ]);
    });

    test('takes contextual names from static variables but not from property assignments', function () {
        ['functions' => $functions] = syntaxInventoryOf(
            "<?php\nfunction f() { static \$memo = fn () => 1; \$this->handler = fn () => 2; }\n",
        );
        expect(syntaxKindsAndNames($functions))->toBe([
            'function-declaration:f',
            'arrow-function:memo',
            'arrow-function:(anonymous)',
        ]);
    });
});

describe('collectFunctions bodiless rule', function () {
    test('never inventories signatures and attaches their count to the same-named implementation', function () {
        ['functions' => $functions, 'signatureCount' => $signatures] = syntaxInventoryOf(implode("\n", [
            '<?php',
            'abstract class Base {',
            "\tabstract public function render(string \$a): void;",
            "\tabstract public function render(int \$a): void;",
            "\tpublic function render(mixed \$a): void {}",
            "\tabstract public function ambient(int \$x): void;",
            '}',
            '',
        ]));
        expect(syntaxKindsAndNames($functions))->toBe(['method:render'])
            ->and($functions[0]->overloadSignatures)->toBe(2)
            ->and($signatures)->toBe(3);
    });

    test('counts signatures per class, including bodiless property hooks', function () {
        ['functions' => $functions, 'signatureCount' => $signatures] = syntaxInventoryOf(implode("\n", [
            '<?php',
            'abstract class A {',
            "\tabstract public function render(): void;",
            "\tabstract public int \$area { get; }",
            '}',
            'class B { public function render(): void {} }',
            '',
        ]));
        expect(syntaxKindsAndNames($functions))->toBe(['method:render'])
            ->and($functions[0]->overloadSignatures)->toBe(0)
            ->and($signatures)->toBe(2);
    });

    test('ignores interface methods entirely — they are types, not implementations', function () {
        ['functions' => $functions, 'signatureCount' => $signatures] = syntaxInventoryOf(
            "<?php\ninterface Shape {\n\tpublic function area(): int;\n}\nclass C implements Shape {\n\tpublic function area(): int { return 1; }\n}\n",
        );
        expect(syntaxKindsAndNames($functions))->toBe(['method:area'])
            ->and($functions[0]->overloadSignatures)->toBe(0)
            ->and($signatures)->toBe(0);
    });
});

describe('collectFunctions nesting attribution', function () {
    test('attributes nested functions to their innermost enclosing function', function () {
        ['functions' => $functions] = syntaxInventoryOf(implode("\n", [
            '<?php',
            'function outer() {',
            "\tif (ready()) { warm(); }",
            "\tfunction inner() {",
            "\t\tif (cold()) { heat(); }",
            "\t}",
            "\treturn array_map(fn (\$n) => \$n + 1, [1]);",
            '}',
            '',
        ]));
        expect(syntaxKindsAndNames($functions))->toBe([
            'function-declaration:outer',
            'function-declaration:inner',
            'arrow-function:(anonymous)',
        ])->and(array_map(fn(FunctionFacts $fn) => $fn->depth, $functions))->toBe([0, 1, 1])
            ->and($functions[0]->parentIndex)->toBeNull()
            ->and($functions[1]->parentIndex)->toBe(0)
            ->and($functions[2]->parentIndex)->toBe(0);
    });

    test('nests closures inside methods of anonymous classes inside functions', function () {
        ['functions' => $functions] = syntaxInventoryOf(
            "<?php\nfunction make() { return new class { public function run() { return fn () => 1; } }; }\n",
        );
        expect(syntaxKindsAndNames($functions))->toBe(['function-declaration:make', 'method:run', 'arrow-function:(anonymous)'])
            ->and(array_map(fn(FunctionFacts $fn) => $fn->parentIndex, $functions))->toBe([null, 0, 1]);
    });
});

describe('walkOwnNodes', function () {
    test("keeps nested branches out of the parent's own subtree", function () {
        ['functions' => $functions] = syntaxInventoryOf(implode("\n", [
            '<?php',
            'function outer(bool $a, bool $b) {',
            "\tif (\$a) { one(); }",
            "\tfunction inner(bool \$c) {",
            "\t\tif (\$c) { two(); }",
            "\t}",
            "\twhile (\$b) { spin(); }",
            '}',
            '',
        ]));
        [$outer, $inner] = $functions;
        expect(syntaxCountOwn($outer, If_::class))->toBe(1)
            ->and(syntaxCountOwn($outer, While_::class))->toBe(1)
            ->and(syntaxCountOwn($inner, If_::class))->toBe(1);
    });

    test('yields a nested function once, as an opaque leaf', function () {
        ['functions' => $functions] = syntaxInventoryOf(
            "<?php\nfunction outer() {\n\tfunction inner() { return fn () => 1; }\n\treturn inner();\n}\n",
        );
        $seen = [];
        Functions::walkOwnNodes($functions[0], function (Node $node) use (&$seen): void {
            if (Ast::isFunctionLike($node)) {
                $seen[] = $node->getType();
            }
        });
        // outer itself + inner as a leaf; inner's arrow function is never reached.
        expect($seen)->toBe(['Stmt_Function', 'Stmt_Function']);
    });

    test('walks an arrow function down to its expression', function () {
        ['functions' => $functions] = syntaxInventoryOf("<?php\n\$double = fn (int \$n) => \$n * 2;\n");
        expect(syntaxCountOwn($functions[0], Mul::class))->toBe(1);
    });

    test('visits in document order with parent links available', function () {
        ['functions' => $functions] = syntaxInventoryOf("<?php\nfunction f() { a(); b(); }\n");
        $calls = [];
        Functions::walkOwnNodes($functions[0], function (Node $node) use (&$calls): void {
            if ($node instanceof Node\Expr\FuncCall) {
                $calls[] = $node->name->toString();
                expect(Ast::parentOf($node))->toBeInstanceOf(Node\Stmt\Expression::class);
            }
        });
        expect($calls)->toBe(['a', 'b']);
    });

    test('survives pathologically deep expressions without recursion', function () {
        $text = '<?php function deep() { return $a' . str_repeat(' . $a', 5000) . '; }';
        ['functions' => $functions] = syntaxInventoryOf($text);
        expect(syntaxCountOwn($functions[0], Node\Expr\BinaryOp\Concat::class))->toBe(5000);
    });
});

describe('collectFunctions ranges', function () {
    test('locates the whole node and the body with 1-based positions', function () {
        ['functions' => $functions] = syntaxInventoryOf("<?php\n\$x = 1;\nfunction f(int \$a) {\n\treturn \$a;\n}\n");
        expect($functions[0]->range)->toBe([
            'start' => ['line' => 3, 'column' => 1],
            'end' => ['line' => 5, 'column' => 2],
        ])->and($functions[0]->bodyRange)->toBe([
            'start' => ['line' => 3, 'column' => 20],
            'end' => ['line' => 5, 'column' => 2],
        ]);
    });

    test('starts the body after the use list and return type, and uses the expression of short bodies', function () {
        ['functions' => $functions] = syntaxInventoryOf(
            "<?php\n\$f = function (\$a) use (\$b): array { return []; };\nclass C { public int \$x { get => 1 + 2; } }\n",
        );
        expect($functions[0]->bodyRange['start'])->toBe(['line' => 2, 'column' => 36])
            ->and($functions[1]->bodyRange)->toBe([
                'start' => ['line' => 3, 'column' => 34],
                'end' => ['line' => 3, 'column' => 39],
            ]);
    });

    test('binds every entry to the shared parse', function () {
        $sourceFile = Parse::parseSource('a.php', "<?php\nfunction f() { return fn () => 1; }\n")->sourceFile;
        ['functions' => $functions] = Functions::collectFunctions($sourceFile);
        expect($functions)->toHaveCount(2);
        $all = (new NodeFinder())->find($sourceFile->statements, fn(Node $node) => true);
        foreach ($functions as $fn) {
            expect(in_array($fn->node, $all, true))->toBeTrue();
        }
    });
});
