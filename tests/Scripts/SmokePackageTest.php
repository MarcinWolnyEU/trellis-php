<?php

declare(strict_types=1);

/*
 * Port of scripts/smoke-package.test.ts — the install/package smoke test.
 * The end-to-end case installs the package into a temp consumer project with
 * Composer (offline from a warm cache when it can, else from the network),
 * so it runs only with TRELLIS_SMOKE=1; the verifiers run everywhere.
 */

use Trellis\Contract\Version;
use Trellis\Scripts\SmokePackage;
use Trellis\Standards\Manifest;
use Trellis\Tests\Support\TempDir;

require_once __DIR__ . '/../../scripts/smoke-package.php';

/** The repository root. */
function smokeRepoRoot(): string
{
    return str_replace('\\', '/', dirname(__DIR__, 2));
}

/**
 * A minimal installed-package tree under a fresh temp dir with `$manifest` as
 * its composer.json (and a shipped bin/trellis unless `$withBin` is false).
 *
 * @param array<string, mixed> $manifest
 */
function smokePackageDir(array $manifest, bool $withBin = true): string
{
    $dir = TempDir::create('trellis-smoke-meta-');
    $files = ['composer.json' => json_encode($manifest, JSON_THROW_ON_ERROR)];
    if ($withBin) {
        $files['bin/trellis'] = "#!/usr/bin/env php\n<?php\n";
    }
    TempDir::write($dir, $files);

    return $dir;
}

/** The runtime requirements a valid installed composer.json declares. */
function smokeRuntimeRequire(): array
{
    return array_fill_keys(SmokePackage::REQUIRED_DEPENDENCIES, '*');
}

describe('smokePackage', function () {
    test('installs the package into a consumer project and audits a fixture through vendor/bin/trellis', function () {
        $result = SmokePackage::smokePackage(smokeRepoRoot());
        expect($result['package'])->toBe('marcinwolnyeu/trellis-php')
            ->and($result['version'])->toBe(\Trellis\Version::VERSION)
            ->and($result['analyzerVersion'])->toBe(Version::ANALYZER_VERSION)
            ->and($result['canonicalFiles'])->toBe(count(Manifest::loadManifest()['files']))
            ->and($result['scoreIndex'])->toBe(0)
            ->and($result['installedFiles'])->toBeGreaterThan(count(SmokePackage::REQUIRED_PATHS));
    })->skip(getenv('TRELLIS_SMOKE') !== '1', 'composer install into a temp consumer project; set TRELLIS_SMOKE=1');
});

describe('verifyInstalledMetadata', function () {
    test('accepts a package with the bin entry and the runtime requirements', function () {
        $dir = smokePackageDir(['bin' => ['bin/trellis'], 'require' => smokeRuntimeRequire()]);
        try {
            expect(fn() => SmokePackage::verifyInstalledMetadata($dir))->not->toThrow(RuntimeException::class);
        } finally {
            TempDir::remove($dir);
        }
    });

    test('rejects a package whose bin target is not shipped', function () {
        $dir = smokePackageDir(['bin' => ['bin/trellis'], 'require' => smokeRuntimeRequire()], withBin: false);
        try {
            expect(fn() => SmokePackage::verifyInstalledMetadata($dir))->toThrow(RuntimeException::class, 'bin/trellis');
        } finally {
            TempDir::remove($dir);
        }
    });

    test('rejects a package missing runtime requirements, naming them', function () {
        $dir = smokePackageDir(['bin' => ['bin/trellis'], 'require' => ['php' => '^8.3', 'symfony/console' => '^7.3']]);
        try {
            expect(fn() => SmokePackage::verifyInstalledMetadata($dir))
                ->toThrow(RuntimeException::class, 'missing runtime requirements: ext-mbstring, ext-tokenizer, nikic/php-parser, symfony/yaml');
        } finally {
            TempDir::remove($dir);
        }
    });

    test('rejects development tools leaked into the runtime requirements', function () {
        $dir = smokePackageDir(['bin' => ['bin/trellis'], 'require' => [...smokeRuntimeRequire(), 'phpstan/phpstan' => '^2.3']]);
        try {
            expect(fn() => SmokePackage::verifyInstalledMetadata($dir))->toThrow(RuntimeException::class, 'leaked development tools');
        } finally {
            TempDir::remove($dir);
        }
    });

    test("accepts the repository's own composer.json", function () {
        expect(fn() => SmokePackage::verifyInstalledMetadata(smokeRepoRoot()))->not->toThrow(RuntimeException::class);
    });
});

describe('verifyInstalledAssets', function () {
    test('rejects a package missing analyzer assets, naming each one', function () {
        $dir = TempDir::create('trellis-smoke-assets-');
        try {
            TempDir::write($dir, ['composer.json' => '{}']);
            expect(fn() => SmokePackage::verifyInstalledAssets($dir))->toThrow(RuntimeException::class, 'src/Audit/Audit.php')
                ->and(fn() => SmokePackage::verifyInstalledAssets($dir))->toThrow(RuntimeException::class, 'src/Standards/manifest.yaml');
        } finally {
            TempDir::remove($dir);
        }
    });

    test('rejects a canonical file that is missing or differs from the checkout', function () {
        $source = TempDir::create('trellis-smoke-canon-');
        $dir = TempDir::create('trellis-smoke-assets-');
        try {
            TempDir::write($source, ['AGENTS.md.canon' => "# agents\n", 'scripts/hooks/pre-commit.canon' => "#!/bin/sh\n"]);
            foreach (SmokePackage::REQUIRED_PATHS as $path) {
                TempDir::write($dir, [$path => '']);
            }
            TempDir::write($dir, [SmokePackage::CANONICAL_DIR . '/AGENTS.md.canon' => "# edited\n"]);
            expect(fn() => SmokePackage::verifyInstalledAssets($dir, $source))
                ->toThrow(RuntimeException::class, 'src/Standards/canonical/AGENTS.md.canon (bytes differ)')
                ->and(fn() => SmokePackage::verifyInstalledAssets($dir, $source))
                ->toThrow(RuntimeException::class, 'src/Standards/canonical/scripts/hooks/pre-commit.canon');
        } finally {
            TempDir::remove($source);
            TempDir::remove($dir);
        }
    });

    test("accepts the repository's own source tree as the complete asset set", function () {
        $root = smokeRepoRoot();
        expect(fn() => SmokePackage::verifyInstalledAssets($root, "{$root}/" . SmokePackage::CANONICAL_DIR))
            ->not->toThrow(RuntimeException::class);
    });
});

describe('verifyBundledStandards', function () {
    test('finds every manifest file in the canonical directory with its sha256', function () {
        $manifest = Manifest::loadManifest();
        expect(SmokePackage::verifyBundledStandards(smokeRepoRoot(), $manifest))->toBe(count($manifest['files']));
    });

    test('rejects an unreachable or altered canonical file and an empty listing', function () {
        $manifest = Manifest::loadManifest();
        $manifest['files'][0]['hash'] = 'sha256:' . str_repeat('0', 64);
        $manifest['files'][] = ['path' => 'missing.yml', 'version' => '1.0.0', 'hash' => 'sha256:x', 'matcher' => 'text'];
        expect(fn() => SmokePackage::verifyBundledStandards(smokeRepoRoot(), $manifest))
            ->toThrow(RuntimeException::class, 'does not match the manifest')
            ->and(fn() => SmokePackage::verifyBundledStandards(smokeRepoRoot(), $manifest))
            ->toThrow(RuntimeException::class, 'missing.yml: not installed')
            ->and(fn() => SmokePackage::verifyBundledStandards(smokeRepoRoot(), ['files' => []]))
            ->toThrow(RuntimeException::class, 'no canonical set');
    });
});

describe('verifyReport', function () {
    test('accepts a report of this checkout at the expected index', function () {
        $report = ['schemaVersion' => Version::SCHEMA_VERSION, 'analyzerVersion' => Version::ANALYZER_VERSION, 'score' => ['index' => 0]];
        expect(SmokePackage::verifyReport($report, 0))->toBe(0)
            ->and(SmokePackage::verifyReport([...$report, 'score' => ['index' => 41.5]], null))->toBe(41.5);
    });

    test('rejects foreign versions, an out-of-range index and an unexpected one', function () {
        $report = ['schemaVersion' => Version::SCHEMA_VERSION, 'analyzerVersion' => Version::ANALYZER_VERSION, 'score' => ['index' => 0]];
        expect(fn() => SmokePackage::verifyReport([...$report, 'schemaVersion' => '9.9.9'], null))->toThrow(RuntimeException::class, 'schemaVersion')
            ->and(fn() => SmokePackage::verifyReport([...$report, 'analyzerVersion' => '0.0.1'], null))->toThrow(RuntimeException::class, 'analyzerVersion')
            ->and(fn() => SmokePackage::verifyReport([...$report, 'score' => ['index' => 101]], null))->toThrow(RuntimeException::class, 'out-of-range')
            ->and(fn() => SmokePackage::verifyReport([...$report, 'score' => []], null))->toThrow(RuntimeException::class, 'out-of-range')
            ->and(fn() => SmokePackage::verifyReport($report, 12))->toThrow(RuntimeException::class, 'the corpus expects 12');
    });
});

describe('package staging and the consumer project', function () {
    test('stages every file outside vendor, VCS and build output when Git cannot list the set', function () {
        $repo = TempDir::create('trellis-smoke-stage-');
        $stage = TempDir::create('trellis-smoke-staged-');
        try {
            TempDir::write($repo, [
                'composer.json' => '{}',
                'src/A.php' => "<?php\n",
                'vendor/autoload.php' => "<?php\n",
                '.git/HEAD' => "ref: refs/heads/main\n",
                'build/self-audit.json' => '{}',
            ]);
            expect(SmokePackage::packageFiles($repo))->toBe(['composer.json', 'src/A.php'])
                ->and(SmokePackage::stagePackage($repo, $stage))->toBe(2)
                ->and((string) file_get_contents("{$stage}/src/A.php"))->toBe("<?php\n")
                ->and(is_dir("{$stage}/vendor"))->toBeFalse();
        } finally {
            TempDir::remove($repo);
            TempDir::remove($stage);
        }
    });

    test("lists the checkout's commit-shaped file set, never its vendor directory", function () {
        $files = SmokePackage::packageFiles(smokeRepoRoot());
        expect($files)->toContain('composer.json')
            ->and($files)->toContain('bin/trellis')
            ->and($files)->toContain('src/Standards/manifest.yaml')
            ->and(array_filter($files, static fn(string $path): bool => str_starts_with($path, 'vendor/')))->toBe([]);
    });

    test('requires this package through a mirrored, version-pinned path repository', function () {
        $manifest = json_decode(SmokePackage::consumerManifest('C:\\tmp\\package', '1.0.0'), true, 512, JSON_THROW_ON_ERROR);
        expect($manifest['repositories'])->toBe([[
            'type' => 'path',
            'url' => 'C:/tmp/package',
            'options' => ['symlink' => false, 'versions' => ['marcinwolnyeu/trellis-php' => '1.0.0']],
        ]])->and($manifest['require'])->toBe(['marcinwolnyeu/trellis-php' => '1.0.0']);
    });

    test('runs Composer through the launching binary when known, else from PATH', function () {
        $restore = getenv('COMPOSER_BINARY');
        try {
            putenv('COMPOSER_BINARY=' . __FILE__);
            expect(SmokePackage::composerCommand(['install', '--no-dev']))->toBe([PHP_BINARY, __FILE__, 'install', '--no-dev']);
            putenv('COMPOSER_BINARY');
            expect(SmokePackage::composerCommand(['install']))->toBe('composer ' . escapeshellarg('install'));
        } finally {
            putenv($restore === false ? 'COMPOSER_BINARY' : "COMPOSER_BINARY={$restore}");
        }
    });

    test('locates the corpus fixture and its pinned index', function () {
        [$path, $index] = SmokePackage::corpusFixture(smokeRepoRoot());
        expect($path)->toEndWith('/corpus/fixtures/clean-small')
            ->and(is_dir($path))->toBeTrue()
            ->and($index)->toBe(0);
    });
});
