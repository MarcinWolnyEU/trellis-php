<?php

declare(strict_types=1);

use Trellis\Metrics\DuplicationDetect;
use Trellis\Tests\Metrics\Support\DuplicationFixtures as Fixtures;

describe('detectClones', function () {
    test('completes forty copies through the stable token-stream entry point', function () {
        $result = DuplicationDetect::detectClones(Fixtures::repeatedStreams(40));
        expect($result['exhaustion'])->toBeNull()
            ->and($result['tokenCount'])->toBe(9160)
            ->and($result['groups'])->toHaveCount(1)
            ->and($result['groups'][0]['tokenCount'])->toBe(229)
            ->and($result['groups'][0]['members'])->toHaveCount(40);
    });

    test('locates lowered-budget failure without returning unfinished groups', function () {
        $result = DuplicationDetect::detectClones(Fixtures::repeatedStreams(2), ['maxTokens' => 100, 'maxMatchWork' => 1000]);
        expect($result['exhaustion'])->toBe(['kind' => 'token-count', 'limit' => 100, 'phase' => 'input'])
            ->and($result['groups'])->toBe([]);
    });
});
