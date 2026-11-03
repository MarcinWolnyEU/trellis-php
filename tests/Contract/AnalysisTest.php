<?php

declare(strict_types=1);

use Trellis\Contract\Analysis;
use Trellis\Contract\Provider;
use Trellis\Tests\Contract\Fixtures\AnalysisResultFixtures as F;

function analysisParserFixture(): array
{
    return ['engine' => 'jscpd.tokenizer', 'version' => '5.2.1'];
}

function analysisSelectionFixture(): array
{
    return [
        'sourceSets' => ['production'],
        'files' => [
            ['path' => 'src/A.php', 'fingerprint' => F::fingerprint('a')],
            ['path' => 'src/B.php', 'fingerprint' => F::fingerprint('b')],
        ],
    ];
}

function analysisIdentityFixture(): array
{
    return ['selection' => analysisSelectionFixture(), 'parser' => analysisParserFixture(), 'options' => ['min-tokens' => 50]];
}

function analysisCoverageFixture(): array
{
    return [
        'analyzedFiles' => ['src/A.php', 'src/B.php'],
        'analyzedLines' => 220,
        'bySourceSet' => ['production' => 2],
        'diagnostics' => [],
        'unsupported' => [],
    ];
}

describe('contentFingerprint schema', function () {
    test('accepts a 64-character lowercase sha-256 digest', function () {
        expect(Analysis::contentFingerprint()->parse(F::fingerprint('a')))->toBe(F::fingerprint('a'));
    });

    test('rejects uppercase, short, and non-hex digests', function () {
        expect(Analysis::contentFingerprint()->accepts(str_repeat('A', 64)))->toBeFalse()
            ->and(Analysis::contentFingerprint()->accepts(str_repeat('a', 63)))->toBeFalse()
            ->and(Analysis::contentFingerprint()->accepts(str_repeat('z', 64)))->toBeFalse();
    });
});

describe('sourceSelection schema', function () {
    test('round-trips a sorted, unique selection', function () {
        expect(Analysis::sourceSelection()->parse(analysisSelectionFixture()))->toBe(analysisSelectionFixture());
    });

    test('accepts an empty file list for a selected set', function () {
        expect(Analysis::sourceSelection()->parse(['sourceSets' => ['production'], 'files' => []])['files'])->toBe([]);
    });

    test('rejects unsorted or duplicated source sets and an empty set list', function () {
        expect(Analysis::sourceSelection()->accepts([...analysisSelectionFixture(), 'sourceSets' => ['test', 'production']]))->toBeFalse()
            ->and(Analysis::sourceSelection()->accepts([...analysisSelectionFixture(), 'sourceSets' => ['production', 'production']]))->toBeFalse()
            ->and(Analysis::sourceSelection()->accepts([...analysisSelectionFixture(), 'sourceSets' => []]))->toBeFalse();
    });

    test('rejects unsorted or duplicated selected files', function () {
        $files = analysisSelectionFixture()['files'];
        expect(Analysis::sourceSelection()->accepts([...analysisSelectionFixture(), 'files' => [$files[1], $files[0]]]))->toBeFalse()
            ->and(Analysis::sourceSelection()->accepts([...analysisSelectionFixture(), 'files' => [$files[0], $files[0]]]))->toBeFalse();
    });
});

describe('parserIdentity schema', function () {
    test('round-trips an engine and version', function () {
        expect(Analysis::parserIdentity()->parse(analysisParserFixture()))->toBe(analysisParserFixture())
            ->and(Analysis::parserIdentity()->accepts(['engine' => 'trellis.php-parser', 'version' => '5.9.0']))->toBeTrue();
    });

    test('rejects malformed engines and versions', function () {
        expect(Analysis::parserIdentity()->accepts(['engine' => 'PhpParser', 'version' => '5.9.0']))->toBeFalse()
            ->and(Analysis::parserIdentity()->accepts(['engine' => 'php-parser', 'version' => '5']))->toBeFalse();
    });
});

describe('analysisIdentity schema', function () {
    test('round-trips selection, parser, and trellis-owned options', function () {
        expect(Analysis::analysisIdentity()->parse(analysisIdentityFixture()))->toBe(analysisIdentityFixture());
    });

    test('structurally rejects execution-only fields (machine paths, timestamps, durations)', function () {
        expect(Analysis::analysisIdentity()->accepts([...analysisIdentityFixture(), 'durationMs' => 120]))->toBeFalse()
            ->and(Analysis::analysisIdentity()->accepts([...analysisIdentityFixture(), 'machinePath' => '/tmp']))->toBeFalse()
            ->and(Analysis::analysisIdentity()->accepts([...analysisIdentityFixture(), 'startedAt' => '2026-01-01T00:00:00Z']))->toBeFalse();
    });
});

describe('executionMetadata schema', function () {
    test('accepts the run-only fields operators need', function () {
        $execution = [
            'startedAt' => '2026-01-01T00:00:00Z',
            'durationMs' => 35,
            'machinePath' => '/private/var/folders/scratch',
            'exitCode' => 0,
        ];
        expect(Analysis::executionMetadata()->parse($execution))->toBe($execution);
    });

    test('rejects unknown keys, negative durations and non-ISO timestamps', function () {
        expect(Analysis::executionMetadata()->accepts(['durationMs' => -1]))->toBeFalse()
            ->and(Analysis::executionMetadata()->accepts(['exitStatus' => 0]))->toBeFalse()
            ->and(Analysis::executionMetadata()->accepts(['startedAt' => '2026-01-01 00:00:00']))->toBeFalse();
    });
});

describe('analysisDiagnostic schema', function () {
    test('accepts a message with and without a location', function () {
        expect(Analysis::analysisDiagnostic()->parse(['message' => 'php parser unavailable']))->toBe(['message' => 'php parser unavailable'])
            ->and(Analysis::analysisDiagnostic()->parse(['path' => 'src/B.php', 'message' => 'parse error']))
            ->toBe(['path' => 'src/B.php', 'message' => 'parse error']);
    });

    test('rejects empty messages and absolute paths', function () {
        expect(Analysis::analysisDiagnostic()->accepts(['message' => '']))->toBeFalse()
            ->and(Analysis::analysisDiagnostic()->accepts(['path' => '/abs/B.php', 'message' => 'x']))->toBeFalse();
    });
});

describe('unsupportedContext schema', function () {
    test('accepts located, reasoned context and rejects bare entries', function () {
        $context = ['path' => 'resources/views/home.blade.php', 'reason' => 'outside the parser set'];
        expect(Analysis::unsupportedContext()->parse($context))->toBe($context)
            ->and(Analysis::unsupportedContext()->accepts(['path' => 'resources/views/home.blade.php']))->toBeFalse();
    });
});

describe('observedCoverage schema', function () {
    test('round-trips asserted coverage with per-source-set counts', function () {
        expect(Analysis::observedCoverage()->parse(analysisCoverageFixture()))->toBe(analysisCoverageFixture());
    });

    test('rejects unsorted or duplicated analyzed files', function () {
        expect(Analysis::observedCoverage()->accepts([...analysisCoverageFixture(), 'analyzedFiles' => ['src/B.php', 'src/A.php']]))->toBeFalse()
            ->and(Analysis::observedCoverage()->accepts([...analysisCoverageFixture(), 'analyzedFiles' => ['src/A.php', 'src/A.php']]))->toBeFalse();
    });

    test('rejects negative lines and counts, and unknown source sets', function () {
        expect(Analysis::observedCoverage()->accepts([...analysisCoverageFixture(), 'analyzedLines' => -1]))->toBeFalse()
            ->and(Analysis::observedCoverage()->accepts([...analysisCoverageFixture(), 'bySourceSet' => ['production' => -2]]))->toBeFalse()
            ->and(Analysis::observedCoverage()->accepts([...analysisCoverageFixture(), 'bySourceSet' => ['scored' => 1]]))->toBeFalse();
    });
});

describe('measurementIdentity', function () {
    test('is equal for identical provider and analysis identities', function () {
        expect(Analysis::measurementIdentity(F::externalProvider(), analysisIdentityFixture()))->toBe(
            Analysis::measurementIdentity(
                Provider::providerIdentity()->parse(F::externalProvider()),
                Analysis::analysisIdentity()->parse(analysisIdentityFixture()),
            ),
        );
    });

    test('serializes exactly like upstream JSON.stringify', function () {
        expect(Analysis::measurementIdentity(F::externalProvider(), [...analysisIdentityFixture(), 'options' => []]))->toBe(
            '{"provider":{"kind":"external","id":"jscpd","toolVersion":"5.2.1","adapterVersion":"0.2.1","mode":"token",'
            . '"options":{"ignore-identifiers":true}},"analysis":{"selection":{"sourceSets":["production"],"files":[["src/A.php","'
            . F::fingerprint('a') . '"],["src/B.php","' . F::fingerprint('b') . '"]]},"parser":{"engine":"jscpd.tokenizer",'
            . '"version":"5.2.1"},"options":{}}}',
        );
    });

    test('sorts option keys so option order never changes the identity', function () {
        $reordered = Provider::providerIdentity()->parse([...F::externalProvider(), 'options' => ['max-gap-lines' => 2, 'ignore-identifiers' => true]]);
        $ordered = Provider::providerIdentity()->parse([...F::externalProvider(), 'options' => ['ignore-identifiers' => true, 'max-gap-lines' => 2]]);
        expect(Analysis::measurementIdentity($reordered, analysisIdentityFixture()))
            ->toBe(Analysis::measurementIdentity($ordered, analysisIdentityFixture()));
    });

    test('differs when any identity-bearing part changes', function () {
        $base = Analysis::measurementIdentity(F::externalProvider(), analysisIdentityFixture());
        expect(Analysis::measurementIdentity([...F::externalProvider(), 'mode' => 'literal'], analysisIdentityFixture()))->not->toBe($base)
            ->and(Analysis::measurementIdentity([...F::externalProvider(), 'toolVersion' => '5.2.2'], analysisIdentityFixture()))->not->toBe($base)
            ->and(Analysis::measurementIdentity(F::externalProvider(), [
                ...analysisIdentityFixture(),
                'parser' => [...analysisParserFixture(), 'version' => '5.2.2'],
            ]))->not->toBe($base)
            ->and(Analysis::measurementIdentity(F::externalProvider(), [
                ...analysisIdentityFixture(),
                'selection' => [...analysisSelectionFixture(), 'files' => [analysisSelectionFixture()['files'][0]]],
            ]))->not->toBe($base)
            ->and(Analysis::measurementIdentity(F::externalProvider(), [...analysisIdentityFixture(), 'options' => []]))->not->toBe($base);
    });
});
