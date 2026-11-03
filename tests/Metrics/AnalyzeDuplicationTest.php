<?php

declare(strict_types=1);

use Trellis\Contract\Finding;
use Trellis\Contract\LineOverlap as LineOverlapSchema;
use Trellis\Contract\Metric;
use Trellis\Metrics\AnalyzeDuplication;
use Trellis\Support\Json;
use Trellis\Tests\Metrics\Support\DuplicationSources as Src;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->repo = TempDir::create('trellis-duplication-analyze-');
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('analyzeDuplication metric emission', function () {
    test('emits sorted per-set metrics with numerator and denominator', function () {
        TempDir::write($this->repo, ['src/a.php' => Src::CLONE_FN, 'src/b.php' => Src::CLONE_FN]);
        $metrics = Src::analyze($this->repo)['metrics'];
        $ids = array_column($metrics, 'id');
        $sorted = $ids;
        sort($sorted, SORT_STRING);
        expect($ids)->toBe($sorted)->and($ids)->toHaveCount(6);
        $byId = Src::byId($metrics);
        expect($byId['duplication.groups.production'])->toBe(['id' => 'duplication.groups.production', 'unit' => 'count', 'state' => 'complete', 'value' => 1])
            ->and($byId['duplication.duplicated-lines.production'])->toBe([
                'id' => 'duplication.duplicated-lines.production',
                'unit' => 'lines',
                'state' => 'complete',
                'value' => 26,
                'numerator' => 26,
                'denominator' => 26,
                'detail' => ['tokenCount' => 206, 'files' => 2],
            ])
            ->and($byId['duplication.density.production'])->toBe([
                'id' => 'duplication.density.production',
                'unit' => 'ratio',
                'state' => 'complete',
                'value' => 1,
                'numerator' => 26,
                'denominator' => 26,
            ]);
        foreach ($metrics as $metric) {
            Metric::metricValue()->parse($metric);
        }
    });

    test('a scope with no code lines has a not-applicable density and finite counts', function () {
        TempDir::write($this->repo, ['src/a.php' => "<?php\n// only a comment\n"]);
        $metrics = Src::analyze($this->repo)['metrics'];
        // Every emitted metric satisfies the §6.1 contract — in particular no
        // numerator/denominator pair may carry a zero denominator.
        foreach ($metrics as $metric) {
            Metric::metricValue()->parse($metric);
        }
        $byId = Src::byId($metrics);
        expect($byId['duplication.density.production'])->toBe(['id' => 'duplication.density.production', 'unit' => 'ratio', 'state' => 'not-applicable'])
            ->and($byId['duplication.groups.production'])->toMatchArray(['state' => 'complete', 'value' => 0])
            ->and($byId['duplication.duplicated-lines.production'])->toMatchArray(['state' => 'complete', 'value' => 0])
            // No code lines → no compatible denominator → the pair is omitted entirely.
            ->and($byId['duplication.duplicated-lines.production'])->not->toHaveKey('denominator')
            ->and($byId['duplication.duplicated-lines.test'])->not->toHaveKey('denominator');
    });

    test('parse diagnostics make the scope incomplete with partial values', function () {
        TempDir::write($this->repo, [
            'src/a.php' => Src::CLONE_FN,
            'src/b.php' => Src::CLONE_FN,
            'src/broken.php' => "<?php\nfunction broken( {\n",
        ]);
        $analysis = Src::analyze($this->repo);
        expect($analysis['scopes']['production']['diagnosticFiles'])->toBe(['src/broken.php']);
        $groups = Src::byId($analysis['metrics'])['duplication.groups.production'];
        expect($groups['state'])->toBe('incomplete')
            ->and($groups['value'])->toBe(1)
            ->and($groups['reason'])->toContain('parse diagnostics');
        foreach ($analysis['metrics'] as $metric) {
            Metric::metricValue()->parse($metric);
        }
    });

    test('emits one finding per clone group with member evidence', function () {
        TempDir::write($this->repo, ['src/a.php' => Src::CLONE_FN, 'src/b.php' => Src::CLONE_FN]);
        $findings = Src::analyze($this->repo)['findings'];
        expect($findings)->toHaveCount(1);
        expect($findings[0])->toBe([
            'kind' => 'duplication.clone-group',
            'path' => 'src/a.php',
            'range' => ['start' => ['line' => 2], 'end' => ['line' => 14]],
            'summary' => '2 copies of 103 normalized tokens',
            'facts' => [
                'groupId' => 'clone-group-1',
                'lineOverlap' => ['version' => 1, 'overlaps' => false, 'memberIndexes' => [], 'spans' => []],
                'sourceSet' => 'production',
                'memberCount' => 2,
                'tokenCount' => 103,
                'members' => [
                    ['path' => 'src/a.php', 'startLine' => 2, 'endLine' => 14],
                    ['path' => 'src/b.php', 'startLine' => 2, 'endLine' => 14],
                ],
            ],
        ]);
        Finding::finding()->parse($findings[0]);
        LineOverlapSchema::lineOverlap()->parse($findings[0]['facts']['lineOverlap']);
    });

    test('reports within-file line overlap of a periodic clone as facts.lineOverlap v1', function () {
        $branches = '';
        for ($i = 0; $i < 24; $i++) {
            $branches .= " if (\$x === {$i}) return " . ($i + 1) . ";\n";
        }
        TempDir::write($this->repo, ['src/a.php' => "<?php\nfunction f(int \$x): int {\n{$branches} return \$x;\n}\n"]);
        $finding = Src::analyze($this->repo)['findings'][0];
        expect($finding['facts']['members'])->toBe([
            ['path' => 'src/a.php', 'startLine' => 3, 'endLine' => 25],
            ['path' => 'src/a.php', 'startLine' => 4, 'endLine' => 26],
        ])->and($finding['facts']['lineOverlap'])->toBe([
            'version' => 1,
            'overlaps' => true,
            'memberIndexes' => [0, 1],
            'spans' => [['path' => 'src/a.php', 'startLine' => 4, 'endLine' => 25]],
        ]);
        LineOverlapSchema::lineOverlap()->parse($finding['facts']['lineOverlap']);
    });
});

describe('analyzeDuplication bounded feasibility', function () {
    test('token-budget exhaustion is incomplete with a reason, never a silent clean result', function () {
        TempDir::write($this->repo, ['src/a.php' => Src::CLONE_FN, 'src/b.php' => Src::CLONE_FN]);
        $analysis = Src::analyze($this->repo, ['budget' => ['maxTokens' => 10, 'maxMatchWork' => 1_000_000]]);
        expect($analysis['scopes']['production']['exhaustion'])->toBe(['kind' => 'token-count', 'limit' => 10, 'phase' => 'input']);
        $byId = Src::byId($analysis['metrics']);
        foreach (['duplication.groups.production', 'duplication.duplicated-lines.production', 'duplication.density.production'] as $id) {
            expect($byId[$id]['state'])->toBe('incomplete')
                ->and($byId[$id])->not->toHaveKey('value')
                ->and($byId[$id]['reason'])->toContain('token budget of 10');
            Metric::metricValue()->parse($byId[$id]);
        }
        expect($byId['duplication.groups.production']['reason'])
            ->toBe('token budget of 10 exceeded (at least 11 observed tokens in production, phase input); duplication not measured');
        expect($analysis['findings'])->toHaveCount(0);
    });

    test('match-work exhaustion is incomplete with no committed values and a located reason', function () {
        TempDir::write($this->repo, ['src/a.php' => Src::CLONE_FN, 'src/b.php' => Src::CLONE_FN]);
        $analysis = Src::analyze($this->repo, ['budget' => ['maxTokens' => 1_000_000, 'maxMatchWork' => 5]]);
        expect($analysis['scopes']['production']['exhaustion'])->toBe(['kind' => 'match-work', 'limit' => 5, 'phase' => 'input']);
        $groups = Src::byId($analysis['metrics'])['duplication.groups.production'];
        expect($groups['state'])->toBe('incomplete')
            ->and($groups)->not->toHaveKey('value')
            ->and($groups['reason'])->toBe('match-work budget of 5 exceeded in input; duplication not measured');
    });

    test('default budgets measure a normal repo completely', function () {
        TempDir::write($this->repo, ['src/a.php' => Src::CLONE_FN, 'src/b.php' => Src::CLONE_FN]);
        $analysis = Src::analyze($this->repo);
        expect($analysis['scopes']['production']['exhaustion'])->toBeNull()
            ->and(Src::byId($analysis['metrics'])['duplication.groups.production']['state'])->toBe('complete');
    });

    test('rejects above-ceiling or malformed budgets as operational errors', function () {
        TempDir::write($this->repo, ['src/a.php' => Src::CLONE_FN]);
        $inventory = Src::inventory($this->repo);
        foreach ([['maxTokens' => 2_000_001, 'maxMatchWork' => 1], ['maxTokens' => 1, 'maxMatchWork' => -1]] as $budget) {
            expect(fn() => AnalyzeDuplication::analyzeDuplication($inventory, ['budget' => $budget]))
                ->toThrow(RangeException::class);
        }
    });
});

describe('analyzeDuplication determinism', function () {
    test('identical content yields byte-equal measurements regardless of creation order', function () {
        TempDir::write($this->repo, ['src/c.php' => Src::CLONE_FN, 'src/a.php' => Src::CLONE_FN, 'src/b.php' => Src::CLONE_FN]);
        $first = Src::analyze($this->repo);
        $second = Src::analyze($this->repo);
        expect(Json::pretty($second))->toBe(Json::pretty($first));
    });
});
