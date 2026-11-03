<?php

declare(strict_types=1);

use Trellis\Contract\Finding;
use Trellis\Contract\Metric;
use Trellis\Discovery\Inventory as DiscoveryInventory;
use Trellis\Metrics\Analyze;
use Trellis\Support\Json;
use Trellis\Syntax\Inventory as SyntaxInventoryBuilder;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->repo = TempDir::create('trellis-metrics-');
});

afterEach(function () {
    TempDir::remove($this->repo);
});

/** Discover, parse, and analyze `$repo`. */
function metricsCoreAnalyze(string $repo): array
{
    return Analyze::analyzeComplexity(
        SyntaxInventoryBuilder::buildSyntaxInventory(DiscoveryInventory::discoverSourceInventory($repo)),
    );
}

/**
 * Index `$metrics` by id for direct lookups.
 *
 * @param list<array<string, mixed>> $metrics
 * @return array<string, array<string, mixed>>
 */
function metricsCoreById(array $metrics): array
{
    $byId = [];
    foreach ($metrics as $metric) {
        $byId[$metric['id']] = $metric;
    }

    return $byId;
}

/**
 * Hand-calculated hotspot: 9 code lines (the `<?php` tag shares line 1 with
 * the signature), decisions = 5 ifs × 2 (if + &&) → CC 11 > 10 (eroded),
 * mass = 11 × √9 = 33.
 */
function metricsCoreHotFunction(string $name = 'hot'): string
{
    return "<?php function {$name}(int \$a, int \$b) {\n" // 1
        . "\t\$s = \$a + \$b;\n" // 2
        . "\tif (\$a > 0 && \$b > 0) return 1;\n" // 3
        . "\tif (\$a > 1 && \$b > 1) return 2;\n" // 4
        . "\tif (\$a > 2 && \$b > 2) return 3;\n" // 5
        . "\tif (\$a > 3 && \$b > 3) return 4;\n" // 6
        . "\tif (\$a > 4 && \$b > 4) return 5;\n" // 7
        . "\treturn \$s;\n" // 8
        . "}\n"; // 9
}

/** Hand-calculated calm function: 9 code lines, no decisions → CC 1, mass = 1 × √9 = 3. */
function metricsCoreCalmFunction(): string
{
    return "<?php function calm() {\n" // 1
        . "\t\$a = 1;\n" // 2
        . "\t\$b = 2;\n" // 3
        . "\t\$c = \$a + \$b;\n" // 4
        . "\t\$d = \$c * 2;\n" // 5
        . "\t\$e = \$d - 1;\n" // 6
        . "\t\$f = \$e + \$a;\n" // 7
        . "\treturn \$f;\n" // 8
        . "}\n"; // 9
}

/** Second hotspot shape: 8 code lines, 10 case clauses → CC 11 (eroded), mass = 11 × √8 ≈ 31.113. */
function metricsCoreSwitchFunction(): string
{
    return "<?php function zap(int \$a): int {\n" // 1
        . "\tswitch (\$a) {\n" // 2
        . "\t\tcase 1: return 1; case 2: return 2; case 3: return 3;\n" // 3
        . "\t\tcase 4: return 4; case 5: return 5; case 6: return 6;\n" // 4
        . "\t\tcase 7: return 7; case 8: return 8; case 9: return 9;\n" // 5
        . "\t\tcase 10: return 10; default: return 0;\n" // 6
        . "\t}\n" // 7
        . "}\n"; // 8
}

describe('analyzeComplexity', function () {
    test('measures production and test source separately with hand-calculated values', function () {
        TempDir::write($this->repo, [
            'composer.json' => '{"name": "acme/app"}',
            // 4 code lines, one if → CC 2, mass = 2 × √4 = 4, nesting 1.
            'src/F.php' => "<?php function f(int \$a) {\n\tif (\$a > 0) return \$a;\n\treturn 0;\n}\n",
            // 1 code line, no decisions → CC 1, mass = 1 × √1 = 1.
            'tests/FTest.php' => "<?php test('f', function () { expect(1)->toBe(1); });\n",
        ]);

        $analysis = metricsCoreAnalyze($this->repo);

        expect($analysis['scopes']['production']['functionCount'])->toBe(1)
            ->and($analysis['scopes']['production']['mass'])->toEqual(4)
            ->and($analysis['scopes']['production']['erodedShare'])->toEqual(0)
            ->and($analysis['scopes']['test']['functionCount'])->toBe(1)
            ->and($analysis['scopes']['test']['mass'])->toEqual(1);

        $f = array_values(array_filter($analysis['functions'], static fn(array $fn): bool => $fn['name'] === 'f'))[0];
        expect($f)->toMatchArray([
            'path' => 'src/F.php',
            'sourceSet' => 'production',
            'cc' => 2,
            'maxNesting' => 1,
            'sloc' => 4,
            'mass' => 4,
            'eroded' => false,
        ]);

        $metrics = metricsCoreById($analysis['metrics']);
        expect($metrics['complexity.functions.production'])->toMatchArray([
            'state' => 'complete',
            'value' => 1,
            'unit' => 'count',
            'detail' => ['files' => 1, 'sloc' => 4],
        ])
            ->and($metrics['complexity.cc.p50.production'])->toMatchArray(['state' => 'complete', 'value' => 2])
            ->and($metrics['complexity.cc.max.production'])->toMatchArray(['value' => 2])
            ->and($metrics['complexity.nesting.max.production'])->toMatchArray(['value' => 1])
            ->and($metrics['erosion.eroded-share.production'])->toMatchArray([
                'state' => 'complete',
                'value' => 0,
                'numerator' => 0,
                'denominator' => 4,
            ])
            // The test scope carries its own, separate numbers.
            ->and($metrics['complexity.functions.test'])->toMatchArray(['value' => 1])
            ->and($metrics['erosion.eroded-share.test'])->toMatchArray(['value' => 0, 'denominator' => 1])
            ->and($analysis['findings'])->toBe([]);
    });

    test('aggregates repo scope from summed masses, never averaged package shares', function () {
        TempDir::write($this->repo, [
            'composer.json' => Json::encode([
                'name' => 'acme/mono',
                'repositories' => [['type' => 'path', 'url' => 'packages/*']],
            ]),
            'packages/big/composer.json' => '{"name": "acme/big"}',
            'packages/big/src/Hot.php' => metricsCoreHotFunction(), // mass 33, all eroded
            'packages/small/composer.json' => '{"name": "acme/small"}',
            'packages/small/src/Calm.php' => metricsCoreCalmFunction(), // mass 3, none eroded
        ]);

        $analysis = metricsCoreAnalyze($this->repo);
        $scope = $analysis['scopes']['production'];

        // Summed masses: share = 33/36 ≈ 0.9167; averaging package shares
        // would give (1 + 0)/2 = 0.5 — the dilution SPEC §5.2 forbids.
        expect($scope['mass'])->toEqual(36)
            ->and($scope['erodedMass'])->toEqual(33)
            ->and($scope['erodedShare'])->toBe(33 / 36)
            ->and($scope['erodedShare'])->not->toBe(0.5)
            ->and($scope['packages'])->toEqual([
                [
                    'packagePath' => 'packages/big',
                    'files' => 1,
                    'sloc' => 9,
                    'functionCount' => 1,
                    'mass' => 33,
                    'erodedMass' => 33,
                    'erodedCount' => 1,
                    'erodedShare' => 1,
                ],
                [
                    'packagePath' => 'packages/small',
                    'files' => 1,
                    'sloc' => 9,
                    'functionCount' => 1,
                    'mass' => 3,
                    'erodedMass' => 0,
                    'erodedCount' => 0,
                    'erodedShare' => 0,
                ],
            ])
            ->and(array_keys($scope['packages'][0]))->toBe(
                ['packagePath', 'files', 'sloc', 'functionCount', 'mass', 'erodedMass', 'erodedCount', 'erodedShare'],
            );

        $share = metricsCoreById($analysis['metrics'])['erosion.eroded-share.production'];
        expect($share)->toMatchArray([
            'state' => 'complete',
            'value' => 0.916667,
            'numerator' => 33,
            'denominator' => 36,
        ])
            ->and($share['detail']['thresholdCc'])->toBe(10)
            ->and($share['detail']['packages'])->toBe([
                ['packagePath' => 'packages/big', 'functions' => 1, 'mass' => 33, 'erodedMass' => 33, 'erodedShare' => 1],
                ['packagePath' => 'packages/small', 'functions' => 1, 'mass' => 3, 'erodedMass' => 0, 'erodedShare' => 0],
            ]);
    });

    test('gives function-free scopes finite counts and not-applicable distributions', function () {
        TempDir::write($this->repo, [
            'composer.json' => '{"name": "acme/app"}',
            'tests/OnlyTest.php' => "<?php \$x = 1;\n",
        ]);

        $analysis = metricsCoreAnalyze($this->repo);
        $metrics = metricsCoreById($analysis['metrics']);

        foreach (['production', 'test'] as $set) {
            expect($metrics["complexity.functions.{$set}"])->toMatchArray(['state' => 'complete', 'value' => 0])
                ->and($metrics["erosion.mass.{$set}"])->toMatchArray(['state' => 'complete', 'value' => 0])
                ->and($metrics["erosion.eroded-count.{$set}"])->toMatchArray(['state' => 'complete', 'value' => 0]);
            foreach ([
                "complexity.cc.p50.{$set}",
                "complexity.cc.p90.{$set}",
                "complexity.cc.max.{$set}",
                "complexity.nesting.max.{$set}",
                "erosion.eroded-share.{$set}",
            ] as $id) {
                $metric = $metrics[$id];
                expect($metric['state'])->toBe('not-applicable', $id)
                    ->and(array_key_exists('value', $metric))->toBeFalse($id)
                    ->and(array_key_exists('reason', $metric))->toBeFalse($id);
            }
            // A 0/0 share carries no numerator/denominator pair.
            expect(array_key_exists('numerator', $metrics["erosion.eroded-share.{$set}"]))->toBeFalse()
                ->and($metrics["erosion.eroded-share.{$set}"]['detail'])->toBe(['thresholdCc' => 10, 'packages' => $set === 'test' ? [[
                    'packagePath' => '.',
                    'functions' => 0,
                    'mass' => 0,
                    'erodedMass' => 0,
                    'erodedShare' => null,
                ]] : []]);
        }
        expect($analysis['findings'])->toBe([]);
    });

    test('flags scopes with parse diagnostics as incomplete with partial values', function () {
        TempDir::write($this->repo, [
            'composer.json' => '{"name": "acme/app"}',
            'src/Broken.php' => "<?php function broken( {\n",
            'tests/OkTest.php' => "<?php test('ok', function () { expect(1)->toBe(1); });\n",
        ]);

        $analysis = metricsCoreAnalyze($this->repo);
        $metrics = metricsCoreById($analysis['metrics']);

        $functions = $metrics['complexity.functions.production'];
        expect($functions['state'])->toBe('incomplete')
            ->and($functions['reason'])->toContain('1 production file(s)')
            ->and($functions['reason'])->toBe('1 production file(s) produced parse diagnostics; values are partial')
            // Partial values stay visible; a missing sample is incomplete, never not-applicable.
            ->and($functions)->toHaveKey('value')
            ->and($metrics['complexity.cc.max.production']['state'])->toBe('incomplete')
            // The test scope is untouched and stays complete.
            ->and($metrics['complexity.functions.test']['state'])->toBe('complete')
            ->and($metrics['erosion.eroded-share.test'])->toMatchArray(['state' => 'complete'])
            ->and($analysis['scopes']['production']['diagnosticFiles'])->toBe(['src/Broken.php']);
        foreach ($analysis['metrics'] as $metric) {
            expect(Metric::metricValue()->safeParse($metric)->success)->toBeTrue($metric['id']);
        }
    });

    test('ranks hotspots by mass with exact paths, ranges, and per-set facts', function () {
        TempDir::write($this->repo, [
            'composer.json' => '{"name": "acme/app"}',
            'src/hot.php' => metricsCoreHotFunction(), // mass 33, production
            'src/zap.php' => metricsCoreSwitchFunction(), // mass 11√8 ≈ 31.113, production
            'src/hot.test.php' => metricsCoreHotFunction('hotCase'), // mass 33, test
        ]);

        $analysis = metricsCoreAnalyze($this->repo);

        // Deterministic order: mass desc, ties by path ("src/hot.php" < "src/hot.test.php").
        expect(array_column($analysis['findings'], 'path'))->toBe(['src/hot.php', 'src/hot.test.php', 'src/zap.php'])
            ->and($analysis['findings'][0])->toMatchArray([
                'kind' => 'complexity.hotspot',
                'summary' => 'CC 11, mass 33, nesting 1, SLOC 9',
            ])
            ->and($analysis['findings'][0]['range']['start']['line'])->toBe(1)
            ->and($analysis['findings'][0]['range']['end']['line'])->toBe(9)
            ->and($analysis['findings'][0]['facts'])->toBe([
                'rank' => 1,
                'name' => 'hot',
                'functionKind' => 'function-declaration',
                'sourceSet' => 'production',
                'cc' => 11,
                'maxNesting' => 1,
                'sloc' => 9,
                'mass' => 33,
            ])
            ->and($analysis['findings'][1]['range']['start']['line'])->toBe(1)
            ->and($analysis['findings'][1]['range']['end']['line'])->toBe(9)
            ->and($analysis['findings'][1]['facts'])->toMatchArray(['rank' => 2, 'name' => 'hotCase', 'sourceSet' => 'test'])
            ->and($analysis['findings'][2]['range']['start']['line'])->toBe(1)
            ->and($analysis['findings'][2]['range']['end']['line'])->toBe(8)
            ->and($analysis['findings'][2]['facts'])->toMatchArray([
                'rank' => 3,
                'name' => 'zap',
                'sourceSet' => 'production',
                'mass' => 31.113,
            ])
            ->and($analysis['findings'][2]['summary'])->toBe('CC 11, mass 31.113, nesting 1, SLOC 8')
            ->and(array_keys($analysis['findings'][0]))->toBe(['kind', 'path', 'range', 'identity', 'summary', 'facts']);
        foreach ($analysis['findings'] as $finding) {
            expect(Finding::finding()->safeParse($finding)->success)->toBeTrue($finding['path']);
        }
    });

    test('emits metrics sorted by id with no reason on complete metrics', function () {
        TempDir::write($this->repo, [
            'composer.json' => '{"name": "acme/app"}',
            'src/F.php' => "<?php function f() {\n\treturn 1;\n}\n",
        ]);

        $analysis = metricsCoreAnalyze($this->repo);
        $ids = array_column($analysis['metrics'], 'id');
        $sorted = $ids;
        usort($sorted, strcmp(...));
        expect($ids)->toBe($sorted)
            ->and($ids)->toBe([
                'complexity.cc.max.production',
                'complexity.cc.max.test',
                'complexity.cc.p50.production',
                'complexity.cc.p50.test',
                'complexity.cc.p90.production',
                'complexity.cc.p90.test',
                'complexity.functions.production',
                'complexity.functions.test',
                'complexity.nesting.max.production',
                'complexity.nesting.max.test',
                'erosion.eroded-count.production',
                'erosion.eroded-count.test',
                'erosion.eroded-share.production',
                'erosion.eroded-share.test',
                'erosion.mass.production',
                'erosion.mass.test',
            ]);
        foreach ($analysis['metrics'] as $metric) {
            if ($metric['state'] === 'complete') {
                expect(array_key_exists('reason', $metric))->toBeFalse($metric['id']);
            }
            expect(Metric::metricValue()->safeParse($metric)->success)->toBeTrue($metric['id']);
        }
        $units = array_column($analysis['metrics'], 'unit', 'id');
        expect($units['complexity.functions.production'])->toBe('count')
            ->and($units['complexity.cc.p50.production'])->toBe('cc')
            ->and($units['complexity.nesting.max.production'])->toBe('depth')
            ->and($units['erosion.mass.production'])->toBe('mass')
            ->and($units['erosion.eroded-count.production'])->toBe('count')
            ->and($units['erosion.eroded-share.production'])->toBe('ratio')
            ->and(array_keys(metricsCoreById($analysis['metrics'])['erosion.eroded-share.production']))
            ->toBe(['id', 'unit', 'state', 'value', 'numerator', 'denominator', 'detail']);
    });

    test('ignores generated, vendored and declaration-only source', function () {
        TempDir::write($this->repo, [
            'composer.json' => '{"name": "acme/app"}',
            'src/F.php' => "<?php function f() {\n\treturn 1;\n}\n",
            'src/generated/G.php' => metricsCoreHotFunction('gen'),
            'third_party/lib/L.php' => metricsCoreHotFunction('lib'),
            'stubs/S.php' => metricsCoreHotFunction('stub'),
        ]);

        $analysis = metricsCoreAnalyze($this->repo);
        expect(array_column($analysis['functions'], 'name'))->toBe(['f'])
            ->and($analysis['findings'])->toBe([])
            ->and($analysis['scopes']['production']['files'])->toBe(1);
    });

    test('is reproducible: the same inventory yields an equal measurement', function () {
        TempDir::write($this->repo, [
            'composer.json' => '{"name": "acme/app"}',
            'src/Hot.php' => metricsCoreHotFunction(),
            'src/Calm.php' => metricsCoreCalmFunction(),
        ]);

        $inventory = SyntaxInventoryBuilder::buildSyntaxInventory(DiscoveryInventory::discoverSourceInventory($this->repo));
        $first = Analyze::analyzeComplexity($inventory);
        expect(Analyze::analyzeComplexity($inventory))->toBe($first)
            ->and(Json::encode(Analyze::analyzeComplexity($inventory)))->toBe(Json::encode($first));
    });
});
