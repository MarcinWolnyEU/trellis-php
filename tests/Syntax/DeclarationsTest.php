<?php

declare(strict_types=1);

use Trellis\Syntax\Declarations;
use Trellis\Syntax\Parse;

/** @return array{namespaces: list<string>, symbols: list<array{kind: string, name: string, range: array}>} */
function syntaxDeclarationsOf(string $text): array
{
    return Declarations::collectDeclarations(Parse::parseSource('a.php', $text)->sourceFile);
}

/** @return list<string> `kind name` pairs */
function syntaxSymbolNames(string $text): array
{
    return array_map(fn(array $s) => $s['kind'] . ' ' . $s['name'], syntaxDeclarationsOf($text)['symbols']);
}

describe('collectDeclarations', function () {
    test('lists every class-like, function and constant with its fully qualified name', function () {
        expect(syntaxSymbolNames(implode("\n", [
            '<?php',
            'namespace App\\Domain;',
            'interface Shape {}',
            'trait Sized {}',
            'enum Suit { case Hearts; }',
            'final class Square implements Shape { use Sized; public function area() {} }',
            'function helper() {}',
            'const LIMIT = 10;',
            "define('App\\\\Domain\\\\DEBUG', true);",
        ])))->toBe([
            'interface App\\Domain\\Shape',
            'trait App\\Domain\\Sized',
            'enum App\\Domain\\Suit',
            'class App\\Domain\\Square',
            'function App\\Domain\\helper',
            'const App\\Domain\\LIMIT',
            'const App\\Domain\\DEBUG',
        ]);
    });

    test('includes conditional and nested declarations but never anonymous classes or methods', function () {
        expect(syntaxSymbolNames(implode("\n", [
            '<?php',
            "if (!function_exists('polyfill')) { function polyfill() {} }",
            'function outer() { function inner() {} return new class { public function m() {} }; }',
            "define(\$dynamic, 1);",
        ])))->toBe(['function polyfill', 'function outer', 'function inner']);
    });

    test('reports namespaces in source order, distinct, with global code as the empty name', function () {
        expect(syntaxDeclarationsOf("<?php\nnamespace A { class X {} }\nnamespace B { class Y {} }\nnamespace A { class Z {} }\nnamespace { class G {} }\n")['namespaces'])
            ->toBe(['A', 'B', ''])
            ->and(syntaxDeclarationsOf("<?php\nclass G {}\n")['namespaces'])->toBe([''])
            ->and(syntaxSymbolNames("<?php\nclass G {}\n"))->toBe(['class G']);
    });

    test('locates each symbol with a contract range', function () {
        expect(syntaxDeclarationsOf("<?php\nnamespace App;\n\nclass Kernel\n{\n}\n")['symbols'][0]['range'])->toBe([
            'start' => ['line' => 4, 'column' => 1],
            'end' => ['line' => 6, 'column' => 2],
        ]);
    });
});
