<?php

declare(strict_types=1);

use Trellis\Metrics\AnalyzeDuplication;
use Trellis\Syntax\SyntaxInventory;
use Trellis\Tests\Metrics\Support\DuplicationAccounting;
use Trellis\Tests\Metrics\Support\DuplicationFixtures as Fixtures;

describe('native duplication reference accounting', function () {
    test('counts code-line unions once despite overlapping within-file runs', function () {
        $reference = DuplicationAccounting::referenceScope([Fixtures::sourceFile('a.php', Fixtures::repeatedSource('a'))]);
        expect($reference['codeLines'])->toBe(27)
            ->and($reference['duplicatedLines'])->toBe(24)
            ->and($reference['density'])->toBe(24 / 27);
        $spans = 0;
        foreach ($reference['groups'] as $group) {
            $spans += array_sum(array_column($group['members'], 'lineCount'));
        }
        expect($spans)->toBeGreaterThan($reference['duplicatedLines']);
    });

    test('retains production/test separation and excludes comment-only lines from union numerators', function () {
        $files = [
            Fixtures::sourceFile('a.php', Fixtures::repeatedSource('a')),
            Fixtures::sourceFile('b.php', str_replace(' return $x;', " // comment\n\n return \$x;", Fixtures::repeatedSource('b'))),
            Fixtures::sourceFile('a.test.php', Fixtures::repeatedSource('c'), 'test'),
            Fixtures::sourceFile('b.test.php', Fixtures::repeatedSource('d'), 'test'),
        ];
        $inventory = new SyntaxInventory('/fixture', 'test', 'test', 'test', $files, 4, [], 'complete');
        $actual = AnalyzeDuplication::analyzeDuplication($inventory);
        foreach (['production', 'test'] as $scope) {
            $reference = DuplicationAccounting::referenceScope(array_values(array_filter(
                $files,
                fn($file) => $file->sourceSet === $scope,
            )));
            expect($reference['codeLines'])->toBe(54)
                ->and($reference['duplicatedLines'])->toBe(54)
                ->and($reference['density'])->toBe(1)
                ->and($reference['tokenCount'])->toBe(458);
            foreach ($reference as $key => $value) {
                expect($actual['scopes'][$scope][$key])->toBe($value);
            }
        }
        expect(DuplicationAccounting::referenceScope([]))->toBe([
            'groups' => [],
            'codeLines' => 0,
            'duplicatedLines' => 0,
            'density' => null,
            'tokenCount' => 0,
        ]);
    });
});
