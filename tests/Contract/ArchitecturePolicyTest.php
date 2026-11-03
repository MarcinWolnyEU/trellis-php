<?php

declare(strict_types=1);

use Trellis\Contract\ArchitecturePolicy;

/** The positive controls: an allowed Domain→Shared exception and a forbidden Domain→Ui boundary. */
function domainBoundaryRules(): array
{
    return [
        [
            'kind' => 'boundary',
            'name' => 'domain-may-import-shared',
            'allowance' => 'allowed',
            'edges' => ['runtime'],
            'from' => ['path' => '^src/Domain/'],
            'to' => ['path' => '^src/Shared/'],
        ],
        [
            'kind' => 'boundary',
            'name' => 'domain-must-not-import-ui',
            'allowance' => 'forbidden',
            'edges' => ['runtime', 'type-only'],
            'from' => ['path' => '^src/Domain/'],
            'to' => ['path' => '^src/Ui/'],
        ],
    ];
}

function boundaryFrom(string $path): array
{
    return [
        'kind' => 'boundary',
        'name' => 'b',
        'allowance' => 'forbidden',
        'edges' => ['runtime'],
        'from' => ['path' => $path],
        'to' => ['path' => '^src/'],
    ];
}

describe('deptracProviderRequest schema (declarative rule subset)', function () {
    test('accepts an absent rules block — absence declares nothing, never coherence', function () {
        expect(ArchitecturePolicy::deptracProviderRequest()->parse([]))->toBe([])
            ->and(ArchitecturePolicy::deptracProviderRequest()->parse(['rules' => []]))->toBe(['rules' => []]);
    });

    test('compiles allowed Domain/Shared and forbidden Domain/Ui boundary controls as data', function () {
        $parsed = ArchitecturePolicy::deptracProviderRequest()->parse(['rules' => domainBoundaryRules()]);
        expect($parsed['rules'])->toHaveCount(2)
            ->and($parsed['rules'][1])->toBe(domainBoundaryRules()[1]);
    });

    test('accepts cycle rules that distinguish type-only from runtime edge policies', function () {
        $parsed = ArchitecturePolicy::deptracProviderRequest()->parse(['rules' => [
            ['kind' => 'cycle', 'name' => 'no-runtime-cycles', 'edges' => ['runtime']],
            ['kind' => 'cycle', 'name' => 'no-type-only-cycles', 'edges' => ['type-only']],
            ['kind' => 'cycle', 'name' => 'no-cycles-at-all', 'edges' => ['runtime', 'type-only']],
            ['kind' => 'unresolved', 'name' => 'no-unresolved'],
        ]]);
        expect($parsed['rules'])->toHaveCount(4);
    });

    test('accepts every declared edge kind over both cycle flavors', function () {
        foreach ([['runtime'], ['type-only'], ['runtime', 'type-only']] as $edges) {
            expect(ArchitecturePolicy::architectureRule()->accepts(['kind' => 'cycle', 'name' => 'cycle-rule', 'edges' => $edges]))->toBeTrue();
        }
        expect(ArchitecturePolicy::DEPENDENCY_EDGE_KINDS)->toBe(['runtime', 'type-only'])
            ->and(ArchitecturePolicy::ARCHITECTURE_POLICY_VERSION)->toBe(1);
    });

    test('rejects unknown rule kinds and unknown keys actionably', function () {
        foreach ([
            ['kind' => 'layering', 'name' => 'layers', 'from' => ['path' => '^src/'], 'to' => ['path' => '^src/']],
            ['kind' => 'boundary', 'name' => 'b', 'allowance' => 'forbidden', 'severity' => 'error'],
            ['kind' => 'cycle', 'name' => 'c', 'edges' => ['runtime'], 'path' => '^src/'],
            ['kind' => 'unresolved', 'name' => 'u', 'module' => true],
        ] as $rule) {
            expect(ArchitecturePolicy::architectureRule()->accepts($rule))->toBeFalse();
        }
    });

    test('rejects executable rule files and command-bearing requests — inline data only', function () {
        foreach ([
            ['rules' => 'deptrac.yaml'],
            ['config' => 'deptrac.yaml'],
            ['rules' => [[...boundaryFrom('^src/'), 'name' => 'from-file', 'file' => 'deptrac.yaml']]],
            ['rules' => [['kind' => 'unresolved', 'name' => 'u', 'command' => 'vendor/bin/deptrac analyse']]],
        ] as $request) {
            expect(ArchitecturePolicy::deptracProviderRequest()->accepts($request))->toBeFalse();
        }
    });

    test('rejects a pasted executable deptrac config — the raw tool shape is not the subset', function () {
        $rawDeptracConfig = [
            'deptrac' => [
                'paths' => ['./src'],
                'layers' => [
                    ['name' => 'Domain', 'collectors' => [['type' => 'directory', 'value' => 'src/Domain/.*']]],
                    ['name' => 'Ui', 'collectors' => [['type' => 'directory', 'value' => 'src/Ui/.*']]],
                ],
                'ruleset' => ['Ui' => ['Domain'], 'Domain' => []],
            ],
        ];
        expect(ArchitecturePolicy::deptracProviderRequest()->accepts($rawDeptracConfig))->toBeFalse()
            ->and(ArchitecturePolicy::deptracProviderRequest()->accepts($rawDeptracConfig['deptrac']))->toBeFalse();
    });

    test('rejects unknown scope-selector vocabulary — selectors are exactly a path pattern', function () {
        foreach ([['path' => '^src/', 'orphan' => true], ['circular' => true], []] as $selector) {
            expect(ArchitecturePolicy::architectureRule()->accepts([...boundaryFrom('^src/'), 'from' => $selector]))->toBeFalse();
        }
    });

    test('rejects unanchored, absolute, traversal and uncompileable patterns', function () {
        foreach (['src/Domain/', '^/src/Domain/', '^src/../Domain/', '^src/(', '^', 'x'] as $path) {
            expect(ArchitecturePolicy::architectureRule()->accepts(boundaryFrom($path)))->toBeFalse();
        }
        $result = ArchitecturePolicy::architecturePathPattern()->safeParse('^src/(');
        expect($result->issues()[0]['message'])->toBe('must be a valid regular expression');
    });

    test('compiles accepted patterns for path matching with JS anchoring', function () {
        $pattern = ArchitecturePolicy::compilePattern('^src/Domain/');
        expect($pattern)->not->toBeNull()
            ->and(preg_match((string) $pattern, 'src/Domain/User.php'))->toBe(1)
            ->and(preg_match((string) $pattern, 'lib/src/Domain/User.php'))->toBe(0)
            ->and(ArchitecturePolicy::compilePattern('^src/('))->toBeNull();
    });

    test('rejects patterns beyond the length bound and rule sets beyond the count bound', function () {
        $overlong = '^src/' . str_repeat('a', ArchitecturePolicy::MAX_ARCHITECTURE_PATTERN_LENGTH) . '/';
        expect(ArchitecturePolicy::architectureRule()->accepts(boundaryFrom($overlong)))->toBeFalse();
        $rules = [];
        for ($index = 0; $index <= ArchitecturePolicy::MAX_ARCHITECTURE_RULES; $index++) {
            $rules[] = [
                'kind' => 'boundary',
                'name' => "forbid-layer-{$index}",
                'allowance' => 'forbidden',
                'edges' => ['runtime'],
                'from' => ['path' => '^src/Domain/'],
                'to' => ['path' => "^src/Layer{$index}/"],
            ];
        }
        expect(ArchitecturePolicy::deptracProviderRequest()->accepts(['rules' => $rules]))->toBeFalse()
            ->and(ArchitecturePolicy::deptracProviderRequest()->accepts(['rules' => array_slice($rules, 0, -1)]))->toBeTrue();
    });

    test('rejects ambiguous rule sets — duplicate names', function () {
        $parsed = ArchitecturePolicy::deptracProviderRequest()->safeParse(['rules' => [
            ['kind' => 'unresolved', 'name' => 'no-unresolved'],
            ['kind' => 'unresolved', 'name' => 'no-unresolved'],
        ]]);
        expect($parsed->success)->toBeFalse()
            ->and($parsed->issues()[0]['message'])->toContain('"no-unresolved" is declared twice')
            ->and($parsed->issues()[0]['path'])->toBe(['rules', 1, 'name']);
    });

    test('rejects duplicate rule semantics under different names', function () {
        foreach ([
            [['kind' => 'unresolved', 'name' => 'no-unresolved'], ['kind' => 'unresolved', 'name' => 'no-unresolved-again']],
            [['kind' => 'cycle', 'name' => 'no-cycles', 'edges' => ['runtime']], ['kind' => 'cycle', 'name' => 'no-cycles-alias', 'edges' => ['runtime']]],
            [domainBoundaryRules()[1], [...domainBoundaryRules()[1], 'name' => 'domain-ui-alias']],
        ] as $rules) {
            expect(ArchitecturePolicy::deptracProviderRequest()->accepts(['rules' => $rules]))->toBeFalse();
        }
    });

    test('rejects a forbidden/allowed pair over identical selectors and edge kinds', function () {
        $forbid = [...boundaryFrom('^src/Domain/'), 'name' => 'forbid-domain-ui', 'to' => ['path' => '^src/Ui/']];
        $parsed = ArchitecturePolicy::deptracProviderRequest()->safeParse(['rules' => [
            $forbid,
            [...$forbid, 'name' => 'allow-domain-ui', 'allowance' => 'allowed'],
        ]]);
        expect($parsed->success)->toBeFalse()
            ->and($parsed->issues()[0]['message'])->toContain('cannot be both forbidden and allowed');
    });

    test('keeps distinct-edge rules over the same selectors independent — no false contradiction', function () {
        $forbid = [...boundaryFrom('^src/Domain/'), 'name' => 'forbid-runtime-domain-ui', 'to' => ['path' => '^src/Ui/']];
        expect(ArchitecturePolicy::deptracProviderRequest()->accepts(['rules' => [
            $forbid,
            [...$forbid, 'name' => 'allow-type-only-domain-ui', 'allowance' => 'allowed', 'edges' => ['type-only']],
        ]]))->toBeTrue();
    });

    test('rejects empty, unsorted or duplicated edge-kind lists', function () {
        foreach ([[], ['type-only', 'runtime'], ['runtime', 'runtime'], ['types']] as $edges) {
            expect(ArchitecturePolicy::architectureRule()->accepts(['kind' => 'cycle', 'name' => 'c', 'edges' => $edges]))->toBeFalse();
        }
    });

    test('rejects malformed rule names', function () {
        foreach (['', 'No-Cycles', 'no_cycles', 'noCycles', '3-cycles', 'cycles.'] as $name) {
            expect(ArchitecturePolicy::architectureRule()->accepts(['kind' => 'unresolved', 'name' => $name]))->toBeFalse();
        }
    });
});
