<?php

declare(strict_types=1);

use Trellis\Safeguards\CiKeys;

// No upstream test: the keys each position of a CI file may hold (`CiKeys`): a key that is on no list of its position costs the credit.

describe('the key lists (CiKeys)', function () {
    test('a key off the list of its position is named, a key on it is not', function () {
        expect(CiKeys::unknown('gitlab.job', ['script' => 'x', 'cache' => [], 'artifacts' => []]))->toBeNull()
            ->and(CiKeys::unknown('gitlab.job', ['script' => 'x', 'run_if' => 'never']))->toBe('run_if')
            ->and(CiKeys::unknown('gitlab.inherit', ['variables' => false, 'default' => true]))->toBeNull()
            ->and(CiKeys::unknown('gitlab.inherit', ['services' => false]))->toBe('services')
            ->and(CiKeys::unknown('gitlab.job', null))->toBeNull();
    });
});
