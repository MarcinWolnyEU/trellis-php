<?php

declare(strict_types=1);

use Trellis\Metrics\AnalyzeCycles;
use Trellis\Metrics\GraphAssets;
use Trellis\Tests\Metrics\GraphFixtures as G;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->repo = TempDir::create('trellis-assets-');
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('include target resolution', function () {
    test('resolves exact, inherited and relative non-source targets while retaining missing ones', function () {
        TempDir::write($this->repo, [
            'composer.json' => G::APP_COMPOSER,
            'views/page.phtml' => "<p><?= \$title ?></p>\n",
            'src/partials/header.inc' => "<header></header>\n",
            'config/app.ini' => "debug=0\n",
            'src/Main.php' => "<?php\ninclude __DIR__ . '/../views/page.phtml';\ninclude 'partials/header.inc';\n"
                . "\$ini = require dirname(__DIR__) . '/config/app.ini';\n",
        ]);
        $graph = G::graph($this->repo);
        $metrics = G::byId($graph['metrics']);
        expect($metrics['graph.edges.unresolved']['value'])->toBe(0)
            ->and($metrics['graph.edges.local']['detail']['outOfScope'])->toBe(3)
            ->and(G::byId(AnalyzeCycles::analyzeCycles($graph)['metrics'])['import-cycle.groups']['state'])->toBe('complete')
            ->and(array_filter($graph['findings'], static fn(array $f): bool => $f['kind'] === 'graph.unresolved-import'))->toHaveCount(0);

        TempDir::write($this->repo, [
            'src/Main.php' => "<?php\ninclude __DIR__ . '/missing.phtml';\ninclude 'missing.inc';\n"
                . "include dirname(__DIR__) . '/blocked/logo.svg';\nrequire __DIR__ . '/../vendor/pkg/index.php';\n",
        ]);
        $missing = G::graph($this->repo);
        expect(G::byId($missing['metrics'])['graph.edges.unresolved']['value'])->toBe(3)
            // An include into Composer's install dir is an external, never probed (absent here).
            ->and(G::byId($missing['metrics'])['graph.edges.external']['value'])->toBe(1)
            ->and($missing['graph']['externals'])->toBe([['name' => 'vendor/pkg/index.php', 'edges' => 1]])
            ->and(G::byId(AnalyzeCycles::analyzeCycles($missing)['metrics'])['import-cycle.groups']['state'])->toBe('incomplete');
    });

    test('follows PHP string concatenation exactly', function () {
        $from = '/repo/src/Main.php';
        expect(GraphAssets::includeTarget(['base' => null, 'text' => 'lib/x.php'], $from))->toBe('/repo/src/lib/x.php')
            ->and(GraphAssets::includeTarget(['base' => null, 'text' => '/abs/x.php'], $from))->toBe('/abs/x.php')
            ->and(GraphAssets::includeTarget(['base' => null, 'text' => 'C:\\abs\\x.php'], $from))->toBe('C:/abs/x.php')
            ->and(GraphAssets::includeTarget(['base' => -1, 'text' => ''], $from))->toBe('/repo/src/Main.php')
            ->and(GraphAssets::includeTarget(['base' => 0, 'text' => '/x.php'], $from))->toBe('/repo/src/x.php')
            // `__DIR__ . 'x.php'` has no separator: PHP yields the sibling `srcx.php`.
            ->and(GraphAssets::includeTarget(['base' => 0, 'text' => 'x.php'], $from))->toBe('/repo/srcx.php')
            ->and(GraphAssets::includeTarget(['base' => 2, 'text' => '/x.php'], '/repo/a/b/c/Main.php'))->toBe('/repo/a/x.php');
    });

    test('accepts exact existing files only, never inventing extensions', function () {
        TempDir::write($this->repo, ['views/page.phtml' => "<p></p>\n"]);
        expect(GraphAssets::resolveAsset($this->repo . '/views/page.phtml'))->toBe($this->repo . '/views/page.phtml')
            ->and(GraphAssets::resolveAsset($this->repo . '/views/page'))->toBeNull()
            ->and(GraphAssets::resolveAsset($this->repo . '/views'))->toBeNull()
            ->and(GraphAssets::resolveAsset("bad\0path"))->toBeNull();
    });
});
