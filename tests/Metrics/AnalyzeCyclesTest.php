<?php

declare(strict_types=1);

use Trellis\Metrics\AnalyzeCycles;
use Trellis\Metrics\Cycles;
use Trellis\Tests\Metrics\GraphFixtures as G;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->repo = TempDir::create('trellis-cycles-analyze-');
});

afterEach(function () {
    TempDir::remove($this->repo);
});

/** A class `App\<name>` whose only member calls `<target>::run()` at runtime (line 3). */
function cyclesCalls(string $name, string ...$targets): string
{
    $calls = implode(' + ', array_map(static fn(string $t): string => "{$t}::run()", $targets));

    return G::appClass($name, "public static function run(): int { return {$calls}; }");
}

describe('analyzeCycles over an acyclic workspace', function () {
    test('reports zero groups with complete, finite metrics', function () {
        TempDir::write($this->repo, ['src/A.php' => cyclesCalls('A', 'B'), 'src/B.php' => G::appClass('B', 'public static function run(): int { return 1; }')]);
        $analysis = G::cycles($this->repo);
        G::assertContractValid($analysis);
        expect($analysis['policyVersion'])->toBe(Cycles::CYCLE_POLICY_VERSION)
            ->and($analysis['groups'])->toBe([])
            ->and($analysis['packages'])->toBe([])
            ->and($analysis['affectedModules'])->toBe(0)
            ->and($analysis['findings'])->toBe([]);
        $metrics = G::byId($analysis['metrics']);
        expect($metrics['import-cycle.groups'])->toMatchArray(['state' => 'complete', 'value' => 0])
            ->and($metrics['import-cycle.modules'])->toMatchArray(['state' => 'complete', 'value' => 0])
            ->and($metrics['import-cycle.density'])->toBe([
                'id' => 'import-cycle.density',
                'unit' => 'ratio',
                'state' => 'complete',
                'value' => 0,
                'numerator' => 0,
                'denominator' => 2,
            ]);
    });
});

describe('analyzeCycles over disjoint cycles', function () {
    test('exposes both groups with stable ids and representative paths', function () {
        TempDir::write($this->repo, [
            'src/A.php' => cyclesCalls('A', 'B'),
            'src/B.php' => cyclesCalls('B', 'A'),
            'src/C.php' => cyclesCalls('C', 'D'),
            'src/D.php' => cyclesCalls('D', 'C'),
            'src/E.php' => G::appClass('E', ''),
        ]);
        $analysis = G::cycles($this->repo);
        G::assertContractValid($analysis);
        expect($analysis['groups'])->toBe([
            [
                'id' => 'cycle-1',
                'edgeClass' => 'runtime',
                'members' => ['src/A.php', 'src/B.php'],
                'packages' => ['.'],
                'representativePath' => ['src/A.php', 'src/B.php', 'src/A.php'],
            ],
            [
                'id' => 'cycle-2',
                'edgeClass' => 'runtime',
                'members' => ['src/C.php', 'src/D.php'],
                'packages' => ['.'],
                'representativePath' => ['src/C.php', 'src/D.php', 'src/C.php'],
            ],
        ])->and($analysis['affectedModules'])->toBe(4);
        $metrics = G::byId($analysis['metrics']);
        expect($metrics['import-cycle.groups'])->toMatchArray([
            'state' => 'complete',
            'value' => 2,
            'detail' => ['runtime' => 2, 'typeOnly' => 0, 'policyVersion' => Cycles::CYCLE_POLICY_VERSION, 'unresolvedEdges' => 0],
        ])->and($metrics['import-cycle.density'])->toMatchArray([
            'state' => 'complete',
            'value' => 0.8,
            'numerator' => 4,
            'denominator' => 5,
        ])->and(array_column($analysis['findings'], 'kind'))->toBe(['import-cycle', 'import-cycle'])
            ->and($analysis['findings'][0]['path'])->toBe('src/A.php')
            ->and($analysis['findings'][0]['range']['start']['line'])->toBe(3)
            ->and($analysis['findings'][0]['facts'])->toMatchArray(['group' => 'cycle-1', 'edgeClass' => 'runtime', 'members' => 2])
            ->and($analysis['findings'][0]['summary'])->toBe('runtime import cycle over 2 module(s): src/A.php → src/B.php → src/A.php');
    });
});

describe('analyzeCycles over overlapping cycles', function () {
    test('merges overlapping cycles into one complete group', function () {
        TempDir::write($this->repo, [
            'src/A.php' => cyclesCalls('A', 'B'),
            'src/B.php' => cyclesCalls('B', 'A', 'C'),
            'src/C.php' => cyclesCalls('C', 'B'),
        ]);
        $analysis = G::cycles($this->repo);
        expect($analysis['groups'])->toBe([
            [
                'id' => 'cycle-1',
                'edgeClass' => 'runtime',
                'members' => ['src/A.php', 'src/B.php', 'src/C.php'],
                'packages' => ['.'],
                'representativePath' => ['src/A.php', 'src/B.php', 'src/A.php'],
            ],
        ])->and($analysis['affectedModules'])->toBe(3);
    });
});

describe('analyzeCycles over specified edge cases', function () {
    test('reports a self-include as a size-1 group', function () {
        TempDir::write($this->repo, ['src/Self.php' => "<?php\nrequire_once __DIR__ . '/Self.php';\n"]);
        $analysis = G::cycles($this->repo);
        G::assertContractValid($analysis);
        expect($analysis['groups'])->toBe([
            [
                'id' => 'cycle-1',
                'edgeClass' => 'runtime',
                'members' => ['src/Self.php'],
                'packages' => ['.'],
                'representativePath' => ['src/Self.php', 'src/Self.php'],
            ],
        ])->and($analysis['affectedModules'])->toBe(1)
            ->and(G::byId($analysis['metrics'])['import-cycle.density'])->toMatchArray(['state' => 'complete', 'value' => 1])
            ->and($analysis['findings'][0]['range']['start']['line'])->toBe(2);
    });

    test('a class referencing itself is no self-edge', function () {
        TempDir::write($this->repo, ['src/A.php' => G::appClass('A', 'public static function make(): A { return new A(); }')]);
        expect(G::cycles($this->repo)['groups'])->toBe([]);
    });

    test('reports a type-only cycle separately from runtime cycles', function () {
        TempDir::write($this->repo, [
            'src/A.php' => G::appClass('A', 'public function b(B $b): void {}'),
            'src/B.php' => G::appClass('B', 'public function a(A $a): void {}'),
        ]);
        $analysis = G::cycles($this->repo);
        G::assertContractValid($analysis);
        expect($analysis['groups'])->toBe([
            [
                'id' => 'cycle-1',
                'edgeClass' => 'type-only',
                'members' => ['src/A.php', 'src/B.php'],
                'packages' => ['.'],
                'representativePath' => ['src/A.php', 'src/B.php', 'src/A.php'],
            ],
        ])->and(G::byId($analysis['metrics'])['import-cycle.groups'])->toMatchArray([
            'value' => 1,
            'detail' => ['runtime' => 0, 'typeOnly' => 1, 'policyVersion' => Cycles::CYCLE_POLICY_VERSION, 'unresolvedEdges' => 0],
        ]);
    });

    test('does not fuse a runtime edge one way with a type-only edge the other', function () {
        TempDir::write($this->repo, [
            'src/A.php' => cyclesCalls('A', 'B'),
            'src/B.php' => G::appClass('B', 'public static function run(): int { return 1; } public function a(A $a): void {}'),
        ]);
        $analysis = G::cycles($this->repo);
        expect($analysis['groups'])->toBe([])
            ->and(G::byId($analysis['metrics'])['import-cycle.groups'])->toMatchArray(['state' => 'complete', 'value' => 0]);
    });

    test('a pair referenced both ways in type positions and at runtime is one runtime cycle', function () {
        // Per ordered pair the edge is runtime when any reference is: no type-only twin.
        TempDir::write($this->repo, [
            'src/A.php' => G::appClass('A', 'public static function run(B $b): int { return B::run($b); }'),
            'src/B.php' => G::appClass('B', 'public static function run(A $a): int { return A::run($a); }'),
        ]);
        expect(array_map(static fn(array $g): array => [$g['id'], $g['edgeClass']], G::cycles($this->repo)['groups']))
            ->toBe([['cycle-1', 'runtime']]);
    });

    test('reports a group cyclic in both classes once per class without double-counting modules', function () {
        // Runtime A → B → C → A; type-only A → C → B → A.
        TempDir::write($this->repo, [
            'src/A.php' => G::appClass('A', 'public static function run(C $c): int { return B::run(); }'),
            'src/B.php' => G::appClass('B', 'public static function run(A $a): int { return C::run(); }'),
            'src/C.php' => G::appClass('C', 'public static function run(B $b): int { return A::run(); }'),
        ]);
        $analysis = G::cycles($this->repo);
        expect(array_map(static fn(array $g): array => [$g['id'], $g['edgeClass'], $g['representativePath']], $analysis['groups']))
            ->toBe([
                ['cycle-1', 'runtime', ['src/A.php', 'src/B.php', 'src/C.php', 'src/A.php']],
                ['cycle-2', 'type-only', ['src/A.php', 'src/C.php', 'src/B.php', 'src/A.php']],
            ])
            // Repo-level affected modules are the union across classes: 3, not 6.
            ->and($analysis['affectedModules'])->toBe(3);
        $metrics = G::byId($analysis['metrics']);
        expect($metrics['import-cycle.modules'])->toMatchArray(['value' => 3, 'detail' => ['runtime' => 3, 'typeOnly' => 3]])
            ->and($metrics['import-cycle.density'])->toMatchArray(['numerator' => 3, 'denominator' => 3, 'value' => 1]);
    });
});

describe('analyzeCycles package and repo views', function () {
    test('preserves a cross-package cycle in both package views without double-counting', function () {
        TempDir::write($this->repo, [
            'composer.json' => '{"name": "acme/app", "repositories": [{"type": "path", "url": "packages/*"}]}',
            'packages/a/composer.json' => '{"name": "acme/a", "autoload": {"psr-4": {"Acme\\\\A\\\\": "src/"}}}',
            'packages/b/composer.json' => '{"name": "acme/b", "autoload": {"psr-4": {"Acme\\\\B\\\\": "src/"}}}',
            'packages/a/src/Index.php' => "<?php\nnamespace Acme\\A;\nfinal class Index { public static function run(): int { return \\Acme\\B\\Index::run(); } }\n",
            'packages/b/src/Index.php' => "<?php\nnamespace Acme\\B;\nfinal class Index { public static function run(): int { return \\Acme\\A\\Index::run(); } }\n",
            'packages/b/src/Util.php' => "<?php\nnamespace Acme\\B;\nfinal class Util {}\n",
        ]);
        $analysis = G::cycles($this->repo);
        G::assertContractValid($analysis);
        expect($analysis['groups'])->toBe([
            [
                'id' => 'cycle-1',
                'edgeClass' => 'runtime',
                'members' => ['packages/a/src/Index.php', 'packages/b/src/Index.php'],
                'packages' => ['packages/a', 'packages/b'],
                'representativePath' => ['packages/a/src/Index.php', 'packages/b/src/Index.php', 'packages/a/src/Index.php'],
            ],
        ])->and($analysis['packages'])->toBe([
            ['packagePath' => 'packages/a', 'modules' => 1, 'affectedModules' => 1, 'groups' => ['cycle-1']],
            ['packagePath' => 'packages/b', 'modules' => 2, 'affectedModules' => 1, 'groups' => ['cycle-1']],
        ])
            // Repo view: the union counts each module once across both package views.
            ->and($analysis['affectedModules'])->toBe(2)
            ->and(G::byId($analysis['metrics'])['import-cycle.density'])->toMatchArray(['numerator' => 2, 'denominator' => 3]);
    });
});

describe('analyzeCycles with unresolved graph coverage', function () {
    test('marks every cycle metric incomplete with the graph\'s reason and unresolved count', function () {
        TempDir::write($this->repo, [
            'composer.json' => G::APP_COMPOSER,
            'src/A.php' => cyclesCalls('A', 'B'),
            'src/B.php' => cyclesCalls('B', 'A', 'Missing'),
        ]);
        $analysis = G::cycles($this->repo);
        G::assertContractValid($analysis);
        // The cycle over resolved edges is still measured…
        expect(array_column($analysis['groups'], 'id'))->toBe(['cycle-1']);
        // …but every metric carries the unresolved coverage alongside (SPEC §3.3).
        foreach ($analysis['metrics'] as $metric) {
            expect($metric['state'])->toBe('incomplete')
                ->and($metric['reason'])->toContain('1 local dependency edge(s) could not be resolved');
        }
        expect(G::byId($analysis['metrics'])['import-cycle.groups'])->toMatchArray(['value' => 1])
            ->and(G::byId($analysis['metrics'])['import-cycle.groups']['detail']['unresolvedEdges'])->toBe(1);
    });

    test('an empty graph has a not-applicable density and complete zero counts', function () {
        $metrics = G::byId(G::cycles($this->repo)['metrics']);
        expect($metrics['import-cycle.density'])->toBe(['id' => 'import-cycle.density', 'unit' => 'ratio', 'state' => 'not-applicable'])
            ->and($metrics['import-cycle.groups'])->toMatchArray(['state' => 'complete', 'value' => 0]);
    });
});

describe('analyzeCycles determinism', function () {
    test('produces byte-equal results across graph enumeration order', function () {
        $nodes = array_map(
            static fn(string $path): array => ['path' => $path, 'packagePath' => 'm', 'sourceSet' => 'production'],
            ['m/A.php', 'm/B.php', 'm/C.php', 'm/D.php'],
        );
        $edges = [
            ['m/A.php', 'm/B.php'],
            ['m/B.php', 'm/C.php'],
            ['m/C.php', 'm/A.php'],
            ['m/C.php', 'm/D.php'],
            ['m/D.php', 'm/B.php'],
        ];
        $build = static fn(array $nodeOrder, array $edgeOrder): array => [
            'graph' => [
                'policyVersion' => '2.0.0',
                'root' => '/repo',
                'nodes' => $nodeOrder,
                'edges' => array_map(static fn(array $e): array => [
                    'from' => $e[0],
                    'kind' => 'class',
                    'typeOnly' => false,
                    'specifier' => $e[1],
                    'range' => G::RANGE,
                    'resolution' => ['status' => 'local', 'target' => $e[1]],
                ], $edgeOrder),
                'externals' => [],
                'configs' => [],
                'completeness' => 'complete',
            ],
            'metrics' => [],
            'findings' => [],
        ];
        $reference = AnalyzeCycles::analyzeCycles($build($nodes, $edges));
        $reversed = AnalyzeCycles::analyzeCycles($build(array_reverse($nodes), array_reverse($edges)));
        expect(json_encode($reversed))->toBe(json_encode($reference))
            ->and($reference['groups'])->toBe([
                [
                    'id' => 'cycle-1',
                    'edgeClass' => 'runtime',
                    'members' => ['m/A.php', 'm/B.php', 'm/C.php', 'm/D.php'],
                    'packages' => ['m'],
                    'representativePath' => ['m/A.php', 'm/B.php', 'm/C.php', 'm/A.php'],
                ],
            ]);
    });
});

describe('analyzeCycles over the validation corpus', function () {
    $corpus = dirname(__DIR__, 2) . '/corpus/fixtures';

    test('the acyclic fixture has no cycle and a complete graph', function () use ($corpus) {
        $analysis = G::cycles($corpus . '/acyclic');
        $metrics = G::byId($analysis['metrics']);
        expect($analysis['groups'])->toBe([])
            ->and($metrics['import-cycle.groups'])->toMatchArray(['state' => 'complete', 'value' => 0])
            ->and($metrics['import-cycle.groups']['detail']['unresolvedEdges'])->toBe(0);
    });

    test('the cyclic fixture has exactly one 4-module runtime cycle and no unresolved edges', function () use ($corpus) {
        $graph = G::graph($corpus . '/cyclic');
        $analysis = AnalyzeCycles::analyzeCycles($graph);
        G::assertContractValid($analysis);
        expect(G::byId($graph['metrics'])['graph.edges.unresolved'])->toMatchArray(['state' => 'complete', 'value' => 0])
            ->and(array_map(static fn(array $g): array => [$g['edgeClass'], $g['members']], $analysis['groups']))->toBe([
                ['runtime', ['src/Handler.php', 'src/Repository.php', 'src/Service.php', 'src/Store.php']],
            ])
            ->and($analysis['groups'][0]['representativePath'])
            ->toBe(['src/Handler.php', 'src/Service.php', 'src/Repository.php', 'src/Store.php', 'src/Handler.php']);
        $metrics = G::byId($analysis['metrics']);
        expect($metrics['import-cycle.groups'])->toMatchArray(['state' => 'complete', 'value' => 1])
            ->and($metrics['import-cycle.modules'])->toMatchArray(['state' => 'complete', 'value' => 4])
            ->and($metrics['import-cycle.density'])->toMatchArray(['state' => 'complete', 'value' => 1]);
    });
});
