<?php

declare(strict_types=1);

namespace Trellis\Tests\Standards\ManifestTest;

use RuntimeException;
use Trellis\Standards\Manifest;
use Trellis\Standards\ManifestError;
use Trellis\Standards\ManifestSchema;
use Trellis\Tests\Support\TempDir;

/** Port of src/standards/manifest.test.ts, for the PHP canonical set. */

/** Write a YAML manifest to a fresh temp dir and return its path. */
function withManifest(string $yamlText): string
{
    $dir = TempDir::create('trellis-manifest-');
    file_put_contents($dir . '/manifest.yaml', $yamlText);

    return $dir;
}

describe('loadManifest (bundled)', function () {
    test('loads and validates the real bundled manifest', function () {
        $manifest = Manifest::loadManifest();
        expect($manifest['version'])->toMatch('/^\d+\.\d+\.\d+$/')
            ->and(count($manifest['files']))->toBeGreaterThan(0);
    });

    test('pins the bundled canonical set version (the PHP set started at 1.0.0)', function () {
        expect(Manifest::loadManifest()['version'])->toBe('1.0.1');
    });

    test('declares unique file paths', function () {
        $paths = array_column(Manifest::loadManifest()['files'], 'path');
        expect(array_unique($paths))->toHaveCount(count($paths));
    });

    test('covers the SPEC §11 core canonical files (PHP set)', function () {
        $paths = array_column(Manifest::loadManifest()['files'], 'path');
        foreach ([
            '.php-cs-fixer.dist.php',
            'phpstan.neon.dist',
            'phpunit.xml.dist',
            '.jscpd.json',
            '.github/workflows/ci.yml',
            '.github/dependabot.yml',
            'AGENTS.md',
            'scripts/hooks/pre-commit',
        ] as $required) {
            expect($paths)->toContain($required);
        }
    });

    test('ships no TypeScript tooling or excluded os-eco files', function () {
        $paths = array_column(Manifest::loadManifest()['files'], 'path');
        foreach (['biome.json', 'tsconfig.base.json', 'knip.json', 'bunfig.toml', '.seeds/config.yaml'] as $dropped) {
            expect($paths)->not->toContain($dropped);
        }
    });

    test('returns entries in schema key order', function () {
        foreach (Manifest::loadManifest()['files'] as $file) {
            expect(array_keys($file))->toBe(['path', 'version', 'hash', 'matcher']);
        }
    });
});

describe('verifyManifest (hash agreement)', function () {
    test('the bundled manifest hashes match the canonical files on disk', function () {
        // Surfaces the offending paths if this fails so the fix is obvious.
        expect(Manifest::verifyManifest(Manifest::loadManifest()))->toBe([]);
    });

    test('flags a recorded hash that disagrees with disk', function () {
        $manifest = [
            'version' => '1.0.0',
            'files' => [
                ['path' => '.jscpd.json', 'version' => '1.0.0', 'hash' => 'sha256:' . str_repeat('0', 64), 'matcher' => 'json-subset'],
            ],
        ];
        $mismatches = Manifest::verifyManifest($manifest);
        expect($mismatches)->toHaveCount(1)
            ->and($mismatches[0]['path'])->toBe('.jscpd.json')
            ->and($mismatches[0]['actual'])->not->toBe($mismatches[0]['expected']);
    });

    test('reports a missing canonical file as actual:null', function () {
        $manifest = [
            'version' => '1.0.0',
            'files' => [
                ['path' => 'does-not-exist.json', 'version' => '1.0.0', 'hash' => 'sha256:' . str_repeat('a', 64), 'matcher' => 'exact'],
            ],
        ];
        expect(Manifest::verifyManifest($manifest))->toBe([
            ['path' => 'does-not-exist.json', 'expected' => 'sha256:' . str_repeat('a', 64), 'actual' => null],
        ]);
    });
});

describe('matcher kinds', function () {
    test('every bundled file uses a known matcher kind', function () {
        foreach (Manifest::loadManifest()['files'] as $file) {
            expect(Manifest::MATCHER_KINDS)->toContain($file['matcher']);
        }
    });

    test('the bundled set exercises every matcher kind (coverage)', function () {
        $used = array_column(Manifest::loadManifest()['files'], 'matcher');
        foreach (Manifest::MATCHER_KINDS as $kind) {
            expect($used)->toContain($kind);
        }
    });

    test('executable PHP config is compared as text, never by a parsing matcher', function () {
        $byPath = array_column(Manifest::loadManifest()['files'], 'matcher', 'path');
        expect($byPath['.php-cs-fixer.dist.php'])->toBe('text')
            ->and($byPath['phpstan.neon.dist'])->toBe('text')
            ->and($byPath['phpunit.xml.dist'])->toBe('text');
    });
});

describe('manifest schema', function () {
    test('rejects a non-semver set version', function () {
        expect(ManifestSchema::safeParseManifest(['version' => '1.0', 'files' => []])['success'])->toBeFalse();
    });

    test('requires at least one file', function () {
        $result = ManifestSchema::safeParseManifest(['version' => '1.0.0', 'files' => []]);
        expect($result['success'])->toBeFalse()
            ->and($result['issues'][0])->toBe(['path' => ['files'], 'message' => 'Too small: expected array to have >=1 items']);
    });

    test('rejects an unknown matcher kind', function () {
        $result = ManifestSchema::safeParseFile([
            'path' => '.jscpd.json',
            'version' => '1.0.0',
            'hash' => 'sha256:' . str_repeat('0', 64),
            'matcher' => 'fuzzy',
        ]);
        expect($result['success'])->toBeFalse();
    });

    test('rejects a malformed hash digest', function () {
        $result = ManifestSchema::safeParseFile([
            'path' => '.jscpd.json',
            'version' => '1.0.0',
            'hash' => 'deadbeef',
            'matcher' => 'exact',
        ]);
        expect($result['success'])->toBeFalse()
            ->and($result['issues'][0])->toBe(['path' => ['hash'], 'message' => "must be 'sha256:' + 64 hex chars"]);
    });

    test('rejects an unknown top-level key', function () {
        $result = ManifestSchema::safeParseManifest(['version' => '1.0.0', 'files' => [], 'extra' => true]);
        expect($result['success'])->toBeFalse()
            ->and(array_column($result['issues'], 'message'))->toContain('Unrecognized key: "extra"');
    });

    test('rejects a path that escapes the canonical dir', function () {
        foreach (['../secret', '/etc/passwd', 'a\\b', 'a/../b'] as $path) {
            $result = ManifestSchema::safeParseFile([
                'path' => $path,
                'version' => '1.0.0',
                'hash' => 'sha256:' . str_repeat('0', 64),
                'matcher' => 'exact',
            ]);
            expect($result['success'])->toBeFalse();
        }
    });

    test('accepts a well-formed entry and returns it in schema key order', function () {
        $result = ManifestSchema::safeParseFile([
            'matcher' => 'exact',
            'hash' => 'sha256:' . str_repeat('0', 64),
            'version' => '1.0.0',
            'path' => 'scripts/hooks/pre-commit',
        ]);
        expect($result)->toBe(['success' => true, 'data' => [
            'path' => 'scripts/hooks/pre-commit',
            'version' => '1.0.0',
            'hash' => 'sha256:' . str_repeat('0', 64),
            'matcher' => 'exact',
        ]]);
    });
});

describe('loadManifest (errors)', function () {
    test('throws ManifestError when the manifest is missing', function () {
        $dir = TempDir::create('trellis-manifest-');
        try {
            expect(fn() => Manifest::loadManifest($dir))->toThrow(ManifestError::class, 'manifest.yaml: source file not found or unreadable');
        } finally {
            TempDir::remove($dir);
        }
    });

    test('throws ManifestError on unparseable YAML', function () {
        $dir = withManifest("version: [\n");
        try {
            expect(fn() => Manifest::loadManifest($dir))->toThrow(ManifestError::class);
        } finally {
            TempDir::remove($dir);
        }
    });

    test('throws ManifestError on a schema violation', function () {
        $dir = withManifest("version: nope\nfiles: []\n");
        try {
            expect(fn() => Manifest::loadManifest($dir))
                ->toThrow(ManifestError::class, 'manifest.yaml [version]: must be semver MAJOR.MINOR.PATCH');
        } finally {
            TempDir::remove($dir);
        }
    });

    test('throws ManifestError on a duplicate file path', function () {
        $entry = static fn(string $matcher): string => "  - path: .jscpd.json\n    version: \"1.0.0\"\n    hash: \"sha256:"
            . str_repeat('0', 64) . "\"\n    matcher: {$matcher}\n";
        $dir = withManifest("version: \"1.0.0\"\nfiles:\n" . $entry('json-subset') . $entry('exact'));
        try {
            expect(fn() => Manifest::loadManifest($dir))->toThrow(ManifestError::class, 'duplicate file path');
            try {
                Manifest::loadManifest($dir);
            } catch (ManifestError $error) {
                expect($error->path)->toBe('.jscpd.json');
            }
        } finally {
            TempDir::remove($dir);
        }
    });
});

describe('canonical storage layout', function () {
    test('storage path applies the .canon suffix', function () {
        expect(Manifest::canonicalStoragePath('phpstan.neon.dist'))->toEndWith('phpstan.neon.dist' . Manifest::CANONICAL_SUFFIX);
    });

    test('every bundled file is readable and matches its recorded hash', function () {
        foreach (Manifest::loadManifest()['files'] as $file) {
            expect(Manifest::hashContent(Manifest::readCanonical($file['path'])))->toBe($file['hash']);
        }
    });

    test('bundled bytes use LF line endings (byte-tracked across platforms)', function () {
        foreach (Manifest::loadManifest()['files'] as $file) {
            expect(Manifest::readCanonical($file['path']))->not->toContain("\r");
        }
    });

    test('reading an absent canonical file throws', function () {
        expect(fn() => Manifest::readCanonical('does-not-exist.json'))->toThrow(RuntimeException::class);
    });
});

describe('hashContent', function () {
    test('emits a sha256:-prefixed 64-hex digest', function () {
        expect(Manifest::hashContent(''))->toBe('sha256:e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855');
    });

    test('hashes exact bytes', function () {
        expect(Manifest::hashContent('trellis'))->toBe('sha256:' . hash('sha256', 'trellis'))
            ->and(Manifest::hashContent("a\n"))->not->toBe(Manifest::hashContent("a\r\n"));
    });
});
