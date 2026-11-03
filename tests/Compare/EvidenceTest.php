<?php

declare(strict_types=1);

/*
 * Port of src/compare/evidence.test.ts — evidence-basis comparison (SPEC
 * §16.6 — trellis-bd0c): per measurement, over the recorded analysis
 * identity. Producer and scope semantics gate the evidence diff; content
 * provenance (a source revision) never does; absence reads as unrequested;
 * partial or absent evidence is never diffed as churn.
 */

use Trellis\Compare\Evidence;
use Trellis\Support\Json;
use Trellis\Tests\Compare\Fixtures\CompareFixtures as F;

/** A namespaced jscpd clone-pair finding at `$path`. */
function evidenceTestClonePair(string $path): array
{
    return [
        'kind' => 'provider.jscpd.clone-pair',
        'path' => $path,
        'range' => ['start' => ['line' => 3], 'end' => ['line' => 17]],
        'summary' => "normalized clone pair at {$path}",
    ];
}

/** The entry for `$id`, failing loudly when neither side carries it. */
function evidenceTestProvider(array $evidence, string $id): array
{
    return F::provider($evidence, $id) ?? throw new RuntimeException("provider {$id} not carried on either side");
}

describe('compareEvidence identical basis', function () {
    test('diffs namespaced metrics and findings for identical external analyses', function () {
        $baseline = F::evidenceReport([F::nativeComplexityAnalysis(), F::jscpdAnalysis()]);
        $current = F::evidenceReport([
            F::nativeComplexityAnalysis(),
            F::jscpdAnalysis([
                'metrics' => [F::completeMetric('provider.jscpd.pairs', 2)],
                'findings' => [evidenceTestClonePair('src/B.php')],
            ]),
        ]);
        $jscpd = evidenceTestProvider(Evidence::compareEvidence($baseline, $current), 'jscpd');
        expect($jscpd['status'])->toBe('comparable');
        expect($jscpd['reasons'])->toBe([]);
        expect($jscpd['caveats'])->toBe([]);
        expect($jscpd['baseline'])->toBe(['state' => 'complete', 'scoring' => 'advisory']);
        expect(F::delta($jscpd['metrics'], 'provider.jscpd.pairs')['delta'])->toBe(1);
        expect(array_column($jscpd['findings']['new'], 'path'))->toBe(['src/B.php']);
        expect(array_column($jscpd['findings']['resolved'], 'path'))->toBe(['src/A.php']);
        expect($jscpd['findings']['persistent'])->toBe([]);
    });

    test('a changed source revision is the expected input: content provenance is a caveat, never a refusal', function () {
        $baseline = F::evidenceReport([F::jscpdAnalysis(), F::nativeComplexityAnalysis()]);
        $current = F::evidenceReport([
            F::jscpdAnalysis(['fingerprintSeed' => 'b', 'metrics' => [F::completeMetric('provider.jscpd.pairs', 5)]]),
            F::nativeComplexityAnalysis(['fingerprintSeed' => 'b']),
        ]);
        $evidence = Evidence::compareEvidence($baseline, $current);
        $jscpd = evidenceTestProvider($evidence, 'jscpd');
        expect($jscpd['status'])->toBe('comparable');
        expect(array_column($jscpd['caveats'], 'code'))->toBe(['input-revision-changed']);
        expect(F::delta($jscpd['metrics'], 'provider.jscpd.pairs')['delta'])->toBe(4);
        // Native content changes are the comparison's subject matter, not a per-entry caveat.
        expect(evidenceTestProvider($evidence, 'trellis.complexity')['caveats'])->toBe([]);
    });
});

describe('compareEvidence changed measurement basis', function () {
    test('a changed pinned tool version is a noncomparable provider dimension without diffs', function () {
        $baseline = F::evidenceReport([F::jscpdAnalysis()]);
        $current = F::evidenceReport([F::jscpdAnalysis(['toolVersion' => '5.3.0'])]);
        $jscpd = evidenceTestProvider(Evidence::compareEvidence($baseline, $current), 'jscpd');
        expect($jscpd['status'])->toBe('noncomparable');
        // The tool and its parser moved together: both components are named.
        expect(array_column($jscpd['reasons'], 'code'))->toBe(['provider-identity', 'parser-identity']);
        expect($jscpd['reasons'][0]['message'])->toBe(
            'provider identity differs (jscpd 5.2.1 (adapter 0.2.1, mode token) vs jscpd 5.3.0 (adapter 0.2.1, mode token)): the pinned tool or its wiring changed',
        );
        expect($jscpd)->not->toHaveKey('metrics')
            ->and($jscpd)->not->toHaveKey('findings');
    });

    test('a changed parser alone is a noncomparable provider dimension', function () {
        $current = F::evidenceReport([
            F::jscpdAnalysis(['parser' => ['engine' => 'jscpd.tokenizer', 'version' => '6.0.0']]),
        ]);
        $jscpd = evidenceTestProvider(Evidence::compareEvidence(F::evidenceReport([F::jscpdAnalysis()]), $current), 'jscpd');
        expect($jscpd['status'])->toBe('noncomparable');
        expect(array_column($jscpd['reasons'], 'code'))->toBe(['parser-identity']);
        expect($jscpd['reasons'][0]['message'])->toContain('jscpd.tokenizer');
    });

    test('changed normalized analysis options are a noncomparable provider dimension', function () {
        $current = F::evidenceReport([F::jscpdAnalysis(['analysisOptions' => ['min-tokens' => 60]])]);
        $jscpd = evidenceTestProvider(Evidence::compareEvidence(F::evidenceReport([F::jscpdAnalysis()]), $current), 'jscpd');
        expect(array_column($jscpd['reasons'], 'code'))->toBe(['analysis-options']);
        expect($jscpd['reasons'][0]['message'])->toBe(
            'normalized analysis options differ ({"min-tokens":50} vs {"min-tokens":60}): the normalized configuration changed',
        );
        expect($jscpd)->not->toHaveKey('metrics');
    });

    test('a changed provider option set is a noncomparable provider dimension', function () {
        $current = F::evidenceReport([F::jscpdAnalysis(['providerOptions' => ['ignore-identifiers' => false]])]);
        $jscpd = evidenceTestProvider(Evidence::compareEvidence(F::evidenceReport([F::jscpdAnalysis()]), $current), 'jscpd');
        expect(array_column($jscpd['reasons'], 'code'))->toBe(['provider-identity']);
    });

    test('a changed selection is a noncomparable scope dimension, separate from content provenance', function () {
        $changedPaths = F::evidenceReport([F::jscpdAnalysis(['paths' => ['src/A.php', 'src/B.php']])]);
        $byPaths = evidenceTestProvider(Evidence::compareEvidence(F::evidenceReport([F::jscpdAnalysis()]), $changedPaths), 'jscpd');
        expect($byPaths['status'])->toBe('noncomparable');
        expect(array_column($byPaths['reasons'], 'code'))->toBe(['selection']);
        expect($byPaths['reasons'][0]['message'])->toContain('selected file sets differ (1 vs 2 files)');

        $changedSets = F::evidenceReport([F::jscpdAnalysis(['sourceSets' => ['production', 'test']])]);
        $bySets = evidenceTestProvider(Evidence::compareEvidence(F::evidenceReport([F::jscpdAnalysis()]), $changedSets), 'jscpd');
        expect(array_column($bySets['reasons'], 'code'))->toBe(['selection']);
        expect($bySets['reasons'][0]['message'])->toContain('source sets differ');
    });
});

describe('compareEvidence states and absence', function () {
    test('an incomplete analysis never fabricates diffs', function () {
        $current = F::evidenceReport([F::jscpdAnalysis(['state' => 'incomplete'])]);
        $jscpd = evidenceTestProvider(Evidence::compareEvidence(F::evidenceReport([F::jscpdAnalysis()]), $current), 'jscpd');
        expect($jscpd['status'])->toBe('noncomparable');
        expect(array_column($jscpd['reasons'], 'code'))->toBe(['state-gap']);
        expect($jscpd['reasons'][0]['message'])->toContain('the current analysis is incomplete');
        expect($jscpd)->not->toHaveKey('metrics');
    });

    test('an unavailable analysis on the baseline is a located gap, never churn', function () {
        $baseline = F::evidenceReport([F::jscpdAnalysis(['state' => 'unavailable'])]);
        $jscpd = evidenceTestProvider(Evidence::compareEvidence($baseline, F::evidenceReport([F::jscpdAnalysis()])), 'jscpd');
        expect($jscpd['status'])->toBe('noncomparable');
        expect($jscpd['reasons'][0]['message'])->toContain('the baseline analysis is unavailable');
    });

    test('a provider absent on one side reads as unrequested, never as a regression', function () {
        $baseline = F::evidenceReport([F::jscpdAnalysis()]);
        $current = F::evidenceReport([F::nativeComplexityAnalysis()]);
        $jscpd = evidenceTestProvider(Evidence::compareEvidence($baseline, $current), 'jscpd');
        expect($jscpd['status'])->toBe('absent-on-current');
        expect(array_column($jscpd['reasons'], 'code'))->toBe(['not-carried']);
        expect($jscpd['current'])->toBe(['state' => 'unrequested', 'scoring' => null]);
        expect($jscpd)->not->toHaveKey('metrics');
    });

    test('an explicitly unrequested provider on both sides is an explicit absence', function () {
        $baseline = F::evidenceReport([F::jscpdAnalysis(['state' => 'unrequested'])]);
        $current = F::evidenceReport([F::jscpdAnalysis(['state' => 'unrequested'])]);
        $jscpd = evidenceTestProvider(Evidence::compareEvidence($baseline, $current), 'jscpd');
        expect($jscpd['status'])->toBe('unrequested');
        expect($jscpd['reasons'])->toBe([]);
        expect($jscpd)->not->toHaveKey('metrics');
    });

    test('an unrequested provider becoming requested still reads as absent, not new churn', function () {
        $baseline = F::evidenceReport([F::jscpdAnalysis(['state' => 'unrequested'])]);
        $current = F::evidenceReport([F::jscpdAnalysis()]);
        $jscpd = evidenceTestProvider(Evidence::compareEvidence($baseline, $current), 'jscpd');
        expect($jscpd['status'])->toBe('absent-on-baseline');
        expect($jscpd['reasons'][0]['message'])->toContain('does not request');
    });

    test('a pre-provider report carries no provider evidence at all', function () {
        expect(Evidence::compareEvidence(F::preProviderReport(), F::preProviderReport())['providers'])->toBe([]);
    });
});

describe('compareEvidence native entries and determinism', function () {
    test('native entries compare by recorded identity without duplicating report evidence', function () {
        $evidence = Evidence::compareEvidence(
            F::evidenceReport([F::nativeComplexityAnalysis()]),
            F::evidenceReport([F::nativeComplexityAnalysis()]),
        );
        $native = evidenceTestProvider($evidence, 'trellis.complexity');
        expect($native['status'])->toBe('comparable');
        expect($native['reasons'])->toBe([]);
        // Native values live in the report's metrics/findings areas — never diffed per entry.
        expect($native)->not->toHaveKey('metrics')
            ->and($native)->not->toHaveKey('findings');
    });

    test('a native entry with a changed selection is noncomparable by recorded identity', function () {
        $current = F::evidenceReport([F::nativeComplexityAnalysis(['paths' => ['src/A.php', 'src/C.php']])]);
        $native = evidenceTestProvider(
            Evidence::compareEvidence(F::evidenceReport([F::nativeComplexityAnalysis()]), $current),
            'trellis.complexity',
        );
        expect($native['status'])->toBe('noncomparable');
        expect(array_column($native['reasons'], 'code'))->toBe(['selection']);
    });

    test('orders providers by id and is byte-identical on repeated comparison', function () {
        $baseline = F::evidenceReport([F::nativeComplexityAnalysis(), F::jscpdAnalysis()]);
        $current = F::evidenceReport([
            F::nativeComplexityAnalysis(),
            F::jscpdAnalysis(['state' => 'incomplete', 'toolVersion' => '5.3.0', 'paths' => ['src/Z.php']]),
        ]);
        $first = Evidence::compareEvidence($baseline, $current);
        $second = Evidence::compareEvidence($baseline, $current);
        expect(Json::encode($second))->toBe(Json::encode($first));
        expect(array_column($first['providers'], 'providerId'))->toBe(['jscpd', 'trellis.complexity']);
    });
});
