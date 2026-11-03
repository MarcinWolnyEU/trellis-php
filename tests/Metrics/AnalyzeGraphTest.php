<?php

declare(strict_types=1);

use Trellis\Metrics\GraphTypes;
use Trellis\Tests\Metrics\GraphFixtures as G;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->repo = TempDir::create('trellis-graph-analyze-');
});

afterEach(function () {
    TempDir::remove($this->repo);
});

/**
 * The acceptance fixture: autoload prefixes, a path-repository workspace
 * package, a type-only reference, a literal include, a namespaced function,
 * an external that is referenced in a type position and at runtime, and a
 * same-target pair aggregated into one runtime edge.
 */
function graphAnalyzeWorkspace(string $repo): void
{
    TempDir::write($repo, [
        'composer.json' => '{"name": "acme/app", "autoload": {"psr-4": {"App\\\\": "src/"}}, '
            . '"repositories": [{"type": "path", "url": "packages/*"}]}',
        'packages/core/composer.json' => '{"name": "acme/core", "autoload": {"psr-4": {"Acme\\\\Core\\\\": "src/"}}}',
        'packages/core/src/Registry.php' => "<?php\nnamespace Acme\\Core;\nfinal class Registry\n{\n"
            . "    public static function flags(): Flags\n    {\n        return new Flags();\n    }\n}\n",
        'packages/core/src/Flags.php' => "<?php\nnamespace Acme\\Core;\nfinal class Flags {}\n",
        'src/App.php' => "<?php\nnamespace App;\nuse Acme\\Core\\Registry;\nuse App\\Contracts\\Types;\n"
            . "use Symfony\\Component\\Console\\Application;\nfinal class App\n{\n"
            . "    public function boot(Types \$types): Application\n    {\n"
            . "        require_once __DIR__ . '/bootstrap.php';\n" // literal include
            . "        Registry::flags();\n" // workspace package via its autoload prefix
            . "        helper();\n" // namespaced function, unqualified call
            . "        return new Application();\n" // external, runtime after a type-only use
            . "    }\n}\n",
        'src/Contracts/Types.php' => "<?php\nnamespace App\\Contracts;\ninterface Types {}\n",
        'src/bootstrap.php' => "<?php\n// bootstrap\n",
        'src/functions.php' => "<?php\nnamespace App;\nfunction helper(): void {}\n",
    ]);
}

describe('analyzeDependencyGraph over the workspace fixture', function () {
    test('resolves autoload prefixes, workspace packages, includes, functions and externals', function () {
        graphAnalyzeWorkspace($this->repo);
        $analysis = G::graph($this->repo);
        expect(G::projectEdges($analysis['graph']['edges']))->toBe([
            [
                'from' => 'packages/core/src/Registry.php',
                'kind' => 'class',
                'typeOnly' => false, // return type + `new`: one runtime edge
                'specifier' => 'Acme\\Core\\Flags',
                'resolution' => ['status' => 'local', 'target' => 'packages/core/src/Flags.php'],
            ],
            [
                'from' => 'src/App.php',
                'kind' => 'class',
                'typeOnly' => true,
                'specifier' => 'App\\Contracts\\Types',
                'resolution' => ['status' => 'local', 'target' => 'src/Contracts/Types.php'],
            ],
            [
                'from' => 'src/App.php',
                'kind' => 'include',
                'typeOnly' => false,
                'specifier' => "__DIR__ . '/bootstrap.php'",
                'resolution' => ['status' => 'local', 'target' => 'src/bootstrap.php'],
            ],
            [
                'from' => 'src/App.php',
                'kind' => 'class',
                'typeOnly' => false,
                'specifier' => 'Acme\\Core\\Registry',
                'resolution' => ['status' => 'local', 'target' => 'packages/core/src/Registry.php'],
            ],
            [
                'from' => 'src/App.php',
                'kind' => 'function',
                'typeOnly' => false,
                'specifier' => 'App\\helper',
                'resolution' => ['status' => 'local', 'target' => 'src/functions.php'],
            ],
            [
                'from' => 'src/App.php',
                'kind' => 'class',
                'typeOnly' => false,
                'specifier' => 'Symfony\\Component\\Console\\Application',
                'resolution' => ['status' => 'external', 'packageName' => 'Symfony\\Component\\Console\\Application'],
            ],
        ]);
        // A runtime edge is located at its first runtime reference.
        expect($analysis['graph']['edges'][0]['range']['start']['line'])->toBe(7)
            ->and($analysis['graph']['edges'][5]['range']['start']['line'])->toBe(13)
            ->and($analysis['graph']['completeness'])->toBe('complete')
            ->and($analysis['findings'])->toBe([]);
    });

    test('nodes cover every classified file with ownership; configs and policy are traceable', function () {
        graphAnalyzeWorkspace($this->repo);
        $analysis = G::graph($this->repo);
        expect($analysis['graph']['policyVersion'])->toBe(GraphTypes::GRAPH_POLICY_VERSION)
            ->and(array_map(static fn(array $n): array => [$n['path'], $n['packagePath']], $analysis['graph']['nodes']))->toBe([
                ['packages/core/src/Flags.php', 'packages/core'],
                ['packages/core/src/Registry.php', 'packages/core'],
                ['src/App.php', '.'],
                ['src/Contracts/Types.php', '.'],
                ['src/bootstrap.php', '.'],
                ['src/functions.php', '.'],
            ])
            ->and($analysis['graph']['configs'])->toBe([
                ['path' => 'composer.json', 'status' => 'parsed'],
                ['path' => 'packages/core/composer.json', 'status' => 'parsed'],
            ])
            ->and($analysis['graph']['externals'])->toBe([['name' => 'Symfony\\Component\\Console\\Application', 'edges' => 1]]);
    });

    test('emits sorted metrics with the type-only/include split in detail', function () {
        graphAnalyzeWorkspace($this->repo);
        $analysis = G::graph($this->repo);
        $ids = array_column($analysis['metrics'], 'id');
        $sorted = $ids;
        usort($sorted, strcmp(...));
        expect($ids)->toBe($sorted);
        G::assertContractValid($analysis);
        $metrics = G::byId($analysis['metrics']);
        expect($metrics['graph.files'])->toMatchArray(['state' => 'complete', 'value' => 6])
            ->and($metrics['graph.edges.local'])->toBe([
                'id' => 'graph.edges.local',
                'unit' => 'count',
                'state' => 'complete',
                'value' => 5,
                'detail' => ['typeOnly' => 1, 'includes' => 1, 'outOfScope' => 0],
            ])
            ->and($metrics['graph.edges.external'])->toMatchArray(['state' => 'complete', 'value' => 1, 'detail' => ['packages' => 1]])
            ->and($metrics['graph.edges.unresolved'])->toMatchArray([
                'state' => 'complete',
                'value' => 0,
                'detail' => ['policyVersion' => GraphTypes::GRAPH_POLICY_VERSION],
            ]);
    });

    test('is deterministic — two analyses over the same tree are byte-equal', function () {
        graphAnalyzeWorkspace($this->repo);
        expect(json_encode(G::graph($this->repo)))->toBe(json_encode(G::graph($this->repo)));
    });

    test('aggregates every reference to one target into one edge, runtime when any reference is', function () {
        TempDir::write($this->repo, [
            'src/A.php' => "<?php\nnamespace App;\nfinal class A\n{\n    public function f(B \$b): B\n    {\n"
                . "        return B::make();\n    }\n    public function g(C \$c): ?C { return \$c; }\n}\n",
            'src/B.php' => "<?php\nnamespace App;\nfinal class B { public static function make(): self { return new self(); } }\n"
                . "final class Other {}\n",
            'src/C.php' => "<?php\nnamespace App;\nfinal class C {}\n",
        ]);
        $edges = G::graph($this->repo)['graph']['edges'];
        expect(array_map(static fn(array $e): array => [$e['resolution']['target'], $e['typeOnly'], $e['range']['start']['line']], $edges))
            ->toBe([['src/B.php', false, 7], ['src/C.php', true, 9]]);
    });
});

describe('analyzeDependencyGraph incompleteness surfacing', function () {
    test('unresolved local edges are incomplete, found, and distinguishable from externals', function () {
        TempDir::write($this->repo, [
            'composer.json' => '{"name": "acme/app", "autoload": {"psr-4": {"App\\\\": "src/"}}, '
                . '"repositories": [{"type": "path", "url": "packages/*"}]}',
            'packages/core/composer.json' => '{"name": "acme/core", "autoload": {"psr-4": {"Acme\\\\Core\\\\": "src/"}}}',
            'src/App.php' => "<?php\nnamespace App;\nfunction app(): array\n{\n"
                . "    return [new Gone(),\n" // local prefix, no declaration
                . "        \\Acme\\Core\\Sealed::open(),\n" // workspace prefix, no declaration
                . "        new \\Vendor\\Lib\\Thing()];\n" // external — NOT unresolved
                . "}\n",
        ]);
        $analysis = G::graph($this->repo);
        G::assertContractValid($analysis);
        expect($analysis['graph']['completeness'])->toBe('incomplete');
        $metrics = G::byId($analysis['metrics']);
        expect($metrics['graph.edges.unresolved']['state'])->toBe('incomplete')
            ->and($metrics['graph.edges.unresolved']['value'])->toBe(2)
            ->and($metrics['graph.edges.unresolved']['reason'])->toContain('2 local dependency edge(s)')
            // External and resolved-local edges stay complete: externals are distinct.
            ->and($metrics['graph.edges.external'])->toMatchArray(['state' => 'complete', 'value' => 1])
            ->and(array_map(static fn(array $f): array => [$f['path'], $f['facts']], $analysis['findings']))->toBe([
                ['src/App.php', ['specifier' => 'App\\Gone', 'edgeKind' => 'class', 'typeOnly' => false, 'reason' => 'no-target']],
                ['src/App.php', ['specifier' => 'Acme\\Core\\Sealed', 'edgeKind' => 'class', 'typeOnly' => false, 'reason' => 'no-target']],
            ])
            ->and($analysis['findings'][0]['range']['start']['line'])->toBe(5)
            ->and($analysis['findings'][1]['range']['start']['line'])->toBe(6)
            ->and($analysis['findings'][0]['summary'])->toStartWith("unresolved class 'App\\Gone': ");
    });

    test('a non-literal include is surfaced as an unresolved finding', function () {
        TempDir::write($this->repo, ['src/app.php' => "<?php\n\$name = getenv('VIEW');\ninclude \$name;\n"]);
        $analysis = G::graph($this->repo);
        expect($analysis['findings'])->toHaveCount(1)
            ->and($analysis['findings'][0]['facts'])->toMatchArray([
                'specifier' => null,
                'edgeKind' => 'include',
                'reason' => 'non-literal-include',
            ])
            ->and($analysis['findings'][0]['summary'])->toContain("'(non-literal)'")
            ->and(G::byId($analysis['metrics'])['graph.edges.unresolved']['state'])->toBe('incomplete');
    });

    test('parse diagnostics make edge metrics incomplete with partial values', function () {
        TempDir::write($this->repo, [
            'src/Ok.php' => "<?php\nnamespace App;\nfunction ok() { return new Other(); }\n",
            'src/Other.php' => "<?php\nnamespace App;\nfinal class Other {}\n",
            'src/Broken.php' => "<?php\nfunction broken( {\n",
        ]);
        $analysis = G::graph($this->repo);
        $metrics = G::byId($analysis['metrics']);
        expect($metrics['graph.files'])->toMatchArray(['state' => 'complete', 'value' => 3])
            ->and($metrics['graph.edges.local']['state'])->toBe('incomplete')
            ->and($metrics['graph.edges.local']['value'])->toBe(1)
            ->and($metrics['graph.edges.local']['reason'])->toContain('1 file(s) produced parse diagnostics')
            ->and($analysis['graph']['completeness'])->toBe('incomplete');
    });

    test('an empty workspace reports finite zeros, all complete', function () {
        $analysis = G::graph($this->repo);
        expect($analysis['graph']['nodes'])->toBe([])
            ->and($analysis['graph']['edges'])->toBe([])
            ->and($analysis['graph']['completeness'])->toBe('complete');
        foreach ($analysis['metrics'] as $metric) {
            expect($metric['state'])->toBe('complete');
        }
    });
});
