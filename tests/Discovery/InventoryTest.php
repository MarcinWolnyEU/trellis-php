<?php

declare(strict_types=1);

use Trellis\Discovery\Inventory;
use Trellis\Support\Json;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->repo = TempDir::create('trellis-inv-');
});

afterEach(function () {
    TempDir::remove($this->repo);
});

/** Write `content` to `relPath` under the temp repo, creating parent dirs. */
function discoveryPut(string $repo, string $relPath, string $content = ''): void
{
    TempDir::write($repo, [$relPath => $content]);
}

/** `json_encode` of a composer.json document. */
function discoveryComposerJson(array $manifest): string
{
    return Json::encode($manifest);
}

/** Create a symlink or skip the test where the platform forbids it (e.g. Windows without privileges). */
function discoverySymlinkOrSkip(string $target, string $link): void
{
    set_error_handler(static fn(): bool => true);
    try {
        $created = symlink($target, $link);
    } finally {
        restore_error_handler();
    }
    if (!$created) {
        test()->markTestSkipped('symlinks are not available on this platform/account');
    }
}

describe('discoverSourceInventory single package (non-Git tree)', function () {
    test('classifies production and test under the root package', function () {
        discoveryPut($this->repo, 'composer.json', discoveryComposerJson(['name' => 'acme/app']));
        discoveryPut($this->repo, 'src/Index.php', "<?php\nconst X = 1;\n");
        discoveryPut($this->repo, 'src/View.php', "<?php\nfunction v() { return null; }\n");
        discoveryPut($this->repo, 'src/IndexTest.php', "<?php\ntest('x', fn () => null);\n");

        $inv = Inventory::discoverSourceInventory($this->repo);
        expect($inv->packages)->toBe([['path' => '.', 'name' => 'acme/app', 'hasManifest' => true, 'declared' => true]])
            ->and($inv->files)->toBe([
                ['path' => 'src/Index.php', 'sourceSet' => 'production', 'packagePath' => '.', 'rule' => 'default:production'],
                ['path' => 'src/IndexTest.php', 'sourceSet' => 'test', 'packagePath' => '.', 'rule' => 'default:test'],
                ['path' => 'src/View.php', 'sourceSet' => 'production', 'packagePath' => '.', 'rule' => 'default:production'],
            ]);
    });

    test('a repo without composer.json still inventories under an implicit root package', function () {
        discoveryPut($this->repo, 'src/a.php', "<?php\n");
        $inv = Inventory::discoverSourceInventory($this->repo);
        expect($inv->packages)->toBe([['path' => '.', 'hasManifest' => false, 'declared' => false]])
            ->and($inv->files[0]['packagePath'])->toBe('.');
    });

    test('uncommitted files are seen identically — no Git is consulted', function () {
        discoveryPut($this->repo, 'src/dirty.php', "<?php\n// uncommitted\n");
        $inv = Inventory::discoverSourceInventory($this->repo);
        expect(array_column($inv->files, 'path'))->toBe(['src/dirty.php']);
    });

    test('reports the absolute root with forward slashes', function () {
        $inv = Inventory::discoverSourceInventory($this->repo);
        expect($inv->root)->toBe($this->repo)
            ->and($inv->root)->not->toContain('\\');
    });

    test('an unreadable root is an operational error', function () {
        expect(fn() => Inventory::discoverSourceInventory($this->repo . '/missing'))
            ->toThrow(RuntimeException::class);
    });
});

describe('discoverSourceInventory nested workspaces', function () {
    test('path-repository packages own their files; nested packages are never double-counted', function () {
        discoveryPut($this->repo, 'composer.json', discoveryComposerJson([
            'name' => 'acme/mono',
            'repositories' => [['type' => 'path', 'url' => 'packages/*']],
        ]));
        discoveryPut($this->repo, 'packages/a/composer.json', discoveryComposerJson(['name' => 'acme/a']));
        discoveryPut($this->repo, 'packages/a/src/A.php', "<?php\n");
        discoveryPut($this->repo, 'packages/b/composer.json', discoveryComposerJson(['name' => 'acme/b']));
        discoveryPut($this->repo, 'packages/b/src/B.php', "<?php\n");
        discoveryPut($this->repo, 'src/Root.php', "<?php\n");

        $inv = Inventory::discoverSourceInventory($this->repo);
        expect(array_column($inv->packages, 'path'))->toBe(['.', 'packages/a', 'packages/b']);
        foreach ($inv->packages as $package) {
            expect($package['declared'])->toBeTrue();
        }
        $owners = array_column($inv->files, 'packagePath', 'path');
        expect($owners['packages/a/src/A.php'])->toBe('packages/a')
            ->and($owners['packages/b/src/B.php'])->toBe('packages/b')
            ->and($owners['src/Root.php'])->toBe('.');
        // Exactly one entry per file — no double counting.
        $paths = array_column($inv->files, 'path');
        expect($paths)->toBe(array_values(array_unique($paths)));
    });

    test('an undeclared nested manifest is still a package boundary', function () {
        discoveryPut($this->repo, 'composer.json', discoveryComposerJson([
            'name' => 'acme/mono',
            'repositories' => [['type' => 'path', 'url' => 'packages/*']],
        ]));
        discoveryPut($this->repo, 'extras/inner/composer.json', discoveryComposerJson(['name' => 'acme/inner']));
        discoveryPut($this->repo, 'extras/inner/src/X.php', "<?php\n");

        $inv = Inventory::discoverSourceInventory($this->repo);
        $inner = array_values(array_filter($inv->packages, fn(array $p) => $p['path'] === 'extras/inner'));
        expect($inner[0]['declared'])->toBeFalse()
            ->and($inv->files[0]['packagePath'])->toBe('extras/inner');
    });

    test('path repositories in keyed form, with ./ prefixes and trailing slashes, declare packages', function () {
        discoveryPut($this->repo, 'composer.json', discoveryComposerJson([
            'name' => 'acme/mono',
            'repositories' => [
                'local' => ['type' => 'path', 'url' => './modules/m/'],
                'packagist' => ['type' => 'composer', 'url' => 'https://repo.example'],
                'outside' => ['type' => 'path', 'url' => '../elsewhere/*'],
            ],
        ]));
        discoveryPut($this->repo, 'modules/m/composer.json', discoveryComposerJson(['name' => 'acme/m']));
        discoveryPut($this->repo, 'modules/n/composer.json', discoveryComposerJson(['name' => 'acme/n']));

        $inv = Inventory::discoverSourceInventory($this->repo);
        $declared = array_column($inv->packages, 'declared', 'path');
        expect($declared['modules/m'])->toBeTrue()
            ->and($declared['modules/n'])->toBeFalse();
    });

    test('a manifest without a name has no name key', function () {
        discoveryPut($this->repo, 'composer.json', '{}');
        discoveryPut($this->repo, 'lib/composer.json', 'not json');
        $inv = Inventory::discoverSourceInventory($this->repo);
        expect($inv->packages)->toBe([
            ['path' => '.', 'hasManifest' => true, 'declared' => true],
            ['path' => 'lib', 'hasManifest' => true, 'declared' => false],
        ]);
    });

    test('a composer.json inside a vendored third_party directory is never a package', function () {
        discoveryPut($this->repo, 'composer.json', discoveryComposerJson(['name' => 'acme/app']));
        discoveryPut($this->repo, 'third_party/acme/lib/composer.json', discoveryComposerJson(['name' => 'acme/lib']));
        discoveryPut($this->repo, 'third_party/acme/lib/src/Lib.php', "<?php\n");

        $inv = Inventory::discoverSourceInventory($this->repo);
        expect(array_column($inv->packages, 'path'))->toBe(['.'])
            ->and($inv->files)->toBe([
                ['path' => 'third_party/acme/lib/src/Lib.php', 'sourceSet' => 'vendored', 'packagePath' => '.', 'rule' => 'default:vendored-dir'],
            ]);
    });
});

describe('discoverSourceInventory Composer install dirs', function () {
    test('every vendor/ directory is a dependency dir: ignored by path, never read', function () {
        discoveryPut($this->repo, 'composer.json', discoveryComposerJson(['name' => 'acme/app']));
        discoveryPut($this->repo, 'vendor/acme/lib/composer.json', discoveryComposerJson(['name' => 'acme/lib']));
        discoveryPut($this->repo, 'vendor/acme/lib/src/Lib.php', "<?php\n");
        discoveryPut($this->repo, 'vendor/acme/lib/gen.py', "pass\n");
        discoveryPut($this->repo, 'packages/a/composer.json', discoveryComposerJson(['name' => 'acme/a']));
        discoveryPut($this->repo, 'packages/a/vendor/x/X.php', "<?php\n");
        discoveryPut($this->repo, 'src/App.php', "<?php\n");

        $inv = Inventory::discoverSourceInventory($this->repo);
        expect(array_column($inv->files, 'path'))->toBe(['src/App.php'])
            ->and(array_column($inv->packages, 'path'))->toBe(['.', 'packages/a'])
            ->and($inv->unsupported)->toBe(['files' => 0, 'byExtension' => []])
            ->and($inv->ignored)->toBe([
                ['path' => 'packages/a/vendor', 'reason' => 'dependency-dir'],
                ['path' => 'vendor', 'reason' => 'dependency-dir'],
            ]);
    });

    test("a manifest's config.vendor-dir is ignored relative to that manifest", function () {
        discoveryPut($this->repo, 'composer.json', discoveryComposerJson([
            'name' => 'acme/app',
            'config' => ['vendor-dir' => 'lib/deps/'],
        ]));
        discoveryPut($this->repo, 'lib/deps/autoload.php', "<?php\n");
        discoveryPut($this->repo, 'lib/deps/acme/x/X.php', "<?php\n");
        discoveryPut($this->repo, 'lib/Own.php', "<?php\n");
        discoveryPut($this->repo, 'apps/web/composer.json', discoveryComposerJson([
            'name' => 'acme/web',
            'config' => ['vendor-dir' => './packages'],
        ]));
        discoveryPut($this->repo, 'apps/web/packages/autoload.php', "<?php\n");
        discoveryPut($this->repo, 'apps/web/packages/y/Y.php', "<?php\n");
        discoveryPut($this->repo, 'apps/web/src/Web.php', "<?php\n");
        discoveryPut($this->repo, 'packages/Kept.php', "<?php\n");

        $inv = Inventory::discoverSourceInventory($this->repo);
        expect(array_column($inv->files, 'path'))->toBe(['apps/web/src/Web.php', 'lib/Own.php', 'packages/Kept.php'])
            ->and($inv->ignored)->toBe([
                ['path' => 'apps/web/packages', 'reason' => 'dependency-dir'],
                ['path' => 'lib/deps', 'reason' => 'dependency-dir'],
            ]);
    });

    test('a config.vendor-dir that holds no Composer install is walked as source (trellis-php hardening)', function () {
        discoveryPut($this->repo, 'composer.json', discoveryComposerJson(['name' => 'acme/app', 'config' => ['vendor-dir' => 'lib']]));
        discoveryPut($this->repo, 'lib/Own.php', "<?php\n");

        $inv = Inventory::discoverSourceInventory($this->repo);
        expect(array_column($inv->files, 'path'))->toBe(['lib/Own.php'])
            ->and($inv->ignored)->toBe([]);
    });

    test('a config.vendor-dir that is or contains an autoload dir never hides it (trellis-php hardening)', function () {
        discoveryPut($this->repo, 'composer.json', discoveryComposerJson([
            'name' => 'acme/app',
            'autoload' => ['psr-4' => ['App\\' => 'src/App/']],
            'config' => ['vendor-dir' => 'src'],
        ]));
        discoveryPut($this->repo, 'src/autoload.php', "<?php\n");
        discoveryPut($this->repo, 'src/App/Kernel.php', "<?php\n");

        $inv = Inventory::discoverSourceInventory($this->repo);
        expect(array_column($inv->files, 'path'))->toBe(['src/App/Kernel.php', 'src/autoload.php'])
            ->and($inv->ignored)->toBe([]);
    });

    test("a nested manifest's config.vendor-dir never reaches above that manifest (trellis-php hardening)", function () {
        discoveryPut($this->repo, 'composer.json', discoveryComposerJson(['name' => 'acme/app']));
        discoveryPut($this->repo, 'src/x/composer.json', discoveryComposerJson(['name' => 'acme/x', 'config' => ['vendor-dir' => '..']]));
        discoveryPut($this->repo, 'src/autoload.php', "<?php\n");
        discoveryPut($this->repo, 'src/Kernel.php', "<?php\n");

        $inv = Inventory::discoverSourceInventory($this->repo);
        expect(array_column($inv->files, 'path'))->toBe(['src/Kernel.php', 'src/autoload.php'])
            ->and($inv->ignored)->toBe([]);
    });

    test('a vendor dir inside an autoload dir is source unless it holds a Composer install (trellis-php hardening)', function () {
        discoveryPut($this->repo, 'composer.json', discoveryComposerJson([
            'name' => 'acme/app',
            'autoload' => ['psr-4' => ['App\\' => 'src/']],
            'autoload-dev' => ['classmap' => ['tools/']],
        ]));
        discoveryPut($this->repo, 'src/vendor/Hidden.php', "<?php\n");
        discoveryPut($this->repo, 'tools/vendor/autoload.php', "<?php\n");
        discoveryPut($this->repo, 'tools/vendor/acme/Lib.php', "<?php\n");
        discoveryPut($this->repo, 'resources/views/vendor/pkg/View.php', "<?php\n");
        discoveryPut($this->repo, 'vendor/acme/Dep.php', "<?php\n");

        $inv = Inventory::discoverSourceInventory($this->repo);
        expect(array_column($inv->files, 'path'))->toBe(['src/vendor/Hidden.php'])
            ->and($inv->ignored)->toBe([
                ['path' => 'resources/views/vendor', 'reason' => 'dependency-dir'],
                ['path' => 'tools/vendor', 'reason' => 'dependency-dir'],
                ['path' => 'vendor', 'reason' => 'dependency-dir'],
            ]);
    });

    test('framework runtime output is excluded build output relative to its package root', function () {
        discoveryPut($this->repo, 'composer.json', discoveryComposerJson(['name' => 'acme/app']));
        discoveryPut($this->repo, 'var/cache/prod/Container.php', "<?php\n");
        discoveryPut($this->repo, 'storage/framework/views/a1.php', "<?php\n");
        discoveryPut($this->repo, 'bootstrap/cache/services.php', "<?php\n");
        discoveryPut($this->repo, 'apps/api/composer.json', discoveryComposerJson(['name' => 'acme/api']));
        discoveryPut($this->repo, 'apps/api/var/cache/dev/C.php', "<?php\n");
        discoveryPut($this->repo, 'src/var/cache/Pool.php', "<?php\n");
        discoveryPut($this->repo, 'var/phpstan/resultCache.php', "<?php\n");

        $inventory = Inventory::discoverSourceInventory($this->repo);
        expect(array_column($inventory->files, 'sourceSet', 'path'))->toBe([
            'src/var/cache/Pool.php' => 'production',
        ])
            ->and($inventory->excluded)->toBe([
                ['path' => 'apps/api/var/cache/dev/C.php', 'reason' => 'build-output'],
                ['path' => 'bootstrap/cache/services.php', 'reason' => 'build-output'],
                ['path' => 'storage/framework/views/a1.php', 'reason' => 'build-output'],
                ['path' => 'var/cache/prod/Container.php', 'reason' => 'build-output'],
                ['path' => 'var/phpstan/resultCache.php', 'reason' => 'build-output'],
            ]);
    });
});

describe('discoverSourceInventory classification scopes', function () {
    test('generated, vendored, and declaration-only defaults apply', function () {
        discoveryPut($this->repo, 'composer.json', discoveryComposerJson(['name' => 'acme/app']));
        discoveryPut($this->repo, 'src/generated/Client.php', "<?php\n");
        discoveryPut($this->repo, 'third_party/lib/V.php', "<?php\n");
        discoveryPut($this->repo, 'stubs/Index.php', "<?php\n");
        discoveryPut($this->repo, '.phpstorm.meta.php/meta.php', "<?php\n");

        $inv = Inventory::discoverSourceInventory($this->repo);
        $sets = array_column($inv->files, 'sourceSet', 'path');
        expect($sets['src/generated/Client.php'])->toBe('generated')
            ->and($sets['third_party/lib/V.php'])->toBe('vendored')
            ->and($sets['stubs/Index.php'])->toBe('declaration-only')
            ->and($sets['.phpstorm.meta.php/meta.php'])->toBe('declaration-only');
    });

    test('config exclude globs and build outputs land in the excluded scope, not the scored sets', function () {
        discoveryPut($this->repo, 'composer.json', discoveryComposerJson(['name' => 'acme/app']));
        discoveryPut($this->repo, 'src/Index.php', "<?php\n");
        discoveryPut($this->repo, 'src/fixtures/Fake.php', "<?php\n");
        discoveryPut($this->repo, 'dist/index.stub.php', "<?php\n");
        discoveryPut($this->repo, 'build/out.php', "<?php\n");

        $inv = Inventory::discoverSourceInventory($this->repo, [
            'source' => ['exclude' => ['src/fixtures/**'], 'classify' => []],
        ]);
        expect(array_column($inv->files, 'path'))->toBe(['src/Index.php'])
            ->and($inv->excluded)->toBe([
                ['path' => 'build/out.php', 'reason' => 'build-output'],
                ['path' => 'dist/index.stub.php', 'reason' => 'build-output'],
                ['path' => 'src/fixtures/Fake.php', 'reason' => 'config-exclude'],
            ]);
    });

    test('config classify overrides assign explicit source sets', function () {
        discoveryPut($this->repo, 'composer.json', discoveryComposerJson(['name' => 'acme/app']));
        discoveryPut($this->repo, 'scripts/tools/build.php', "<?php\n");

        $inv = Inventory::discoverSourceInventory($this->repo, [
            'source' => ['exclude' => [], 'classify' => ['scripts/tools/**' => 'test']],
        ]);
        expect($inv->files[0]['sourceSet'])->toBe('test')
            ->and($inv->files[0]['rule'])->toBe('config:classify:scripts/tools/**');
    });

    test('non-PHP source files and whole non-PHP packages are reported as unsupported', function () {
        discoveryPut($this->repo, 'composer.json', discoveryComposerJson(['name' => 'acme/poly']));
        discoveryPut($this->repo, 'src/Index.php', "<?php\n");
        discoveryPut($this->repo, 'scripts/gen.py', "print(1)\n");
        discoveryPut($this->repo, 'resources/views/home.blade.php', "<div>{{ \$x }}</div>\n");
        discoveryPut($this->repo, 'ios/composer.json', discoveryComposerJson(['name' => 'acme/ios']));
        discoveryPut($this->repo, 'ios/App.swift', "import UIKit\n");

        $inv = Inventory::discoverSourceInventory($this->repo);
        expect($inv->unsupported)->toBe(['files' => 3, 'byExtension' => ['.blade.php' => 1, '.py' => 1, '.swift' => 1]])
            ->and($inv->unsupportedPackages)->toBe(['ios']);
    });

    test('node_modules and dot dirs are ignored by path, never descended into', function () {
        discoveryPut($this->repo, 'composer.json', discoveryComposerJson(['name' => 'acme/app']));
        discoveryPut($this->repo, 'node_modules/dep/index.php', "<?php\n");
        discoveryPut($this->repo, '.hidden/Secret.php', "<?php\n");
        discoveryPut($this->repo, 'src/Real.php', "<?php\n");

        $inv = Inventory::discoverSourceInventory($this->repo);
        expect(array_column($inv->files, 'path'))->toBe(['src/Real.php'])
            ->and($inv->excluded)->toBe([])
            ->and($inv->ignored)->toBe([
                ['path' => '.hidden', 'reason' => 'dot-dir'],
                ['path' => 'node_modules', 'reason' => 'dependency-dir'],
            ]);
    });
});

describe('discoverSourceInventory symlinks', function () {
    test('directory symlinks are not followed and are reported; file symlinks are followed', function () {
        discoveryPut($this->repo, 'real/a.php', "<?php\n");
        discoverySymlinkOrSkip($this->repo . '/real', $this->repo . '/linked');
        discoverySymlinkOrSkip($this->repo . '/real/a.php', $this->repo . '/alias.php');

        $inv = Inventory::discoverSourceInventory($this->repo);
        expect(array_column($inv->files, 'path'))->toBe(['alias.php', 'real/a.php'])
            ->and($inv->ignored)->toBe([['path' => 'linked', 'reason' => 'symlink']]);
    });

    test('a Windows directory junction is reported as a symlink, never followed', function () {
        if (PHP_OS_FAMILY !== 'Windows') {
            test()->markTestSkipped('junctions exist only on Windows');
        }
        discoveryPut($this->repo, 'real/a.php', "<?php\n");
        $target = str_replace('/', '\\', $this->repo . '/real');
        $link = str_replace('/', '\\', $this->repo . '/linked');
        exec('cmd /c mklink /J "' . $link . '" "' . $target . '"', $output, $status);
        if ($status !== 0) {
            test()->markTestSkipped('mklink /J is unavailable');
        }

        try {
            $inv = Inventory::discoverSourceInventory($this->repo);
        } finally {
            rmdir($link); // TempDir::remove cannot unlink a junction
        }
        expect(array_column($inv->files, 'path'))->toBe(['real/a.php'])
            ->and($inv->ignored)->toBe([['path' => 'linked', 'reason' => 'symlink']]);
    });

    test('a file symlink that resolves outside the root is reported, never read (trellis-php hardening)', function () {
        $outside = TempDir::create('trellis-inv-outside-');
        try {
            discoveryPut($outside, 'secret.php', "<?php\nconst SECRET = 'x';\n");
            discoveryPut($this->repo, 'src/a.php', "<?php\n");
            discoverySymlinkOrSkip($outside . '/secret.php', $this->repo . '/src/leak.php');

            $inv = Inventory::discoverSourceInventory($this->repo);
            expect(array_column($inv->files, 'path'))->toBe(['src/a.php'])
                ->and($inv->ignored)->toBe([['path' => 'src/leak.php', 'reason' => 'symlink']]);
        } finally {
            TempDir::remove($outside);
        }
    });

    test('a composer.json symlink that resolves outside the root is never read (trellis-php hardening)', function () {
        $outside = TempDir::create('trellis-inv-outside-');
        try {
            discoveryPut($outside, 'composer.json', discoveryComposerJson(['name' => 'secret/name', 'config' => ['vendor-dir' => 'pkg']]));
            discoveryPut($this->repo, 'pkg/autoload.php', "<?php\n");
            discoveryPut($this->repo, 'pkg/A.php', "<?php\n");
            discoverySymlinkOrSkip($outside . '/composer.json', $this->repo . '/composer.json');

            $inv = Inventory::discoverSourceInventory($this->repo);
            expect(array_column($inv->files, 'path'))->toBe(['pkg/A.php', 'pkg/autoload.php'])
                ->and(array_column($inv->packages, 'name'))->toBe([])
                ->and(Inventory::readManifest($inv->root, $inv->root . '/composer.json'))->toBe([]);
        } finally {
            TempDir::remove($outside);
        }
    });

    test('a broken symlink is reported, not followed', function () {
        discoveryPut($this->repo, 'missing/x.php', "<?php\n");
        discoverySymlinkOrSkip($this->repo . '/missing', $this->repo . '/dangling');
        TempDir::remove($this->repo . '/missing');

        $inv = Inventory::discoverSourceInventory($this->repo);
        expect($inv->ignored)->toBe([['path' => 'dangling', 'reason' => 'symlink']]);
    });
});

describe('discoverSourceInventory determinism', function () {
    test('two runs over the same tree produce identical inventories', function () {
        discoveryPut($this->repo, 'composer.json', discoveryComposerJson([
            'name' => 'acme/app',
            'repositories' => [['type' => 'path', 'url' => 'packages/*']],
        ]));
        discoveryPut($this->repo, 'packages/a/composer.json', discoveryComposerJson(['name' => 'acme/a']));
        discoveryPut($this->repo, 'packages/a/src/A.php', "<?php\n");
        discoveryPut($this->repo, 'src/Z.php', "<?php\n");
        discoveryPut($this->repo, 'src/BTest.php', "<?php\n");
        discoveryPut($this->repo, 'tool.py', "pass\n");

        expect(Inventory::discoverSourceInventory($this->repo))->toEqual(Inventory::discoverSourceInventory($this->repo));
    });
});

describe('toSourceCoverage', function () {
    test('projects per-scope file counts onto the §6.4 contract shape', function () {
        discoveryPut($this->repo, 'composer.json', discoveryComposerJson(['name' => 'acme/app']));
        discoveryPut($this->repo, 'src/Index.php', "<?php\n");
        discoveryPut($this->repo, 'src/IndexTest.php', "<?php\n");
        discoveryPut($this->repo, 'src/generated/G.php', "<?php\n");
        discoveryPut($this->repo, 'dist/bundle.php', "<?php\n");
        discoveryPut($this->repo, 'tool.py', "pass\n");

        expect(Inventory::toSourceCoverage(Inventory::discoverSourceInventory($this->repo)))->toBe([
            'production' => ['files' => 1],
            'test' => ['files' => 1],
            'generated' => ['files' => 1],
            'excluded' => ['files' => 1, 'note' => 'build outputs and config-excluded paths — not analyzed'],
            'unsupported' => ['files' => 1, 'note' => 'non-PHP sources, not analyzed'],
        ]);
    });

    test('empty scopes are omitted beyond the always-present production/test', function () {
        discoveryPut($this->repo, 'src/a.php', "<?php\n");
        expect(Inventory::toSourceCoverage(Inventory::discoverSourceInventory($this->repo)))->toBe([
            'production' => ['files' => 1],
            'test' => ['files' => 0],
        ]);
    });

    test('keeps the contract key order when every scope is populated', function () {
        discoveryPut($this->repo, 'src/A.php', "<?php\n");
        discoveryPut($this->repo, 'third_party/x/V.php', "<?php\n");
        discoveryPut($this->repo, '_ide_helper.php', "<?php\n");
        discoveryPut($this->repo, 'src/a.gen.php', "<?php\n");
        discoveryPut($this->repo, 'build/b.php', "<?php\n");
        discoveryPut($this->repo, 'a.twig', "x\n");

        expect(array_keys(Inventory::toSourceCoverage(Inventory::discoverSourceInventory($this->repo))))->toBe([
            'production', 'test', 'generated', 'vendored', 'declaration-only', 'excluded', 'unsupported',
        ]);
    });
});
