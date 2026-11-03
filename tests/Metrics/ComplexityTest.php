<?php

declare(strict_types=1);

use Trellis\Metrics\Complexity;
use Trellis\Syntax\FunctionFacts;
use Trellis\Syntax\Functions;
use Trellis\Syntax\Parse;

/**
 * Parse `$source` and measure every inventoried function, in source order.
 *
 * @return list<array{name: string, cc: int, maxNesting: int}>
 */
function metricsCoreMeasure(string $source): array
{
    $parsed = Parse::parseSource('fixture.php', $source);
    expect($parsed->diagnostics)->toBe([]);

    return array_map(
        static fn(FunctionFacts $fn): array => ['name' => $fn->name] + Complexity::measureFunctionComplexity($fn),
        Functions::collectFunctions($parsed->sourceFile)['functions'],
    );
}

/**
 * Measure the single function in `$source`.
 *
 * @return array{name: string, cc: int, maxNesting: int}
 */
function metricsCoreMeasureOne(string $source): array
{
    $results = metricsCoreMeasure($source);
    expect($results)->toHaveCount(1);

    return $results[0];
}

/** Join PHP source lines with newlines. */
function metricsCorePhp(string ...$lines): string
{
    return implode("\n", ['<?php', ...$lines, '']);
}

describe('measureFunctionComplexity', function () {
    test('gives an empty function CC 1 and nesting 0', function () {
        expect(metricsCoreMeasureOne(metricsCorePhp('function f() {}')))->toBe(['name' => 'f', 'cc' => 1, 'maxNesting' => 0]);
    });

    test('counts each else-if link as one decision and nests else-if chains', function () {
        // Two If_ nodes (the second inside the first's Else_) → CC 3; the inner
        // if's body sits inside both ifs → depth 2 (upstream's `else if`).
        $result = metricsCoreMeasureOne(metricsCorePhp(
            'function f(int $a, int $b) {',
            "\tif (\$a > 0) {",
            "\t\treturn \$a;",
            "\t} else if (\$b > 0) {",
            "\t\treturn \$b;",
            "\t}",
            "\treturn 0;",
            '}',
        ));
        expect($result)->toBe(['name' => 'f', 'cc' => 3, 'maxNesting' => 2]);
    });

    test('counts each elseif clause once and keeps it at the if level', function () {
        // If_ + two ElseIf_ → CC 4; elseif bodies sit at the if's level → depth 1.
        $result = metricsCoreMeasureOne(metricsCorePhp(
            'function f(int $a, int $b) {',
            "\tif (\$a > 0) {",
            "\t\treturn \$a;",
            "\t} elseif (\$b > 0) {",
            "\t\treturn \$b;",
            "\t} elseif (\$b < 0) {",
            "\t\treturn -\$b;",
            "\t} else {",
            "\t\treturn 0;",
            "\t}",
            '}',
        ));
        expect($result)->toBe(['name' => 'f', 'cc' => 4, 'maxNesting' => 1]);
    });

    test('nests an if inside an elseif body one level under the if', function () {
        $result = metricsCoreMeasureOne(metricsCorePhp(
            'function f(int $a, int $b) {',
            "\tif (\$a > 0) {",
            "\t\treturn 1;",
            "\t} elseif (\$b > 0) {",
            "\t\tif (\$a < \$b) {",
            "\t\t\treturn 2;",
            "\t\t}",
            "\t}",
            "\treturn 0;",
            '}',
        ));
        expect($result)->toBe(['name' => 'f', 'cc' => 4, 'maxNesting' => 2]);
    });

    test('measures the alternative control syntax like the braced form', function () {
        $result = metricsCoreMeasureOne(metricsCorePhp(
            'function f(int $a) {',
            "\tif (\$a > 0):",
            "\t\techo 1;",
            "\telseif (\$a < 0):",
            "\t\techo 2;",
            "\telse:",
            "\t\techo 3;",
            "\tendif;",
            "\tforeach ([1] as \$x):",
            "\t\techo \$x;",
            "\tendforeach;",
            '}',
        ));
        expect($result)->toBe(['name' => 'f', 'cc' => 4, 'maxNesting' => 1]);
    });

    test('counts every loop kind once', function () {
        // for + foreach + foreach (key => value) + while + do = 5 decisions →
        // CC 6, each loop one level.
        $result = metricsCoreMeasureOne(metricsCorePhp(
            'function f(array $xs) {',
            "\tfor (\$i = 0; \$i < count(\$xs); \$i++) echo \$i;",
            "\tforeach (\$xs as \$k => \$v) echo \$k;",
            "\tforeach (\$xs as \$x) echo \$x;",
            "\twhile (count(\$xs) > 0) break;",
            "\tdo { break; } while (count(\$xs) > 0);",
            '}',
        ));
        expect($result)->toBe(['name' => 'f', 'cc' => 6, 'maxNesting' => 1]);
    });

    test('counts case clauses but not the default clause', function () {
        // Two cases → CC 3; case bodies sit one level under the switch.
        $result = metricsCoreMeasureOne(metricsCorePhp(
            'function f(int $x) {',
            "\tswitch (\$x) {",
            "\t\tcase 1:",
            "\t\t\treturn;",
            "\t\tcase 2:",
            "\t\t\treturn;",
            "\t\tdefault:",
            "\t\t\treturn;",
            "\t}",
            '}',
        ));
        expect($result)->toBe(['name' => 'f', 'cc' => 3, 'maxNesting' => 1]);
    });

    test('counts each condition of non-default match arms and nests the match', function () {
        // Arms `1, 2` (+2) and `3` (+1); `default` is free; plus the if (+1)
        // → CC 5. The match adds a level; nested inside the if → depth 2.
        $result = metricsCoreMeasureOne(metricsCorePhp(
            'function f(int $x) {',
            "\tif (\$x > 0) {",
            "\t\treturn match (\$x) {",
            "\t\t\t1, 2 => 'low',",
            "\t\t\t3 => 'three',",
            "\t\t\tdefault => 'other',",
            "\t\t};",
            "\t}",
            "\treturn '';",
            '}',
        ));
        expect($result)->toBe(['name' => 'f', 'cc' => 5, 'maxNesting' => 2]);
    });

    test('counts catch but not finally, and keeps handlers at the try level', function () {
        // One Catch_ → CC 2; try/catch/finally bodies all at depth 1.
        $result = metricsCoreMeasureOne(metricsCorePhp(
            'function f() {',
            "\ttry {",
            "\t\twork();",
            "\t} catch (Exception \$e) {",
            "\t\trecover(\$e);",
            "\t} finally {",
            "\t\tdone();",
            "\t}",
            '}',
        ));
        expect($result)->toBe(['name' => 'f', 'cc' => 2, 'maxNesting' => 1]);
    });

    test('counts every catch clause once, a multi-type catch included', function () {
        // catch (A | B) (+1) + catch (C) (+1) + the if (+1) → CC 4; an if in a
        // catch body is one level under the try → depth 2.
        $result = metricsCoreMeasureOne(metricsCorePhp(
            'function f() {',
            "\ttry {",
            "\t\twork();",
            "\t} catch (LogicException | RuntimeException \$e) {",
            "\t\tif (\$e->getCode() > 0) {",
            "\t\t\trecover(\$e);",
            "\t\t}",
            "\t} catch (Throwable) {",
            "\t\tthrow new Exception();",
            "\t}",
            '}',
        ));
        expect($result)->toBe(['name' => 'f', 'cc' => 4, 'maxNesting' => 2]);
    });

    test('counts conditional expressions and logical operators per operator', function () {
        // ternary + (&& + ternary) + (?? + || + ||) = 6 decisions → CC 7; no nesting.
        $result = metricsCoreMeasureOne(metricsCorePhp(
            'function f(int $a, int $b, ?int $c) {',
            "\t\$t = \$a > 0 ? \$a : \$b;",
            "\t\$u = \$a > 0 && \$b > 0 ? 1 : 0;",
            "\t\$v = (\$c ?? 0) || \$t || \$u;",
            "\treturn \$v;",
            '}',
        ));
        expect($result)->toBe(['name' => 'f', 'cc' => 7, 'maxNesting' => 0]);
    });

    test('counts a && b && c twice', function () {
        $result = metricsCoreMeasureOne(metricsCorePhp('function f($a, $b, $c) {', "\treturn \$a && \$b && \$c;", '}'));
        expect($result)->toBe(['name' => 'f', 'cc' => 3, 'maxNesting' => 0]);
    });

    test('counts the keyword operators and and or but not xor', function () {
        // `and` (+1), `or` (+1); `xor` evaluates both sides → not a decision.
        $result = metricsCoreMeasureOne(metricsCorePhp(
            'function f($a, $b) {',
            "\t\$x = \$a and \$b;",
            "\t\$y = \$a or \$b;",
            "\t\$z = \$a xor \$b;",
            "\treturn [\$x, \$y, \$z];",
            '}',
        ));
        expect($result)->toBe(['name' => 'f', 'cc' => 3, 'maxNesting' => 0]);
    });

    test('counts the short ternary', function () {
        // `?:` (+1) and full ternary (+1) → CC 3.
        $result = metricsCoreMeasureOne(metricsCorePhp('function f($a, $b) {', "\treturn (\$a ?: \$b) ? 1 : 0;", '}'));
        expect($result)->toBe(['name' => 'f', 'cc' => 3, 'maxNesting' => 0]);
    });

    test('counts each null-coalescing assignment once', function () {
        // ??= (+1), ??= (+1) and the `??` binary (+1) → CC 4. PHP has no &&= / ||=.
        $result = metricsCoreMeasureOne(metricsCorePhp(
            'function f(?int $a, ?int $b, ?int $c) {',
            "\t\$a ??= 1;",
            "\t\$b ??= \$c ?? 0;",
            "\treturn \$a + \$b;",
            '}',
        ));
        expect($result)->toBe(['name' => 'f', 'cc' => 4, 'maxNesting' => 0]);
    });

    test('counts each nullsafe operator once', function () {
        // $a?->b (+1), ?->c (+1), ?? (+1) → CC 4 (upstream: a?.b?.[0] ?? 0).
        $result = metricsCoreMeasureOne(metricsCorePhp('function f(?Row $a) {', "\treturn \$a?->b?->c ?? 0;", '}'));
        expect($result)->toBe(['name' => 'f', 'cc' => 4, 'maxNesting' => 0]);
    });

    test('counts a nullsafe method call', function () {
        // $g?->run() (+1) and ?? (+1) → CC 3 (upstream: g?.() ?? 0).
        $result = metricsCoreMeasureOne(metricsCorePhp('function f(?Runner $g) {', "\treturn \$g?->run() ?? 0;", '}'));
        expect($result)->toBe(['name' => 'f', 'cc' => 3, 'maxNesting' => 0]);
    });

    test('ignores negation, nullable type markers, throw and plain else', function () {
        // `!$x`, `?Bag`, `?int`, `throw`, `else` are not decisions; `if` and `??`
        // count → CC 3.
        $result = metricsCoreMeasureOne(metricsCorePhp(
            'class Bag { public ?int $a = null; }',
            'function f(?Bag $x): ?int {',
            "\t\$neg = !\$x;",
            "\tif (\$neg) {",
            "\t\tthrow new Exception('none');",
            "\t} else {",
            "\t\t\$y = \$x->a ?? 0;",
            "\t}",
            "\treturn \$y;",
            '}',
        ));
        expect($result)->toBe(['name' => 'f', 'cc' => 3, 'maxNesting' => 1]);
    });

    test('attributes nested function decisions to the nested function alone', function () {
        // Outer: one if → CC 2, nesting 1. Inner closure: if + ternary → CC 3,
        // nesting 1 (its own depth starts at 0).
        $results = metricsCoreMeasure(metricsCorePhp(
            'function outer(int $a) {',
            "\tif (\$a > 0) {",
            "\t\tlog(\$a);",
            "\t}",
            "\t\$inner = function (int \$b) {",
            "\t\tif (\$b > 0) {",
            "\t\t\treturn \$b;",
            "\t\t}",
            "\t\treturn \$b > -1 ? 0 : -1;",
            "\t};",
            "\treturn \$inner(\$a);",
            '}',
        ));
        expect($results)->toBe([
            ['name' => 'outer', 'cc' => 2, 'maxNesting' => 1],
            ['name' => 'inner', 'cc' => 3, 'maxNesting' => 1],
        ]);
    });

    test('keeps closures defined inside control structures opaque', function () {
        // The closure sits under for > if; its own decisions never reach the
        // parent, and its body nesting restarts at 0.
        $results = metricsCoreMeasure(metricsCorePhp(
            'function outer(array $xs) {',
            "\tfor (;;) {",
            "\t\tif (\$xs) {",
            "\t\t\t\$fs[] = fn (\$x) => \$x && \$x->ok ? 1 : 0;",
            "\t\t}",
            "\t\tbreak;",
            "\t}",
            '}',
        ));
        expect($results)->toBe([
            ['name' => 'outer', 'cc' => 3, 'maxNesting' => 2],
            ['name' => '(anonymous)', 'cc' => 3, 'maxNesting' => 0],
        ]);
    });

    test('treats methods of anonymous classes as their own functions', function () {
        $results = metricsCoreMeasure(metricsCorePhp(
            'function outer() {',
            "\treturn new class {",
            "\t\tpublic function m(\$a) {",
            "\t\t\tif (\$a) {",
            "\t\t\t\treturn 1;",
            "\t\t\t}",
            "\t\t\treturn \$a ?? 0;",
            "\t\t}",
            "\t};",
            '}',
        ));
        expect($results)->toBe([
            ['name' => 'outer', 'cc' => 1, 'maxNesting' => 0],
            ['name' => 'm', 'cc' => 3, 'maxNesting' => 1],
        ]);
    });

    test('never measures abstract method signatures', function () {
        $results = metricsCoreMeasure(metricsCorePhp(
            'abstract class Shape {',
            "\tabstract public function area(): float;",
            "\tpublic function describe(): string {",
            "\t\treturn \$this->area() > 0 ? 'solid' : 'empty';",
            "\t}",
            '}',
        ));
        expect($results)->toBe([['name' => 'describe', 'cc' => 2, 'maxNesting' => 0]]);
    });

    test('measures expression-bodied arrow functions', function () {
        $result = metricsCoreMeasureOne(metricsCorePhp('$f = fn (int $a) => $a > 0 ? $a : 0;'));
        expect($result)->toBe(['name' => 'f', 'cc' => 2, 'maxNesting' => 0]);
    });

    test('stacks nesting across control structures', function () {
        // for > if > while → step() sits at depth 3.
        $result = metricsCoreMeasureOne(metricsCorePhp(
            'function f(bool $x, bool $y) {',
            "\tfor (;;) {",
            "\t\tif (\$x) {",
            "\t\t\twhile (\$y) {",
            "\t\t\t\tstep();",
            "\t\t\t\tbreak;",
            "\t\t\t}",
            "\t\t}",
            "\t\tbreak;",
            "\t}",
            '}',
        ));
        expect($result)->toBe(['name' => 'f', 'cc' => 4, 'maxNesting' => 3]);
    });

    test('counts the interior of an empty control structure as one level', function () {
        // `for (;;) {}` has no child nodes in php-parser's AST; its interior
        // still nests (upstream's walk sees the keyword tokens) → depth 1.
        $result = metricsCoreMeasureOne(metricsCorePhp('function f() {', "\tfor (;;) {}", '}'));
        expect($result)->toBe(['name' => 'f', 'cc' => 2, 'maxNesting' => 1]);
    });

    test('counts an if inside a switch case one level under the switch', function () {
        // case (+1) + if (+1) → CC 3; the if's body is under switch + if → depth 2.
        $result = metricsCoreMeasureOne(metricsCorePhp(
            'function f(int $x) {',
            "\tswitch (\$x) {",
            "\t\tcase 1: {",
            "\t\t\tif (\$x > 0) {",
            "\t\t\t\thit();",
            "\t\t\t}",
            "\t\t\tbreak;",
            "\t\t}",
            "\t\tdefault:",
            "\t\t\tbreak;",
            "\t}",
            '}',
        ));
        expect($result)->toBe(['name' => 'f', 'cc' => 3, 'maxNesting' => 2]);
    });

    test('is pure: the same tree yields the same numbers', function () {
        $parsed = Parse::parseSource('fixture.php', metricsCorePhp('function f($a) {', "\treturn \$a?->b ?? (\$a ? 1 : 2);", '}'));
        $fn = Functions::collectFunctions($parsed->sourceFile)['functions'][0];
        expect(Complexity::measureFunctionComplexity($fn))->toBe(Complexity::measureFunctionComplexity($fn))
            ->and(Complexity::measureFunctionComplexity($fn))->toBe(['cc' => 4, 'maxNesting' => 0]);
    });
});
