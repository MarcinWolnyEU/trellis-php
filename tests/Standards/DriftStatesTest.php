<?php

declare(strict_types=1);

use Trellis\Standards\DriftStates;

/** Port of src/standards/drift-states.test.ts. */
describe('drift policy', function () {
    test('accepts matched files, approved differences and extra files', function () {
        $summary = ['match' => 4, 'allowed-delta' => 2, 'extra' => 3, 'drift' => 0, 'missing' => 0];
        expect(DriftStates::hasFailingDrift($summary))->toBeFalse()
            ->and(DriftStates::failingDriftCount($summary))->toBe(0);
    });

    test('fails when a required canonical file is missing', function () {
        $summary = ['match' => 4, 'allowed-delta' => 0, 'extra' => 0, 'drift' => 0, 'missing' => 1];
        expect(DriftStates::hasFailingDrift($summary))->toBeTrue()
            ->and(DriftStates::failingDriftCount($summary))->toBe(1);
    });

    test('counts only divergent and missing files in a mixed result', function () {
        $summary = ['match' => 5, 'allowed-delta' => 2, 'extra' => 4, 'drift' => 2, 'missing' => 3];
        expect(DriftStates::hasFailingDrift($summary))->toBeTrue()
            ->and(DriftStates::failingDriftCount($summary))->toBe(5);
    });

    test('names the vocabulary and the failing subset', function () {
        expect(DriftStates::DRIFT_STATES)->toBe(['match', 'allowed-delta', 'drift', 'missing', 'extra'])
            ->and(DriftStates::FAILING_DRIFT_STATES)->toBe(['drift', 'missing']);
    });
});
