<?php

declare(strict_types=1);

use Trellis\Contract\Provider;
use Trellis\Contract\Schema\SchemaError;
use Trellis\Providers\Capabilities;

/** A minimal valid entry, mutated per rejection case. */
function capabilityEntry(array $overrides = []): array
{
    return [
        'providerId' => 'jscpd',
        'capabilityIds' => ['duplication.exact'],
        'unscored' => true,
        'status' => 'adapter-pending',
        'requestState' => 'unsupported',
        'reason' => 'contracted duplication-evidence candidate; no adapter delivered yet',
        ...$overrides,
    ];
}

function sonarDecision(): array
{
    return [
        'outcome' => 'deferred',
        'record' => 'docs/parity/contract.md',
        'issue' => 'trellis-db3e',
        'prerequisite' => 'trellis-7f5d',
    ];
}

describe('supported provider capability metadata', function () {
    test('declares exactly the contracted external provider set with PHP ids (SPEC §16.1)', function () {
        $ids = Capabilities::supportedProviderIds();
        sort($ids);
        expect($ids)->toBe(['dead-code-detector', 'deptrac', 'jscpd', 'sonarphp'])
            ->and(Capabilities::supportedProviders())->toBe(Capabilities::SUPPORTED_PROVIDERS);
    });

    test('keeps capability ownership unique across providers via the contract declarations', function () {
        $declarations = Capabilities::supportedCapabilityDeclarations();
        expect(Provider::capabilityDeclarations()->parse($declarations))->toBe($declarations)
            ->and($declarations)->toHaveCount(7);
    });

    test('marks every provider unscored and resolves every phase-1 request to unsupported (SPEC §16.5)', function () {
        foreach (Capabilities::supportedProviders() as $provider) {
            expect($provider['unscored'])->toBeTrue()
                ->and($provider['status'])->not->toBe('delivered')
                ->and($provider['requestState'])->toBe('unsupported')
                ->and($provider['reason'])->toStartWith(Capabilities::PHASE1_REASON);
        }
        expect(Capabilities::PHASE1_REASON)->toBe('adapter not delivered in trellis-php phase 1');
    });

    test('identifies known provider ids and rejects unknown ones as null', function () {
        foreach (Capabilities::supportedProviders() as $provider) {
            expect(Capabilities::isKnownProviderId($provider['providerId']))->toBeTrue()
                ->and(Capabilities::providerCapabilityStatus($provider['providerId']))->toBe($provider);
        }
        foreach (['eslint', 'dependency-cruiser', 'knip', 'sonarjs'] as $unknown) {
            expect(Capabilities::isKnownProviderId($unknown))->toBeFalse()
                ->and(Capabilities::providerCapabilityStatus($unknown))->toBeNull();
        }
    });

    test('keeps sonarphp gated like upstream SonarJS, with its recorded deferral decision', function () {
        $sonar = Capabilities::providerCapabilityStatus('sonarphp');
        expect($sonar['status'])->toBe('deferred')
            ->and($sonar['requestState'])->toBe('unsupported')
            ->and($sonar['decision'])->toBe(sonarDecision())
            ->and($sonar['reason'])->toContain('gated like upstream SonarJS');
        // The record the decision cites exists in the repository.
        $record = dirname(__DIR__, 2) . '/' . $sonar['decision']['record'];
        expect(file_get_contents($record))->toContain('Outcome: DEFERRED');
    });

    test('rejects metadata that claims a scored capability or a fixed resolution for a delivered one', function () {
        $schema = Capabilities::providerCapabilityStatusSchema();
        expect(fn() => $schema->parse(capabilityEntry(['unscored' => false])))->toThrow(SchemaError::class, 'unscored')
            ->and(fn() => $schema->parse(capabilityEntry(['requestState' => 'complete'])))->toThrow(SchemaError::class, 'requestState')
            ->and(fn() => $schema->parse(capabilityEntry(['requestState' => 'unavailable'])))->toThrow(SchemaError::class, 'requestState')
            // A delivered capability must not claim a fixed request state.
            ->and(fn() => $schema->parse(capabilityEntry(['status' => 'delivered'])))
            ->toThrow(SchemaError::class, 'delivered capability resolves per run');
        $delivered = capabilityEntry(['status' => 'delivered']);
        unset($delivered['requestState']);
        expect($schema->accepts($delivered))->toBeTrue();
    });

    test('rejects entries using the reserved native namespace', function () {
        expect(fn() => Capabilities::providerCapabilityStatusSchema()->parse(capabilityEntry(['providerId' => 'trellis.duplication'])))
            ->toThrow(SchemaError::class, "reserved 'trellis.' namespace");
    });

    test('couples the deferred status to a recorded decision', function () {
        $schema = Capabilities::providerCapabilityStatusSchema();
        expect(fn() => $schema->parse(capabilityEntry(['status' => 'deferred'])))
            ->toThrow(SchemaError::class, 'must carry the recorded decision')
            ->and($schema->accepts(capabilityEntry(['status' => 'deferred', 'decision' => sonarDecision()])))->toBeTrue();
    });

    test('forbids a decision record on adapter-pending providers', function () {
        expect(fn() => Capabilities::providerCapabilityStatusSchema()->parse(capabilityEntry(['decision' => sonarDecision()])))
            ->toThrow(SchemaError::class, 'only a deferred provider carries a decision record');
    });

    test('validates the deferred decision reference shape', function () {
        $schema = Capabilities::deferredDecision();
        expect(fn() => $schema->parse([...sonarDecision(), 'outcome' => 'cleared']))->toThrow(SchemaError::class, 'outcome')
            ->and(fn() => $schema->parse([...sonarDecision(), 'record' => '/absolute/decision.md']))->toThrow(SchemaError::class, 'record')
            ->and(fn() => $schema->parse([...sonarDecision(), 'record' => 'src/Capabilities.php']))->toThrow(SchemaError::class, 'under docs')
            ->and(fn() => $schema->parse([...sonarDecision(), 'issue' => 'not-a-seeds-id']))->toThrow(SchemaError::class, 'seeds tracker id');
    });

    test('exposes the three support statuses — delivered, and the two that cannot execute', function () {
        expect(Capabilities::PROVIDER_SUPPORT_STATUSES)->toBe(['delivered', 'adapter-pending', 'deferred']);
    });
});
