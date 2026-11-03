<?php

declare(strict_types=1);

/*
 * Analysis-result contract tests — acceptance paths (SPEC §16.2). The
 * state-matrix and namespacing rejection cases live in
 * AnalysisResultStatesTest.php; shared fixtures in
 * Fixtures/AnalysisResultFixtures.php.
 */

use Trellis\Contract\Analysis;
use Trellis\Contract\AnalysisResult;
use Trellis\Contract\Metric;
use Trellis\Tests\Contract\Fixtures\AnalysisResultFixtures as F;

describe('analysisResult schema', function () {
    test('accepts an unrequested analysis with no evidence', function () {
        $parsed = AnalysisResult::analysisResult()->parse(['provider' => F::externalProvider(), 'state' => 'unrequested']);
        expect($parsed['state'])->toBe('unrequested');
    });

    test('accepts unavailable and unsupported analyses located with a reason', function () {
        foreach (['unavailable', 'unsupported'] as $state) {
            $parsed = AnalysisResult::analysisResult()->parse([
                'provider' => F::externalProvider(),
                'state' => $state,
                'reason' => $state === 'unavailable' ? 'pinned binary missing' : 'deferred by the distribution decision',
                'location' => 'bin/jscpd',
                'analysis' => F::fullAnalysis(),
            ]);
            expect($parsed['state'])->toBe($state);
        }
    });

    test('accepts an incomplete analysis showing its coverage gap', function () {
        $parsed = AnalysisResult::analysisResult()->parse([
            'provider' => F::externalProvider(),
            'state' => 'incomplete',
            'analysis' => F::fullAnalysis(),
            'observedCoverage' => F::partialCoverage(),
            'reason' => 'the supported php parser was missing',
            'metrics' => [F::externalMetric()],
            'findings' => [F::externalFinding()],
            'cloneEvidence' => [F::externalPair()],
        ]);
        expect($parsed['observedCoverage']['analyzedFiles'])->toBe(['src/A.php']);
    });

    test('accepts a complete analysis with namespaced external evidence', function () {
        $parsed = AnalysisResult::analysisResult()->parse([
            'provider' => F::externalProvider(),
            'state' => 'complete',
            'analysis' => F::fullAnalysis(),
            'observedCoverage' => F::fullCoverage(),
            'execution' => ['durationMs' => 35, 'exitCode' => 0],
            'metrics' => [F::externalMetric()],
            'findings' => [F::externalFinding()],
            'cloneEvidence' => [F::externalPair()],
        ]);
        expect($parsed['metrics'][0]['id'])->toBe('provider.jscpd.pairs');
    });

    test('accepts a complete native analysis carrying native identities', function () {
        $parsed = AnalysisResult::analysisResult()->parse([
            'provider' => F::nativeProvider(),
            'state' => 'complete',
            'analysis' => F::fullAnalysis(),
            'observedCoverage' => F::fullCoverage(),
            'metrics' => [Metric::metricValue()->parse([
                'id' => 'duplication.density',
                'state' => 'complete',
                'value' => 0.03,
                'unit' => 'ratio',
                'numerator' => 40,
                'denominator' => 1328,
            ])],
        ]);
        expect($parsed['provider']['kind'])->toBe('native');
    });

    test('accepts a complete analysis over an empty selection', function () {
        $emptySelection = Analysis::analysisIdentity()->parse([
            ...F::fullAnalysis(),
            'selection' => ['sourceSets' => ['production'], 'files' => []],
        ]);
        $parsed = AnalysisResult::analysisResult()->parse([
            'provider' => F::externalProvider(),
            'state' => 'complete',
            'analysis' => $emptySelection,
            'observedCoverage' => F::emptyCoverage(),
        ]);
        expect($parsed['observedCoverage']['analyzedFiles'])->toBe([]);
    });

    test('rejects unknown result keys', function () {
        expect(AnalysisResult::analysisResult()->accepts([
            'provider' => F::externalProvider(),
            'state' => 'unrequested',
            'policy' => 'required',
        ]))->toBeFalse();
    });

    test('rejects coverage outside the observed-coverage shape', function () {
        expect(AnalysisResult::analysisResult()->accepts([
            'provider' => F::externalProvider(),
            'state' => 'complete',
            'analysis' => F::fullAnalysis(),
            'observedCoverage' => [...F::emptyCoverage(), 'analyzedFiles' => ['/abs/A.php']],
        ]))->toBeFalse()
            ->and(Analysis::observedCoverage()->accepts([...F::emptyCoverage(), 'analyzedFiles' => ['/abs/A.php']]))->toBeFalse();
    });
});
