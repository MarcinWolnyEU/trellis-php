<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\NodeFinder;
use Trellis\Discovery\Inventory as DiscoveryInventory;
use Trellis\Syntax\FileSyntax;
use Trellis\Syntax\Inventory;
use Trellis\Syntax\Parse;
use Trellis\Syntax\SyntaxInventory;
use Trellis\Tests\Safeguards\Support\Links;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->repo = TempDir::create('trellis-syntax-');
});

afterEach(function () {
    TempDir::remove($this->repo);
});

/** Discover + build over the temp repo. */
function syntaxBuild(string $repo): SyntaxInventory
{
    return Inventory::buildSyntaxInventory(DiscoveryInventory::discoverSourceInventory($repo));
}

describe('buildSyntaxInventory', function () {
    test('carries discovery ownership and parses every classified file once', function () {
        TempDir::write($this->repo, [
            'composer.json' => '{"name": "acme/app"}',
            'src/Math.php' => "<?php\nfunction add(int \$a, int \$b) {\n\treturn \$a + \$b;\n}\n",
            'src/View.php' => "<?php\n\$view = fn () => '<div>hi</div>';\n",
            'src/MathTest.php' => "<?php\ntest('add', function () {});\n",
        ]);

        $inventory = syntaxBuild($this->repo);
        expect($inventory->compilerVersion)->toBe(Parse::compilerVersion())
            ->and($inventory->compilerVersion)->toMatch('/^\d+\.\d+\.\d+\+php\d+\.\d+$/')
            ->and($inventory->parserVersion)->toBe(Parse::parserVersion())
            ->and($inventory->phpVersion)->toBe(Parse::targetPhpVersion())
            ->and($inventory->root)->toBe($this->repo)
            ->and($inventory->completeness)->toBe('complete')
            ->and($inventory->diagnostics)->toBe([])
            ->and(array_map(fn(FileSyntax $file) => [$file->path, $file->sourceSet], $inventory->files))->toBe([
                ['src/Math.php', 'production'],
                ['src/MathTest.php', 'test'],
                ['src/View.php', 'production'],
            ])
            ->and($inventory->functionCount)->toBe(3);
        foreach ($inventory->files as $file) {
            expect($file->packagePath)->toBe('.');
        }
    });

    test('shares one parse across every derived fact — the reuse contract', function () {
        TempDir::write($this->repo, ['src/Shared.php' => "<?php\nfunction f() {\n\treturn fn () => 1;\n}\n"]);
        $file = syntaxBuild($this->repo)->files[0];
        expect($file->functions)->toHaveCount(2);
        // Every function fact points into the file's single statement list: an
        // analyzer consuming `functions` and one consuming `sourceFile` walk the
        // same tree — no re-parse anywhere in the audit.
        $all = (new NodeFinder())->find($file->sourceFile->statements, fn(Node $node) => true);
        foreach ($file->functions as $fn) {
            expect(in_array($fn->node, $all, true))->toBeTrue();
        }
        expect($file->sourceFile->fileName)->toBe('src/Shared.php');
    });

    test('maps function positions to the real lines of the file', function () {
        TempDir::write($this->repo, [
            'src/Located.php' => "<?php\n// header\nfunction measured(int \$a) {\n\tif (\$a > 0) return \$a;\n\treturn 0;\n}\n",
        ]);
        $inventory = syntaxBuild($this->repo);
        $fn = $inventory->files[0]->functions[0];
        expect($fn->name)->toBe('measured')
            ->and($fn->range)->toBe([
                'start' => ['line' => 3, 'column' => 1],
                'end' => ['line' => 6, 'column' => 2],
            ])
            ->and($inventory->files[0]->lines['code'])->toBe(4);
    });

    test('marks the audit incomplete with located diagnostics when a file fails to parse', function () {
        TempDir::write($this->repo, [
            'src/Ok.php' => "<?php\nconst OK = 1;\n",
            'src/Broken.php' => "<?php\n\$x = ;\n",
        ]);
        $inventory = syntaxBuild($this->repo);
        expect($inventory->completeness)->toBe('incomplete')
            ->and($inventory->diagnostics)->toHaveCount(1)
            ->and($inventory->diagnostics[0]['path'])->toBe('src/Broken.php')
            ->and($inventory->diagnostics[0]['code'])->toBe('parse-error')
            ->and($inventory->diagnostics[0]['range']['start']['line'])->toBe(2)
            // The broken file still contributes a (partial) analysis.
            ->and(array_map(fn(FileSyntax $file) => $file->path, $inventory->files))->toContain('src/Broken.php');
    });

    test('sorts diagnostics across files by path, then line, then column', function () {
        TempDir::write($this->repo, [
            'src/B.php' => "<?php\n\$x = ;\n",
            'src/A.php' => "<?php\n\$y = ;\n",
        ]);
        $paths = array_column(syntaxBuild($this->repo)->diagnostics, 'path');
        expect($paths)->toBe(['src/A.php', 'src/B.php']);
    });

    test('surfaces a read failure as a read-error diagnostic, never a throw', function () {
        TempDir::write($this->repo, ['src/Vanishing.php' => "<?php\nconst V = 1;\n"]);
        $discovered = DiscoveryInventory::discoverSourceInventory($this->repo);
        unlink($this->repo . '/src/Vanishing.php');
        $inventory = Inventory::buildSyntaxInventory($discovered);
        expect($inventory->completeness)->toBe('incomplete')
            ->and($inventory->diagnostics[0]['code'])->toBe('read-error')
            ->and($inventory->diagnostics[0]['message'])->toBe('could not read src/Vanishing.php; analyzed as empty')
            ->and($inventory->files[0]->functions)->toBe([])
            ->and($inventory->files[0]->lines)->toBe(['total' => 1, 'code' => 0, 'commentOnly' => 0, 'blank' => 1]);
    });

    test('counts a source over the size cap but never reads or parses it (trellis-php hardening)', function () {
        TempDir::write($this->repo, [
            'src/Small.php' => "<?php\nfunction small() {}\n",
            'src/Huge.php' => "<?php\nfunction huge() {}\n" . str_repeat('// padding padding padding padding padding\n', intdiv(Inventory::MAX_SOURCE_BYTES, 40) + 1),
        ]);
        $inventory = syntaxBuild($this->repo);
        expect(array_map(static fn(FileSyntax $f): string => $f->path, $inventory->files))->toBe(['src/Huge.php', 'src/Small.php'])
            ->and($inventory->completeness)->toBe('incomplete')
            ->and($inventory->diagnostics[0]['path'])->toBe('src/Huge.php')
            ->and($inventory->diagnostics[0]['code'])->toBe('read-error')
            ->and($inventory->diagnostics[0]['message'])->toContain('-byte source limit; analyzed as empty')
            ->and($inventory->files[0]->functions)->toBe([])
            ->and(count($inventory->files[1]->functions))->toBe(1);
    });

    test('never reads a discovered file that resolves outside the root (trellis-php hardening)', function () {
        $outside = TempDir::create('trellis-syntax-outside-');
        try {
            TempDir::write($outside, ['secret.php' => "<?php\nfunction secret() {}\n"]);
            TempDir::write($this->repo, ['src/Leak.php' => "<?php\n"]);
            $discovered = DiscoveryInventory::discoverSourceInventory($this->repo);
            unlink($this->repo . '/src/Leak.php'); // a file swapped for a link after discovery
            Links::orSkip($outside . '/secret.php', $this->repo . '/src/Leak.php');
            $inventory = Inventory::buildSyntaxInventory($discovered);
            expect($inventory->diagnostics[0]['message'])->toContain('resolves outside the audited workspace')
                ->and($inventory->files[0]->functions)->toBe([]);
        } finally {
            TempDir::remove($outside);
        }
    });

    test('gives declaration-only files a finite empty inventory', function () {
        TempDir::write($this->repo, [
            'stubs/Ambient.php' => "<?php\ninterface Ambient { public function ambient(int \$x): void; }\nabstract class Base { abstract public function run(): void; }\n",
        ]);
        $inventory = syntaxBuild($this->repo);
        $file = $inventory->files[0];
        expect($file->sourceSet)->toBe('declaration-only')
            ->and($file->functions)->toBe([])
            ->and($file->signatureCount)->toBe(1)
            ->and($file->lines['code'])->toBe(2)
            ->and($inventory->completeness)->toBe('complete');
    });

    test('records each file\'s declared namespaces and symbols', function () {
        TempDir::write($this->repo, ['src/Kernel.php' => "<?php\nnamespace App\\Http;\nfinal class Kernel {}\nfunction boot() {}\n"]);
        $file = syntaxBuild($this->repo)->files[0];
        expect($file->namespaces)->toBe(['App\\Http'])
            ->and(array_map(fn(array $s) => [$s['kind'], $s['name']], $file->symbols))->toBe([
                ['class', 'App\\Http\\Kernel'],
                ['function', 'App\\Http\\boot'],
            ]);
    });

    test('is deterministic — two builds over the same tree agree on every fact', function () {
        TempDir::write($this->repo, [
            'src/B.php' => "<?php\n\$b = fn () => 2;\n",
            'src/A.php' => "<?php\nfunction a() {\n\treturn b() + 1;\n}\n",
        ]);
        $project = fn(SyntaxInventory $inventory) => array_map(fn(FileSyntax $file) => [
            'path' => $file->path,
            'lines' => $file->lines,
            'signatures' => $file->signatureCount,
            'functions' => array_map(fn($fn) => [
                'identity' => $fn->identity,
                'kind' => $fn->kind,
                'name' => $fn->name,
                'depth' => $fn->depth,
                'parentIndex' => $fn->parentIndex,
                'range' => $fn->range,
                'bodyRange' => $fn->bodyRange,
            ], $file->functions),
        ], $inventory->files);
        $first = syntaxBuild($this->repo);
        $second = syntaxBuild($this->repo);
        expect($project($first))->toBe($project($second))
            ->and($first->completeness)->toBe($second->completeness);
    });
});
