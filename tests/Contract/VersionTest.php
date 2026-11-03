<?php

declare(strict_types=1);

use Trellis\Contract\Primitives;
use Trellis\Contract\States;
use Trellis\Contract\Version;

describe('contract version constants', function () {
    test('pins the evidence-carrying schema version for the §6 contract family', function () {
        expect(Version::SCHEMA_VERSION)->toBe('1.2.0');
    });

    test('pins the provisional scoring version from SPEC §7', function () {
        expect(Version::SCORING_VERSION)->toBe('0.2.0-provisional');
    });

    test('aliases the analyzer version from the package version', function () {
        expect(Version::ANALYZER_VERSION)->toBe(\Trellis\Version::VERSION);
    });
});

describe('version-aware schema reading (§16.6)', function () {
    test('reads the pre-provider version and the current version, oldest first', function () {
        expect(Version::SUPPORTED_SCHEMA_VERSIONS)->toBe(['1.0.0', '1.1.0', '1.2.0'])
            ->and(Version::PRE_PROVIDER_SCHEMA_VERSION)->toBe('1.0.0')
            ->and(Version::PRE_IDENTITY_SCHEMA_VERSION)->toBe('1.1.0');
    });

    test('accepts exactly the supported versions', function () {
        foreach (['1.0.0', '1.1.0', '1.2.0'] as $version) {
            expect(Version::isSupportedSchemaVersion($version))->toBeTrue();
        }
        foreach (['0.9.0', '1.0.1', '1.3.0', '2.0.0', '', '1.1'] as $version) {
            expect(Version::isSupportedSchemaVersion($version))->toBeFalse();
        }
    });
});

describe('versionString schema', function () {
    test('accepts plain and prerelease semantic versions', function () {
        expect(Primitives::versionString()->accepts('1.0.0'))->toBeTrue()
            ->and(Primitives::versionString()->accepts('0.2.0-provisional'))->toBeTrue()
            ->and(Primitives::versionString()->accepts('0.1.0-rc.1'))->toBeTrue();
    });

    test('rejects partial, prefixed, and empty versions', function () {
        expect(Primitives::versionString()->accepts('1.0'))->toBeFalse()
            ->and(Primitives::versionString()->accepts('v1.0.0'))->toBeFalse()
            ->and(Primitives::versionString()->accepts(''))->toBeFalse()
            ->and(Primitives::versionString()->accepts("1.0.0\n"))->toBeFalse();
    });
});

describe('isRepoRelativePath', function () {
    test('accepts nested repo-relative POSIX paths', function () {
        expect(Primitives::isRepoRelativePath('src/Audit/Audit.php'))->toBeTrue()
            ->and(Primitives::isRepoRelativePath('trellis.yaml'))->toBeTrue();
    });

    test('rejects absolute, traversal, drive, and backslash paths', function () {
        foreach (['/abs/path', '../outside.php', 'src/../escape.php', 'C:\\repo\\file.php', 'src\\file.php', '', 'src//file.php', 'C:/repo/file.php'] as $path) {
            expect(Primitives::isRepoRelativePath($path))->toBeFalse();
        }
    });
});

describe('rollUpCompleteness', function () {
    test('rolls up to complete when no metric is incomplete', function () {
        expect(States::rollUpCompleteness([]))->toBe('complete')
            ->and(States::rollUpCompleteness(['complete', 'unsupported', 'not-applicable']))->toBe('complete');
    });

    test('rolls up to incomplete when any metric is incomplete', function () {
        expect(States::rollUpCompleteness(['complete', 'incomplete']))->toBe('incomplete')
            ->and(States::rollUpCompleteness(['incomplete']))->toBe('incomplete');
    });
});
