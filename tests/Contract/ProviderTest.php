<?php

declare(strict_types=1);

use Trellis\Contract\Provider;

function nativeIdentityFixture(): array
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

function externalIdentityFixture(): array
{
    return [
        'kind' => 'external',
        'id' => 'jscpd',
        'toolVersion' => '5.2.1',
        'adapterVersion' => '0.2.1',
        'mode' => 'token',
        'options' => ['ignore-identifiers' => true, 'max-gap-lines' => 2],
    ];
}

describe('providerState schema', function () {
    test('accepts exactly the five SPEC §16.2 states', function () {
        expect(Provider::PROVIDER_STATES)->toBe(['unrequested', 'unavailable', 'unsupported', 'incomplete', 'complete']);
        foreach (Provider::PROVIDER_STATES as $state) {
            expect(Provider::providerState()->parse($state))->toBe($state);
        }
        expect(Provider::providerState()->accepts('not-applicable'))->toBeFalse();
    });
});

describe('producerKind schema', function () {
    test('accepts native and external producers only', function () {
        expect(Provider::PRODUCER_KINDS)->toBe(['native', 'external']);
        foreach (Provider::PRODUCER_KINDS as $kind) {
            expect(Provider::producerKind()->parse($kind))->toBe($kind);
        }
        expect(Provider::producerKind()->accepts('plugin'))->toBeFalse();
    });
});

describe('providerIdentity schema', function () {
    test('round-trips a native and an external identity with normalized options', function () {
        expect(Provider::providerIdentity()->parse(nativeIdentityFixture()))->toBe(nativeIdentityFixture())
            ->and(Provider::providerIdentity()->parse(externalIdentityFixture()))->toBe(externalIdentityFixture());
    });

    test('rejects a native provider id outside the trellis namespace', function () {
        $result = Provider::providerIdentity()->safeParse([...nativeIdentityFixture(), 'id' => 'duplication']);
        expect($result->success)->toBeFalse()
            ->and($result->issues()[0]['message'])->toBe("a native provider id must be under the 'trellis.' namespace");
    });

    test('rejects an external provider id under the reserved trellis namespace', function () {
        expect(Provider::providerIdentity()->accepts([...externalIdentityFixture(), 'id' => 'trellis.jscpd']))->toBeFalse();
    });

    test('rejects malformed versions, an empty mode, and unknown keys', function () {
        expect(Provider::providerIdentity()->accepts([...externalIdentityFixture(), 'toolVersion' => '5.2']))->toBeFalse()
            ->and(Provider::providerIdentity()->accepts([...externalIdentityFixture(), 'adapterVersion' => 'latest']))->toBeFalse()
            ->and(Provider::providerIdentity()->accepts([...externalIdentityFixture(), 'mode' => '']))->toBeFalse()
            ->and(Provider::providerIdentity()->accepts([...externalIdentityFixture(), 'extra' => true]))->toBeFalse();
    });

    test('rejects non-kebab option keys', function () {
        expect(Provider::providerIdentity()->accepts([...externalIdentityFixture(), 'options' => ['MaxGapLines' => 2]]))->toBeFalse();
    });

    test('rejects execution-only option keys (machine paths, timestamps, durations)', function () {
        foreach (['duration-ms', 'duration', 'elapsed-ms', 'timestamp', 'started-at', 'finished-at', 'machine-path', 'scratch-path', 'exit-code'] as $key) {
            expect(Provider::providerIdentity()->accepts([...externalIdentityFixture(), 'options' => [$key => 1]]))->toBeFalse();
        }
    });

    test('rejects non-scalar option values', function () {
        expect(Provider::providerIdentity()->accepts([...externalIdentityFixture(), 'options' => ['flags' => ['a']]]))->toBeFalse()
            ->and(Provider::providerIdentity()->accepts([...externalIdentityFixture(), 'options' => ['similarity' => NAN]]))->toBeFalse()
            ->and(Provider::providerIdentity()->accepts([...externalIdentityFixture(), 'options' => ['note' => '']]))->toBeFalse();
    });
});

describe('namespacedEvidenceId', function () {
    test('composes the reserved provider namespace and reports membership', function () {
        expect(Provider::namespacedEvidenceId('jscpd', 'clone-pair'))->toBe('provider.jscpd.clone-pair')
            ->and(Provider::isNamespacedEvidenceId('provider.jscpd.clone-pair', 'jscpd'))->toBeTrue()
            ->and(Provider::isNamespacedEvidenceId('provider.deptrac.clone-pair', 'jscpd'))->toBeFalse()
            ->and(Provider::isNamespacedEvidenceId('duplication.density', 'jscpd'))->toBeFalse()
            ->and(Provider::EVIDENCE_NAMESPACE)->toBe('provider')
            ->and(Provider::NATIVE_NAMESPACE)->toBe('trellis');
    });
});

describe('capabilityDeclarations schema', function () {
    test('accepts a set of distinct capability declarations', function () {
        $declarations = [
            ['providerId' => 'trellis.duplication', 'capabilityId' => 'duplication.groups'],
            ['providerId' => 'jscpd', 'capabilityId' => 'duplication.pairs'],
            ['providerId' => 'dead-code-detector', 'capabilityId' => 'reachability.exports'],
        ];
        expect(Provider::capabilityDeclarations()->parse($declarations))->toBe($declarations);
    });

    test('rejects a capability declared twice by the same provider', function () {
        expect(Provider::capabilityDeclarations()->accepts([
            ['providerId' => 'jscpd', 'capabilityId' => 'duplication.pairs'],
            ['providerId' => 'jscpd', 'capabilityId' => 'duplication.pairs'],
        ]))->toBeFalse();
    });

    test('rejects a capability declared by two different providers', function () {
        $result = Provider::capabilityDeclarations()->safeParse([
            ['providerId' => 'jscpd', 'capabilityId' => 'duplication.pairs'],
            ['providerId' => 'deptrac', 'capabilityId' => 'duplication.pairs'],
        ]);
        expect($result->success)->toBeFalse()
            ->and($result->issues()[0]['path'])->toBe([1, 'capabilityId'])
            ->and($result->issues()[0]['message'])->toBe('capability "duplication.pairs" is declared by both "jscpd" and "deptrac"');
    });

    test('rejects malformed capability ids', function () {
        expect(Provider::capabilityDeclarations()->accepts([['providerId' => 'jscpd', 'capabilityId' => 'Pairs']]))->toBeFalse();
    });
});
