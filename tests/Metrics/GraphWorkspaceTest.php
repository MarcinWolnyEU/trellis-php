<?php

declare(strict_types=1);

use Trellis\Metrics\GraphWorkspace;

describe('autoloadPrefixes', function () {
    test('reads psr-4 then psr-0 entries; autoload-dev only when requested', function () {
        $manifest = [
            'autoload' => ['psr-4' => ['App\\' => 'src/'], 'psr-0' => ['Legacy_' => 'lib/']],
            'autoload-dev' => ['psr-4' => ['App\\Tests\\' => ['tests/', 'tests-extra/']]],
        ];
        expect(GraphWorkspace::autoloadPrefixes($manifest, false))->toBe([
            ['style' => 'psr-4', 'prefix' => 'App\\', 'dirs' => ['src/']],
            ['style' => 'psr-0', 'prefix' => 'Legacy_', 'dirs' => ['lib/']],
        ])->and(GraphWorkspace::autoloadPrefixes($manifest, true))->toBe([
            ['style' => 'psr-4', 'prefix' => 'App\\', 'dirs' => ['src/']],
            ['style' => 'psr-0', 'prefix' => 'Legacy_', 'dirs' => ['lib/']],
            ['style' => 'psr-4', 'prefix' => 'App\\Tests\\', 'dirs' => ['tests/', 'tests-extra/']],
        ]);
    });

    test('shapes beyond the documented subset contribute nothing', function () {
        expect(GraphWorkspace::autoloadPrefixes(['autoload' => 'src/'], true))->toBe([])
            ->and(GraphWorkspace::autoloadPrefixes(['autoload' => ['psr-4' => ['src/']]], true))->toBe([])
            ->and(GraphWorkspace::autoloadPrefixes(['autoload' => ['psr-4' => ['A\\' => 7, 'B\\' => ['x/', 3]]]], true))->toBe([])
            ->and(GraphWorkspace::autoloadPrefixes(['autoload' => ['classmap' => ['src/'], 'files' => ['f.php']]], true))->toBe([])
            ->and(GraphWorkspace::autoloadPrefixes([], true))->toBe([]);
    });
});

describe('matchPrefix', function () {
    $entries = [
        ['style' => 'psr-0', 'prefix' => 'App\\Feature\\Deep\\', 'dirs' => ['legacy/']],
        ['style' => 'psr-4', 'prefix' => 'App\\', 'dirs' => ['src/']],
        ['style' => 'psr-4', 'prefix' => 'App\\Feature\\', 'dirs' => ['feature/']],
    ];

    test('PSR-4 wins over PSR-0 and the longest prefix wins within a style', function () use ($entries) {
        expect(GraphWorkspace::matchPrefix($entries, 'App\\Feature\\Flags')['prefix'])->toBe('App\\Feature\\')
            ->and(GraphWorkspace::matchPrefix($entries, 'App\\Feature\\Deep\\X')['prefix'])->toBe('App\\Feature\\')
            ->and(GraphWorkspace::matchPrefix($entries, 'App\\Other')['prefix'])->toBe('App\\')
            ->and(array_column(GraphWorkspace::matchingPrefixes($entries, 'App\\Feature\\Deep\\X'), 'prefix'))
            ->toBe(['App\\Feature\\', 'App\\', 'App\\Feature\\Deep\\']);
    });

    test('matches case-insensitively and rejects non-matches', function () {
        $entries = [['style' => 'psr-4', 'prefix' => 'App\\', 'dirs' => ['src/']]];
        expect(GraphWorkspace::matchPrefix($entries, 'app\\Thing'))->not->toBeNull()
            ->and(GraphWorkspace::matchPrefix($entries, 'Application\\Thing'))->toBeNull()
            ->and(GraphWorkspace::matchPrefix($entries, 'Vendor\\Thing'))->toBeNull()
            ->and(GraphWorkspace::matchPrefix([], 'App\\Thing'))->toBeNull();
    });

    test('an empty prefix (fallback directory) matches every name', function () {
        $entries = [['style' => 'psr-4', 'prefix' => '', 'dirs' => ['src/']]];
        expect(GraphWorkspace::matchPrefix($entries, 'Anything'))->toBe($entries[0]);
    });
});

describe('autoloadCandidates', function () {
    test('PSR-4 strips the prefix; every directory is a candidate', function () {
        $entry = ['style' => 'psr-4', 'prefix' => 'App\\', 'dirs' => ['src/', 'lib', '', './']];
        expect(GraphWorkspace::autoloadCandidates($entry, 'App\\Http\\Kernel'))->toBe([
            'src/Http/Kernel.php',
            'lib/Http/Kernel.php',
            'Http/Kernel.php',
            'Http/Kernel.php',
        ]);
    });

    test('PSR-0 keeps the prefix and maps underscores in the class name to directories', function () {
        $legacy = ['style' => 'psr-0', 'prefix' => 'Twig_', 'dirs' => ['lib/']];
        $namespaced = ['style' => 'psr-0', 'prefix' => 'Acme\\', 'dirs' => ['src']];
        expect(GraphWorkspace::autoloadCandidates($legacy, 'Twig_Node_Text'))->toBe(['lib/Twig/Node/Text.php'])
            ->and(GraphWorkspace::autoloadCandidates($namespaced, 'Acme\\Under_Score\\Big_Class'))
            ->toBe(['src/Acme/Under_Score/Big/Class.php']);
    });
});
