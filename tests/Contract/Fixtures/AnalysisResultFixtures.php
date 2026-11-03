<?php

declare(strict_types=1);

namespace Trellis\Tests\Contract\Fixtures;

/**
 * Port of src/contract/analysis-result.fixtures.ts — shared fixtures for the
 * analysis-result contract tests.
 *
 * Mirrors the provider-spike evidence shapes: an external jscpd duplication
 * provider and a native trellis duplication analyzer over the same two-file
 * selection (PHP sources `src/A.php`, `src/B.php`).
 */
final class AnalysisResultFixtures
{
    public static function fingerprint(string $char): string
    {
        return str_repeat($char, 64);
    }

    /** @return array<string, mixed> */
    public static function externalProvider(): array
    {
        return [
            'kind' => 'external',
            'id' => 'jscpd',
            'toolVersion' => '5.2.1',
            'adapterVersion' => '0.2.1',
            'mode' => 'token',
            'options' => ['ignore-identifiers' => true],
        ];
    }

    /** @return array<string, mixed> */
    public static function nativeProvider(): array
    {
        return [
            'kind' => 'native',
            'id' => 'trellis.duplication',
            'toolVersion' => '0.2.1',
            'adapterVersion' => '0.2.1',
            'mode' => 'shared-parse',
            'options' => [],
        ];
    }

    /** @return array<string, mixed> */
    public static function fullAnalysis(): array
    {
        return [
            'selection' => [
                'sourceSets' => ['production'],
                'files' => [
                    ['path' => 'src/A.php', 'fingerprint' => self::fingerprint('a')],
                    ['path' => 'src/B.php', 'fingerprint' => self::fingerprint('b')],
                ],
            ],
            'parser' => ['engine' => 'jscpd.tokenizer', 'version' => '5.2.1'],
            'options' => ['min-tokens' => 50],
        ];
    }

    /** @return array<string, mixed> */
    public static function fullCoverage(): array
    {
        return [
            'analyzedFiles' => ['src/A.php', 'src/B.php'],
            'analyzedLines' => 220,
            'bySourceSet' => ['production' => 2],
            'diagnostics' => [],
            'unsupported' => [],
        ];
    }

    /** @return array<string, mixed> */
    public static function partialCoverage(): array
    {
        return [
            'analyzedFiles' => ['src/A.php'],
            'analyzedLines' => 110,
            'diagnostics' => [['path' => 'src/B.php', 'message' => 'php parser unavailable']],
            'unsupported' => [],
        ];
    }

    /** @return array<string, mixed> */
    public static function emptyCoverage(): array
    {
        return [
            'analyzedFiles' => [],
            'analyzedLines' => 0,
            'diagnostics' => [],
            'unsupported' => [],
        ];
    }

    /** @return array<string, mixed> */
    public static function externalPair(): array
    {
        return [
            'kind' => 'pair',
            'matchMode' => 'normalized',
            'members' => [
                ['path' => 'src/A.php', 'range' => ['start' => ['line' => 3], 'end' => ['line' => 17]]],
                ['path' => 'src/B.php', 'range' => ['start' => ['line' => 5], 'end' => ['line' => 19]]],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function externalMetric(): array
    {
        return [
            'id' => 'provider.jscpd.pairs',
            'state' => 'complete',
            'value' => 1,
            'unit' => 'count',
        ];
    }

    /** @return array<string, mixed> */
    public static function externalFinding(): array
    {
        return [
            'kind' => 'provider.jscpd.clone-pair',
            'path' => 'src/A.php',
            'range' => ['start' => ['line' => 3], 'end' => ['line' => 17]],
            'summary' => 'normalized clone pair with src/B.php:5',
        ];
    }
}
