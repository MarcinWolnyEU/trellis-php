<?php

declare(strict_types=1);

use Trellis\Discovery\Classify;

describe('isPhpSource', function () {
    test('recognizes .php including stubs, but not Blade templates or other PHP-adjacent formats', function () {
        expect(Classify::isPhpSource('src/A.php'))->toBeTrue()
            ->and(Classify::isPhpSource('stubs/a.stub.php'))->toBeTrue()
            ->and(Classify::isPhpSource('.phpstorm.meta.php'))->toBeTrue()
            ->and(Classify::isPhpSource('resources/views/home.blade.php'))->toBeFalse()
            ->and(Classify::isPhpSource('views/home.phtml'))->toBeFalse()
            ->and(Classify::isPhpSource('lib/legacy.inc'))->toBeFalse()
            ->and(Classify::isPhpSource('src/a.js'))->toBeFalse();
    });
});

describe('isUnsupportedSource', function () {
    test('counts known non-PHP source extensions, case-insensitively', function () {
        expect(Classify::isUnsupportedSource('main.py'))->toBeTrue()
            ->and(Classify::isUnsupportedSource('App.SWIFT'))->toBeTrue()
            ->and(Classify::isUnsupportedSource('component.tsx'))->toBeTrue()
            ->and(Classify::isUnsupportedSource('views/Home.Blade.PHP'))->toBeTrue()
            ->and(Classify::isUnsupportedSource('src/A.php'))->toBeFalse()
            ->and(Classify::isUnsupportedSource('README.md'))->toBeFalse()
            ->and(Classify::isUnsupportedSource('Makefile'))->toBeFalse();
    });

    test('every listed extension is recognized', function () {
        foreach (Classify::UNSUPPORTED_SOURCE_EXTENSIONS as $ext) {
            expect(Classify::isUnsupportedSource('file' . $ext))->toBeTrue();
        }
    });

    test('counts a Blade template under its double extension', function () {
        expect(Classify::unsupportedExtension('views/a.blade.php'))->toBe('.blade.php')
            ->and(Classify::unsupportedExtension('views/a.TWIG'))->toBe('.twig')
            ->and(Classify::unsupportedExtension('Makefile'))->toBeNull();
    });
});

describe('classifyPhpFile defaults', function () {
    test('plain source is production', function () {
        expect(Classify::classifyPhpFile('src/Index.php'))->toBe([
            'sourceSet' => 'production',
            'rule' => 'default:production',
        ]);
    });

    test('test basenames and test dirs classify as test', function () {
        expect(Classify::classifyPhpFile('src/UserTest.php')['sourceSet'])->toBe('test')
            ->and(Classify::classifyPhpFile('src/IntegrationTestCase.php')['sourceSet'])->toBe('test')
            ->and(Classify::classifyPhpFile('src/a.test.php')['sourceSet'])->toBe('test')
            ->and(Classify::classifyPhpFile('src/a.spec.php')['sourceSet'])->toBe('test')
            ->and(Classify::classifyPhpFile('pkg/__tests__/a.php')['sourceSet'])->toBe('test')
            ->and(Classify::classifyPhpFile('pkg/tests/a.php')['sourceSet'])->toBe('test')
            ->and(Classify::classifyPhpFile('pkg/Tests/Unit/A.php')['sourceSet'])->toBe('test')
            ->and(Classify::classifyPhpFile('pkg/test/a.php')['sourceSet'])->toBe('test');
    });

    test('the test basename marker is case-sensitive', function () {
        expect(Classify::classifyPhpFile('src/Contest.php')['sourceSet'])->toBe('production')
            ->and(Classify::classifyPhpFile('src/latest.php')['sourceSet'])->toBe('production');
    });

    test('third_party dirs classify as vendored; vendor/ is the install dir, not a source set', function () {
        expect(Classify::classifyPhpFile('third_party/a.php')['sourceSet'])->toBe('vendored')
            ->and(Classify::classifyPhpFile('lib/third_party/acme/A.php')['rule'])->toBe('default:vendored-dir')
            // The inventory walk never reaches vendor/; the pure classifier has no rule for it.
            ->and(Classify::classifyPhpFile('vendor/acme/lib/A.php')['sourceSet'])->toBe('production');
    });

    test('framework runtime output under a package root is recognized', function () {
        expect(Classify::isFrameworkRuntime('var/cache/prod/Container.php', '.'))->toBeTrue()
            ->and(Classify::isFrameworkRuntime('storage/framework/views/0a1b.php', '.'))->toBeTrue()
            ->and(Classify::isFrameworkRuntime('bootstrap/cache/services.php', '.'))->toBeTrue()
            ->and(Classify::isFrameworkRuntime('var/phpstan/cache/PHPStan/d9/0e/d90e.php', '.'))->toBeTrue()
            ->and(Classify::isFrameworkRuntime('var/log/dump.php', '.'))->toBeTrue()
            ->and(Classify::isFrameworkRuntime('apps/web/var/cache/dev/C.php', 'apps/web'))->toBeTrue();
    });

    test('framework runtime names elsewhere than a package root are ordinary source', function () {
        expect(Classify::isFrameworkRuntime('src/var/cache/Item.php', '.'))->toBeFalse()
            ->and(Classify::isFrameworkRuntime('apps/web/var/cache/C.php', '.'))->toBeFalse()
            ->and(Classify::isFrameworkRuntime('var/cache/C.php', 'apps/web'))->toBeFalse()
            ->and(Classify::isFrameworkRuntime('src/Cache/Storage.php', '.'))->toBeFalse()
            ->and(Classify::classifyPhpFile('src/var/cache/Item.php')['sourceSet'])->toBe('production');
    });

    test('generated dirs and .gen./.generated. basenames classify as generated', function () {
        expect(Classify::classifyPhpFile('src/generated/Client.php')['sourceSet'])->toBe('generated')
            ->and(Classify::classifyPhpFile('src/__generated__/q.php')['sourceSet'])->toBe('generated')
            ->and(Classify::classifyPhpFile('src/api.gen.php')['sourceSet'])->toBe('generated')
            ->and(Classify::classifyPhpFile('src/api.generated.php')['sourceSet'])->toBe('generated');
    });

    test('stubs, IDE helpers and PhpStorm meta files classify as declaration-only', function () {
        expect(Classify::classifyPhpFile('types/index.stub.php')['sourceSet'])->toBe('declaration-only')
            ->and(Classify::classifyPhpFile('stubs/Redis.php')['sourceSet'])->toBe('declaration-only')
            ->and(Classify::classifyPhpFile('_ide_helper.php')['sourceSet'])->toBe('declaration-only')
            ->and(Classify::classifyPhpFile('_ide_helper_models.php')['sourceSet'])->toBe('declaration-only')
            ->and(Classify::classifyPhpFile('.phpstorm.meta.php')['sourceSet'])->toBe('declaration-only')
            ->and(Classify::classifyPhpFile('.phpstorm.meta.php/app.php')['sourceSet'])->toBe('declaration-only');
    });

    test('precedence: vendored > generated > declaration-only > test', function () {
        expect(Classify::classifyPhpFile('third_party/gen/api.gen.php')['sourceSet'])->toBe('vendored')
            ->and(Classify::classifyPhpFile('src/generated/FooTest.php')['sourceSet'])->toBe('generated')
            ->and(Classify::classifyPhpFile('generated/types.stub.php')['sourceSet'])->toBe('generated')
            ->and(Classify::classifyPhpFile('tests/stubs/FakeTest.php')['sourceSet'])->toBe('declaration-only');
    });
});

describe('classifyPhpFile config overrides', function () {
    test('an explicit classify override wins over defaults', function () {
        $config = ['exclude' => [], 'classify' => ['scripts/tools/**' => 'test']];
        expect(Classify::classifyPhpFile('scripts/tools/build.php', $config))->toBe([
            'sourceSet' => 'test',
            'rule' => 'config:classify:scripts/tools/**',
        ]);
    });

    test('an override can reclassify a default-test file as production', function () {
        $config = ['exclude' => [], 'classify' => ['src/**' => 'production']];
        expect(Classify::classifyPhpFile('src/ATest.php', $config)['sourceSet'])->toBe('production');
    });

    test('overrides evaluate in sorted pattern order for deterministic ties', function () {
        $config = ['exclude' => [], 'classify' => ['src/a.php' => 'test', 'src/**' => 'production']];
        expect(Classify::classifyPhpFile('src/a.php', $config)['rule'])->toBe('config:classify:src/**');
    });
});
