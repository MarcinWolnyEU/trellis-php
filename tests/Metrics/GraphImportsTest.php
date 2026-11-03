<?php

declare(strict_types=1);

use Trellis\Metrics\GraphImports;
use Trellis\Syntax\Parse;

/**
 * The reference sites of `$text` (parsed as `src/A.php`).
 *
 * @return list<array<string, mixed>>
 */
function graphImportSites(string $text): array
{
    return GraphImports::collectImportSites(Parse::parseSource('src/A.php', $text)->sourceFile);
}

/**
 * Sites projected to their comparable shape (optionally one kind only).
 *
 * @return list<array<string, mixed>>
 */
function graphImportProject(string $text, ?string $kind = null): array
{
    $sites = array_values(array_filter(
        graphImportSites($text),
        static fn(array $site): bool => $kind === null || $site['kind'] === $kind,
    ));

    return array_map(static function (array $site): array {
        $projected = [
            'kind' => $site['kind'],
            'typeOnly' => $site['typeOnly'],
            'specifier' => $site['specifier'],
            'line' => $site['range']['start']['line'],
        ];
        foreach (['fallback', 'path'] as $key) {
            if (array_key_exists($key, $site)) {
                $projected[$key] = $site[$key];
            }
        }

        return $projected;
    }, $sites);
}

describe('collectImportSites statement forms', function () {
    test('captures code-loading class references as runtime sites in source order', function () {
        $text = "<?php\nnamespace App;\nuse Lib\\Base;\nfinal class A extends Base implements Contract\n{\n"
            . "    use Helper;\n    public function run()\n    {\n        new Service();\n        Factory::make();\n"
            . "        Registry::\$items;\n        Status::Active;\n    }\n}\n";
        expect(graphImportProject($text))->toBe([
            ['kind' => 'class', 'typeOnly' => false, 'specifier' => 'Lib\\Base', 'line' => 4],
            ['kind' => 'class', 'typeOnly' => false, 'specifier' => 'App\\Contract', 'line' => 4],
            ['kind' => 'class', 'typeOnly' => false, 'specifier' => 'App\\Helper', 'line' => 6],
            ['kind' => 'class', 'typeOnly' => false, 'specifier' => 'App\\Service', 'line' => 9],
            ['kind' => 'class', 'typeOnly' => false, 'specifier' => 'App\\Factory', 'line' => 10],
            ['kind' => 'class', 'typeOnly' => false, 'specifier' => 'App\\Registry', 'line' => 11],
            ['kind' => 'class', 'typeOnly' => false, 'specifier' => 'App\\Status', 'line' => 12],
        ]);
    });

    test('type positions, instanceof, catch, ::class and attributes keep their type-only identity', function () {
        $text = "<?php\nnamespace App;\n#[Marker]\nfinal class A\n{\n    private Repo \$repo;\n"
            . "    public const ?Kind DEFAULT = null;\n    public function run(Input \$in): ?Output\n    {\n"
            . "        if (\$in instanceof Special) {}\n        try {} catch (Failure | Other \$e) {}\n"
            . "        return Output::class;\n    }\n}\n";
        expect(graphImportProject($text))->toBe([
            ['kind' => 'class', 'typeOnly' => true, 'specifier' => 'App\\Marker', 'line' => 3],
            ['kind' => 'class', 'typeOnly' => true, 'specifier' => 'App\\Repo', 'line' => 6],
            ['kind' => 'class', 'typeOnly' => true, 'specifier' => 'App\\Kind', 'line' => 7],
            ['kind' => 'class', 'typeOnly' => true, 'specifier' => 'App\\Input', 'line' => 8],
            ['kind' => 'class', 'typeOnly' => true, 'specifier' => 'App\\Output', 'line' => 8],
            ['kind' => 'class', 'typeOnly' => true, 'specifier' => 'App\\Special', 'line' => 10],
            ['kind' => 'class', 'typeOnly' => true, 'specifier' => 'App\\Failure', 'line' => 11],
            ['kind' => 'class', 'typeOnly' => true, 'specifier' => 'App\\Other', 'line' => 11],
            ['kind' => 'class', 'typeOnly' => true, 'specifier' => 'App\\Output', 'line' => 12],
        ]);
    });

    test('`use` imports are not sites; the usages they alias carry the classification', function () {
        $text = "<?php\nnamespace App;\nuse Lib\\Typed;\nuse Lib\\Loaded;\nuse Lib\\Unused;\n"
            . "use Lib\\{Grouped, Other};\nfunction f(Typed \$t): void { Loaded::boot(); }\n";
        expect(graphImportProject($text))->toBe([
            ['kind' => 'class', 'typeOnly' => true, 'specifier' => 'Lib\\Typed', 'line' => 7],
            ['kind' => 'class', 'typeOnly' => false, 'specifier' => 'Lib\\Loaded', 'line' => 7],
        ]);
    });

    test('captures interface extends, enum implements, anonymous classes and trait adaptations as runtime', function () {
        $text = "<?php\nnamespace App;\ninterface I extends Base, Other {}\n"
            . "enum E: string implements HasLabel { case A = 'a'; }\n"
            . "\$x = new class extends Parent_ implements Marker {};\n"
            . "trait T { use A, B { A::hello insteadof B; } }\n";
        expect(array_map(static fn(array $s): array => [$s['specifier'], $s['typeOnly'], $s['line']], graphImportProject($text)))
            ->toBe([
                ['App\\Base', false, 3],
                ['App\\Other', false, 3],
                ['App\\HasLabel', false, 4],
                ['App\\Parent_', false, 5],
                ['App\\Marker', false, 5],
                ['App\\A', false, 6],
                ['App\\B', false, 6],
                ['App\\A', false, 6],
                ['App\\B', false, 6],
            ]);
    });

    test('captures literal include and require forms with their evaluated paths', function () {
        $text = "<?php\nrequire 'bootstrap.php';\nrequire_once __DIR__ . '/lib/helpers.php';\n"
            . "include dirname(__DIR__) . '/config.php';\ninclude_once dirname(__FILE__, 2) . '/x.php';\n"
            . "require __FILE__;\n";
        expect(graphImportProject($text, 'include'))->toBe([
            ['kind' => 'include', 'typeOnly' => false, 'specifier' => 'bootstrap.php', 'line' => 2,
                'path' => ['base' => null, 'text' => 'bootstrap.php']],
            ['kind' => 'include', 'typeOnly' => false, 'specifier' => "__DIR__ . '/lib/helpers.php'", 'line' => 3,
                'path' => ['base' => 0, 'text' => '/lib/helpers.php']],
            ['kind' => 'include', 'typeOnly' => false, 'specifier' => "dirname(__DIR__) . '/config.php'", 'line' => 4,
                'path' => ['base' => 1, 'text' => '/config.php']],
            ['kind' => 'include', 'typeOnly' => false, 'specifier' => "dirname(__FILE__, 2) . '/x.php'", 'line' => 5,
                'path' => ['base' => 1, 'text' => '/x.php']],
            ['kind' => 'include', 'typeOnly' => false, 'specifier' => '__FILE__', 'line' => 6,
                'path' => ['base' => -1, 'text' => '']],
        ]);
    });

    test('self, static and parent are not names to resolve', function () {
        $text = "<?php\nnamespace App;\nclass A extends B {\n    public function f() { self::g(); static::h(); "
            . "parent::f(); new self(); new static(); return static::class; }\n}\n";
        expect(graphImportProject($text))->toBe([
            ['kind' => 'class', 'typeOnly' => false, 'specifier' => 'App\\B', 'line' => 3],
        ]);
    });

    test('function and constant names: qualified ones are exact, unqualified ones carry the global fallback', function () {
        $text = "<?php\nnamespace App;\nuse function Lib\\helper;\nuse const Lib\\LIMIT;\n"
            . "helper(); LIMIT; strlen('x'); PHP_EOL; \\App\\Util\\format(); Sub\\run(); true; null; FALSE;\n";
        expect(graphImportProject($text))->toBe([
            ['kind' => 'function', 'typeOnly' => false, 'specifier' => 'Lib\\helper', 'line' => 5],
            ['kind' => 'const', 'typeOnly' => false, 'specifier' => 'Lib\\LIMIT', 'line' => 5],
            ['kind' => 'function', 'typeOnly' => false, 'specifier' => 'App\\strlen', 'line' => 5, 'fallback' => 'strlen'],
            ['kind' => 'const', 'typeOnly' => false, 'specifier' => 'App\\PHP_EOL', 'line' => 5, 'fallback' => 'PHP_EOL'],
            ['kind' => 'function', 'typeOnly' => false, 'specifier' => 'App\\Util\\format', 'line' => 5],
            ['kind' => 'function', 'typeOnly' => false, 'specifier' => 'App\\Sub\\run', 'line' => 5],
        ]);
    });

    test('names in global code are fully qualified and carry no fallback', function () {
        expect(graphImportProject("<?php\nnew Foo();\nhelper();\nLIMIT;\n"))->toBe([
            ['kind' => 'class', 'typeOnly' => false, 'specifier' => 'Foo', 'line' => 2],
            ['kind' => 'function', 'typeOnly' => false, 'specifier' => 'helper', 'line' => 3],
            ['kind' => 'const', 'typeOnly' => false, 'specifier' => 'LIMIT', 'line' => 4],
        ]);
    });
});

describe('collectImportSites dynamic and non-literal forms', function () {
    test('a non-literal include records a null specifier located at its argument', function () {
        $sites = array_values(array_filter(
            graphImportSites("<?php\n\$file = 'x.php';\ninclude \$file;\nrequire BASE . '/x.php';\n"),
            static fn(array $site): bool => $site['kind'] === 'include',
        ));
        expect($sites)->toHaveCount(2)
            ->and($sites[0]['specifier'])->toBeNull()
            ->and($sites[0])->not->toHaveKey('path')
            ->and($sites[0]['range'])->toBe(['start' => ['line' => 3, 'column' => 9], 'end' => ['line' => 3, 'column' => 14]])
            ->and($sites[1]['specifier'])->toBeNull()
            ->and($sites[1]['range']['start']['line'])->toBe(4);
    });

    test('dynamic class expressions are not sites', function () {
        expect(graphImportSites("<?php\n\$class = 'App\\\\Fake';\nnew \$class();\n\$class::make();\n\$obj instanceof \$class;\n"))
            ->toBe([]);
    });

    test('orders nested include and reference sites by position', function () {
        expect(graphImportProject("<?php\nrequire 'a.php';\nfunction f() { return new B(); }\n"))->toBe([
            ['kind' => 'include', 'typeOnly' => false, 'specifier' => 'a.php', 'line' => 2,
                'path' => ['base' => null, 'text' => 'a.php']],
            ['kind' => 'class', 'typeOnly' => false, 'specifier' => 'B', 'line' => 3],
        ]);
    });
});

describe('collectImportSites forgery resistance (SPEC §5.4)', function () {
    test('comments cannot forge references', function () {
        expect(graphImportSites("<?php\n// new Fake();\n/* FakeB::run(); */\n# require 'fake.php';\n"
            . "/*\n * include __DIR__ . '/fake.php';\n */\n\$real = 1;\n"))->toBe([]);
    });

    test('docblocks cannot forge references', function () {
        expect(graphImportSites("<?php\nnamespace App;\n/**\n * @var \\App\\Fake \$x\n * @param FakeB \$y\n"
            . " * @return FakeC\n */\nfunction f(\$y) { return \$y; }\n"))->toBe([]);
    });

    test('string and heredoc contents cannot forge references', function () {
        expect(graphImportSites("<?php\n\$a = \"new Fake()\";\n\$b = 'App\\\\FakeB::run()';\n"
            . "\$c = <<<TXT\nrequire 'fake.php';\nTXT;\n\$d = <<<'TXT'\ninclude __DIR__ . '/fake.php';\nTXT;\n"))->toBe([]);
    });

    test('only the real reference of a mixed line is captured', function () {
        $classSites = graphImportSites("<?php\n\nnew Real(); // new Fake();\n");
        expect($classSites)->toHaveCount(1)
            ->and($classSites[0]['specifier'])->toBe('Real')
            ->and($classSites[0]['range'])->toBe(['start' => ['line' => 3, 'column' => 5], 'end' => ['line' => 3, 'column' => 9]]);
        $includeSites = graphImportSites("<?php\nrequire 'real.php'; // require 'fake.php';\n");
        expect($includeSites)->toHaveCount(1)
            ->and($includeSites[0]['specifier'])->toBe('real.php')
            ->and($includeSites[0]['range'])->toBe(['start' => ['line' => 2, 'column' => 10], 'end' => ['line' => 2, 'column' => 18]]);
    });
});
