<?php

declare(strict_types=1);

use Trellis\Syntax\FunctionFacts;
use Trellis\Syntax\Functions;
use Trellis\Syntax\Parse;

/** @return list<array<string, mixed>> */
function syntaxIdentities(string $text): array
{
    $functions = Functions::collectFunctions(Parse::parseSource('a.php', '<?php ' . $text)->sourceFile)['functions'];

    return array_map(static fn(FunctionFacts $fn): array => $fn->identity, $functions);
}

/** The identity at `$index` (negative counts from the end), asserting it is identified. */
function syntaxIdentified(string $text, int $index = 0): array
{
    $all = syntaxIdentities($text);
    $identity = $all[$index < 0 ? count($all) + $index : $index] ?? null;
    if (($identity['state'] ?? null) !== 'identified') {
        throw new RuntimeException('expected identified: ' . json_encode($identity));
    }

    return $identity;
}

describe('collectFunctionIdentities', function () {
    test('retains identity across comments, body edits, sibling insertion and reordering', function () {
        $original = syntaxIdentified('function alpha() { return 1; }');
        foreach ([
            "// shifted\n\nfunction alpha() { return 1; }",
            'function alpha() { if ($yes) return 2; return 3; } function beta() {}',
        ] as $text) {
            expect(syntaxIdentified($text))->toBe($original);
        }
        expect(syntaxIdentified('function beta() {} function alpha() {}', 1))->toBe($original)
            ->and(syntaxIdentified('function beta() {} '))->not->toBe($original);
    });

    test('distinguishes class ancestry, static members, accessors and constructors', function () {
        $result = syntaxIdentities('class A {
            public function __construct() {}
            public function run() {}
            public static function run() {}
            public int $value { get { return 1; } set { } }
            private function walk() {}
        }
        class B { public function run() {} }');
        expect($result)->toHaveCount(7)
            ->and(count(array_unique(array_map('json_encode', $result))))->toBe(7);
        foreach ($result as $identity) {
            expect($identity['state'])->toBe('identified');
        }
        expect(syntaxIdentified('class A { public static function run() {} }')['function']['member'])->toBe('static')
            ->and(syntaxIdentified('class A { public int $x { get { return 1; } } }')['function']['kind'])->toBe('get-accessor')
            ->and(syntaxIdentified('class A { public int $x { get { return 1; } } }')['function']['name'])->toBe('x')
            ->and(syntaxIdentified('class A { public function __construct() {} }')['function'])
            ->toBe(['kind' => 'constructor', 'name' => '__construct', 'member' => 'instance']);
    });

    test('uses binding names separately from display names and enclosing scopes', function () {
        $fn = Functions::collectFunctions(
            Parse::parseSource('a.php', '<?php class A { function boot() { $this->handler = function () {}; } }')->sourceFile,
        )['functions'][1];
        expect($fn->name)->toBe('(anonymous)')
            ->and(syntaxIdentified('class A { function boot() { $this->handler = function () {}; } }', 1)['function']['name'])
            ->toBe('handler');
        $inner = syntaxIdentities('function outer() { $object = new class { public function run() { function inner() {} } }; }')[2];
        expect($inner['state'])->toBe('identified')
            ->and(array_map(fn(array $scope) => [$scope['kind'], $scope['name']], $inner['scopes']))->toBe([
                ['function-declaration', 'outer'],
                ['class', 'object'],
                ['method', 'run'],
            ])
            ->and(syntaxIdentified('$a = new class { function run() {} };'))
            ->not->toBe(syntaxIdentified('$b = new class { function run() {} };'));
    });

    test('recognizes bound closures, property bindings, anonymous classes and namespaces', function () {
        foreach ([
            '$callback = fn () => 1;',
            'class A { function boot() { $this->handler = fn () => 1; } }',
            'class A { static function boot() { self::$handler = fn () => 1; } }',
            'class A { static function boot() { static::$handler = fn () => 1; } }',
            'function f() { static $memo = fn () => 1; }',
            '$o = new class { public function run() {} };',
            'class A { function boot() { $this->strategy = new class { public function run() {} }; } }',
            'namespace N; function run() {}',
            'namespace N { function run() {} }',
            'namespace App\\Http; class Kernel { public function handle() {} }',
        ] as $text) {
            expect(syntaxIdentified($text, -1)['state'])->toBe('identified');
        }
        expect(syntaxIdentified('class A { static function boot() { self::$handler = fn () => 1; } }', -1)['function']['member'])->toBe('static')
            ->and(syntaxIdentified('class A { function boot() { $this->handler = fn () => 1; } }', -1)['function']['member'])->toBe('instance')
            ->and(syntaxIdentified('$callback = fn () => 1;')['function']['member'])->toBe('none')
            ->and(syntaxIdentified('namespace App\\Http; class Kernel { public function handle() {} }')['scopes'])->toBe([
                ['kind' => 'namespace', 'name' => 'App\\Http', 'member' => 'none'],
                ['kind' => 'class', 'name' => 'Kernel', 'member' => 'none'],
            ])
            ->and(syntaxIdentified('namespace { function run() {} }')['scopes'])->toBe([]);
    });

    test('excludes bodiless signatures without adding identity collisions', function () {
        $text = 'abstract class A { abstract function a(string $x); abstract function a(int $x); function a($x) {} }';
        expect(syntaxIdentities($text))->toHaveCount(1)
            ->and(syntaxIdentified($text))->toBe(syntaxIdentified('abstract class A { function a() {} }'))
            ->and(syntaxIdentities('interface I { function run(); } abstract class A { abstract function run(); }'))->toBe([]);
    });

    $ambiguousCases = [
        ['array_map(fn () => 1, $list);', 'anonymous'],
        ['array_map(function () {}, $list);', 'anonymous'],
        ['return function () {};', 'anonymous'],
        ['$obj->a = fn () => 1;', 'anonymous'],
        ['$a["k"] = fn () => 1;', 'anonymous'],
        ['[$a] = fn () => 1;', 'anonymous'],
        ['["a" => $a] = fn () => 1;', 'anonymous'],
        ['$$name = fn () => 1;', 'computed-name'],
        ['class A { function boot() { $this->{$key} = fn () => 1; } }', 'computed-name'],
        ['class A { static function boot() { self::${"x"} = fn () => 1; } }', 'computed-name'],
        ['call(new class { public function run() {} });', 'unnamed-scope'],
        ['return new class { public function run() {} };', 'unnamed-scope'],
        ['$o = [$key => new class { public function run() {} }];', 'unnamed-scope'],
        ['{ function a() {} }', 'block-scope'],
        ['function outer() { { function a() {} } }', 'block-scope'],
        ['foreach ($items as $a) { function run() {} }', 'block-scope'],
        ['while (true) { function run() {} }', 'block-scope'],
        ['do { $f = fn () => 1; } while (false);', 'block-scope'],
        ['try {} catch (Exception $error) { function run() {} }', 'block-scope'],
        ['try { function run() {} } finally {}', 'block-scope'],
        ['try {} finally { function run() {} }', 'block-scope'],
        ['switch ($x) { case 1: function run() {} }', 'block-scope'],
        ["if (!function_exists('run')) { function run() {} }", 'block-scope'],
        ['if ($x) {} elseif ($y) {} else { function run() {} }', 'block-scope'],
        ['if ($x) {} elseif ($y) { function run() {} }', 'block-scope'],
        ['if (!class_exists("A")) { class A { function run() {} } }', 'block-scope'],
        ['declare(ticks=1) { function run() {} }', 'block-scope'],
        ['call(function () { function inner() {} });', 'anonymous'],
    ];
    foreach ($ambiguousCases as [$text, $reason]) {
        test("marks {$reason} in {$text}", function () use ($text, $reason) {
            $all = syntaxIdentities($text);
            expect(end($all))->toBe(['version' => '1.0.0', 'state' => 'ambiguous', 'reason' => $reason]);
        });
    }

    test('an if condition is not a block scope, and parentheses never hide a binding', function () {
        expect(syntaxIdentified('if ($o = new class { function m() {} }) {}')['scopes'])
            ->toBe([['kind' => 'class', 'name' => 'o', 'member' => 'none']])
            ->and(syntaxIdentified('$a = (fn () => 1);')['function']['name'])->toBe('a');
    });

    test('preserves colliding functions and propagates duplicate containers to all descendants', function () {
        foreach ([
            'function a() {} function a() {} function a() {}',
            'class A { function a() {} } class A { function b() {} }',
            '$a = new class { function run() {} }; $a = new class { function other() {} };',
            'function a() { function x() {} } function a() { function y() {} }',
            'namespace N { function a() {} } namespace N { function b() {} }',
        ] as $text) {
            $result = syntaxIdentities($text);
            expect(count($result))->toBeGreaterThan(1);
            foreach ($result as $identity) {
                expect($identity)->toBe(['version' => '1.0.0', 'state' => 'ambiguous', 'reason' => 'duplicate']);
            }
        }
    });

    test('compares names exactly — case variants are distinct keys, not duplicates', function () {
        $result = syntaxIdentities('function run() {} function Run() {}');
        expect($result[0]['state'])->toBe('identified')
            ->and($result[1]['state'])->toBe('identified')
            ->and($result[0])->not->toBe($result[1]);
    });
});
