<?php

declare(strict_types=1);

namespace Trellis\Tests\Contract\Fixtures;

use Trellis\Contract\Version;

/**
 * Port of src/contract/report.fixtures.ts — shared fixtures for the versioned
 * §6.4 report contract.
 *
 * A minimal valid evidence-carrying report needs one complete native analysis
 * over an empty production selection (an honest empty measurement — complete
 * over exactly the zero files it selected, §16.2) that owns the report's
 * metric ids. Store and history tests use these to build minimal but valid
 * evidence-carrying reports; the report contract tests build their variants
 * on top. The parser identity is trellis-php's pinned nikic/php-parser.
 */
final class ReportFixtures
{
    /** The native parser identity the fixture entries carry. */
    public const NATIVE_PARSER = ['engine' => 'trellis.php-parser', 'version' => '5.9.0'];

    /**
     * The native analyzer identity the fixture entries carry.
     *
     * @return array<string, mixed>
     */
    public static function fixtureNativeProvider(): array
    {
        return [
            'kind' => 'native',
            'id' => 'trellis.complexity',
            'toolVersion' => Version::ANALYZER_VERSION,
            'adapterVersion' => Version::ANALYZER_VERSION,
            'mode' => 'shared-parse',
            'options' => [],
        ];
    }

    /**
     * A complete native analysis identity over an empty production selection.
     *
     * @return array<string, mixed>
     */
    public static function fixtureNativeAnalysisIdentity(): array
    {
        return [
            'selection' => ['sourceSets' => ['production'], 'files' => []],
            'parser' => self::NATIVE_PARSER,
            'options' => [],
        ];
    }

    /**
     * A complete native analysis entry owning `$metricIds` (scored by default).
     *
     * @param list<string> $metricIds
     * @return array<string, mixed>
     */
    public static function fixtureNativeAnalysis(array $metricIds, string $scoring = 'scored'): array
    {
        return [
            'scoring' => $scoring,
            'metricIds' => array_values($metricIds),
            'provider' => self::fixtureNativeProvider(),
            'state' => 'complete',
            'analysis' => self::fixtureNativeAnalysisIdentity(),
            'observedCoverage' => [
                'analyzedFiles' => [],
                'diagnostics' => [],
                'unsupported' => [],
            ],
        ];
    }

    /**
     * A minimal complete evidence area: one scored native analysis owning
     * `$metricIds`. The area's completeness is complete (the analysis is
     * complete and the owning tests keep their metrics complete).
     *
     * @param list<string> $metricIds
     * @return array<string, mixed>
     */
    public static function fixtureEvidenceArea(array $metricIds): array
    {
        return [
            'completeness' => 'complete',
            'analyses' => [self::fixtureNativeAnalysis($metricIds)],
        ];
    }
}
