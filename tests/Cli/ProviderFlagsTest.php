<?php

declare(strict_types=1);

/*
 * Port of src/cli/provider-flags.test.ts — `--provider` flag translation
 * (SPEC §16.4, trellis-5ee9). Pure data shaping: valid selections fold into
 * exactly the declarative `providers` block the core accepts, and every bad
 * selection is an actionable operational CliError (exit 1, SPEC §16.3) —
 * never a silently ignored or reinterpreted value. PHP provider ids
 * (conventions §6.7): dead-code-detector, deptrac, jscpd, sonarphp.
 */

use Trellis\Cli\CliError;
use Trellis\Cli\ExitCodes;
use Trellis\Cli\ProviderFlags;

function expectOperationalFlagError(array $selections, string $fragment): void
{
    try {
        ProviderFlags::providerSelectionFromFlags($selections);
        throw new RuntimeException('expected selections ' . json_encode($selections) . ' to fail');
    } catch (CliError $error) {
        expect($error->exitCode)->toBe(ExitCodes::ERROR)
            ->and($error->getMessage())->toContain($fragment);
    }
}

describe('providerSelectionFromFlags', function () {
    test('translates valid selections into the core providers block', function () {
        expect(ProviderFlags::providerSelectionFromFlags(['jscpd:exact']))->toEqual(['jscpd' => ['mode' => 'exact']])
            ->and(ProviderFlags::providerSelectionFromFlags(['jscpd:near']))->toEqual(['jscpd' => ['mode' => 'near']])
            ->and(ProviderFlags::providerSelectionFromFlags(['dead-code-detector']))->toEqual(['dead-code-detector' => []])
            ->and(ProviderFlags::providerSelectionFromFlags(['sonarphp']))->toEqual(['sonarphp' => []])
            ->and(ProviderFlags::providerSelectionFromFlags(['deptrac']))->toEqual(['deptrac' => []])
            ->and(ProviderFlags::providerSelectionFromFlags(['sonarphp', 'jscpd:normalized', 'dead-code-detector']))
            ->toEqual(['jscpd' => ['mode' => 'normalized'], 'dead-code-detector' => [], 'sonarphp' => []]);
    });

    test('rejects unknown and empty selections actionably', function () {
        expectOperationalFlagError([''], '--provider needs a provider id');
        expectOperationalFlagError(['foo'], 'unknown provider "foo"');
        // The supported vocabulary rides in the message, so it stays actionable.
        expectOperationalFlagError(['foo'], 'supported optional providers are dead-code-detector, deptrac, jscpd, sonarphp');
    });

    test('rejects a missing or unknown jscpd match mode', function () {
        expectOperationalFlagError(['jscpd'], 'provider "jscpd" needs a match mode');
        expectOperationalFlagError(['jscpd:'], 'unknown jscpd match mode ""');
        expectOperationalFlagError(['jscpd:fuzzy'], 'unknown jscpd match mode "fuzzy"');
    });

    test('rejects duplicate and conflicting selections', function () {
        expectOperationalFlagError(['dead-code-detector', 'dead-code-detector'], 'provider "dead-code-detector" is selected more than once');
        expectOperationalFlagError(['jscpd:exact', 'jscpd:exact'], 'provider "jscpd" is selected more than once');
        expectOperationalFlagError(['jscpd:exact', 'jscpd:near'], 'conflicting --provider selections for "jscpd"');
    });

    test('rejects flag options on providers whose requests are declarative', function () {
        expectOperationalFlagError(['sonarphp:rules'], 'provider "sonarphp" takes no flag options');
        expectOperationalFlagError(['dead-code-detector:entries'], 'provider "dead-code-detector" takes no flag options');
        expectOperationalFlagError(['deptrac:rules'], 'provider "deptrac" takes no flag options');
    });

    test('reads the vocabulary from the core capability table', function () {
        expect(ProviderFlags::supportedProviderIds())->toBe(['dead-code-detector', 'deptrac', 'jscpd', 'sonarphp']);
    });
});
