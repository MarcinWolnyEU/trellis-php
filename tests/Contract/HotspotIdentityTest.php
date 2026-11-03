<?php

declare(strict_types=1);

use Trellis\Contract\Finding;
use Trellis\Contract\HotspotIdentity;
use Trellis\Contract\Report;
use Trellis\Tests\Contract\Fixtures\Arr;
use Trellis\Tests\Contract\Fixtures\ReportFixtures;

const HOTSPOT_IDENTITY_FINDING = [
    'kind' => 'complexity.hotspot',
    'path' => 'src/A.php',
    'range' => ['start' => ['line' => 1], 'end' => ['line' => 5]],
    'summary' => 'CC 23',
];

const HOTSPOT_IDENTITY = [
    'version' => '1.0.0',
    'state' => 'identified',
    'sourceSet' => 'production',
    'scopes' => [['kind' => 'class', 'name' => 'A', 'member' => 'none']],
    'function' => ['kind' => 'method', 'name' => 'run', 'member' => 'instance'],
];

describe('hotspotIdentity schema', function () {
    test('preserves structured identity and explicit ambiguity without fabricating historical identity', function () {
        foreach ([HOTSPOT_IDENTITY, ['version' => '1.0.0', 'state' => 'ambiguous', 'reason' => 'anonymous']] as $identity) {
            $finding = [...HOTSPOT_IDENTITY_FINDING, 'identity' => $identity];
            expect(Finding::finding()->parse(Arr::roundTrip($finding)))->toBe($finding);
        }
        expect(Finding::finding()->parse(HOTSPOT_IDENTITY_FINDING))->not->toHaveKey('identity');
    });

    test('keeps the upstream identity vocabulary unchanged', function () {
        expect(HotspotIdentity::HOTSPOT_IDENTITY_VERSION)->toBe('1.0.0')
            ->and(HotspotIdentity::identityFunctionKind()->options())->toBe([
                'function-declaration', 'function-expression', 'arrow-function', 'method', 'constructor',
                'get-accessor', 'set-accessor',
            ])
            ->and(HotspotIdentity::AMBIGUITY_REASONS)->toBe(['anonymous', 'computed-name', 'unnamed-scope', 'block-scope', 'duplicate'])
            ->and(HotspotIdentity::SCOPE_KINDS)->toBe(['class', 'object', 'namespace', ...HotspotIdentity::FUNCTION_KINDS])
            ->and(HotspotIdentity::MEMBER_KINDS)->toBe(['none', 'static', 'instance']);
    });

    test('rejects malformed identities and use on other finding kinds', function () {
        foreach ([
            [...HOTSPOT_IDENTITY, 'version' => '2.0.0'],
            [...HOTSPOT_IDENTITY, 'state' => 'legacy'],
            [...HOTSPOT_IDENTITY, 'sourceSet' => 'unknown'],
            [...HOTSPOT_IDENTITY, 'scopes' => [['kind' => 'block', 'name' => '1', 'member' => 'none']]],
            [...HOTSPOT_IDENTITY, 'function' => ['kind' => 'method', 'name' => '', 'member' => 'instance']],
            [...HOTSPOT_IDENTITY, 'line' => 1],
            ['version' => '1.0.0', 'state' => 'ambiguous', 'reason' => 'unknown'],
            ['version' => '1.0.0', 'state' => 'ambiguous', 'reason' => 'duplicate', 'function' => HOTSPOT_IDENTITY['function']],
        ] as $identity) {
            expect(HotspotIdentity::hotspotIdentity()->accepts($identity))->toBeFalse()
                ->and(Finding::finding()->accepts([...HOTSPOT_IDENTITY_FINDING, 'identity' => $identity]))->toBeFalse();
        }
        expect(Finding::finding()->accepts([...HOTSPOT_IDENTITY_FINDING, 'kind' => 'import-cycle', 'identity' => HOTSPOT_IDENTITY]))
            ->toBeFalse();
    });

    test('reads historical report versions without accepting or inventing identity', function () {
        foreach (['1.0.0', '1.1.0'] as $schemaVersion) {
            $report = [
                'schemaVersion' => $schemaVersion,
                'analyzerVersion' => '0.2.1',
                'scoringVersion' => '0.2.0-provisional',
                'repo' => ['root' => '/tmp/workspace'],
                'sourceCoverage' => ['production' => ['files' => 1], 'test' => ['files' => 0]],
                'completeness' => 'complete',
                'metrics' => [
                    'complexity.count' => ['id' => 'complexity.count', 'state' => 'complete', 'value' => 1, 'unit' => 'count'],
                ],
                'score' => ['index' => 0, 'direction' => 'lower-is-better', 'partial' => false, 'contributions' => []],
                'findings' => [HOTSPOT_IDENTITY_FINDING],
                'safeguards' => [],
                ...($schemaVersion === '1.1.0' ? ['evidence' => ReportFixtures::fixtureEvidenceArea(['complexity.count'])] : []),
            ];
            expect(Report::auditReport()->parse(Arr::roundTrip($report)))->toEqual($report)
                ->and(Report::auditReport()->accepts([
                    ...$report,
                    'findings' => [[...HOTSPOT_IDENTITY_FINDING, 'identity' => HOTSPOT_IDENTITY]],
                ]))->toBeFalse();
        }
    });
});
