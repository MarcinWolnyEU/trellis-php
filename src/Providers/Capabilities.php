<?php

declare(strict_types=1);

namespace Trellis\Providers;

use Trellis\Contract\Primitives;
use Trellis\Contract\Provider;
use Trellis\Contract\Schema\ObjectSchema;
use Trellis\Contract\Schema\RefinementContext;
use Trellis\Contract\Schema\SchemaCache;
use Trellis\Contract\Schema\StringSchema;
use Trellis\Contract\Schema\Z;

/**
 * Port of src/providers/capabilities.ts — supported-provider capability
 * metadata (SPEC §16.1/§16.2/§16.7).
 *
 * The static, typed record of the external quality-evidence providers
 * trellis-php knows — so a provider request can be validated as *known*
 * configuration before any adapter exists (SPEC §16.2/§16.3; unknown ids are
 * operational errors) — together with the capabilities each is contracted to
 * own and the support status of those capabilities today. This is metadata,
 * not a runtime: no adapter, resolution, or execution lives here.
 * Adapter-owning steps update their entry when they deliver; request surfaces
 * read the recorded status and reason so a not-yet-delivered or gated
 * capability is reported truthfully as `unsupported`, never as a clean result
 * (§16.2).
 *
 * Provider ids follow conventions §6.7: `jscpd`, `deptrac` (peer of
 * dependency-cruiser), `dead-code-detector` (peer of knip) and `sonarphp`
 * (peer of SonarJS). **Phase 1 delivers no adapter**: jscpd, deptrac and
 * dead-code-detector are `adapter-pending` and sonarphp stays `deferred`
 * (gated like upstream SonarJS, with its recorded decision). Every request
 * therefore resolves to `unsupported` with the reason
 * {@see self::PHASE1_REASON}.
 *
 * Scoring (SPEC §16.5) is structurally recorded: every entry pins
 * `unscored: true` as a schema literal, so this metadata cannot declare a
 * scored capability or a new scoring weight without a schema change — which
 * is the point.
 */
final class Capabilities
{
    /**
     * Delivery statuses a known provider's capability set can carry.
     * `delivered` means an executable adapter exists and requests resolve
     * **per run**. `adapter-pending` and `deferred` mean **no executable
     * capability exists today**: either no adapter is delivered yet or the
     * capability is gated by a recorded decision.
     */
    public const PROVIDER_SUPPORT_STATUSES = ['delivered', 'adapter-pending', 'deferred'];

    /** The recorded reason every phase-1 request resolves with (conventions §6.7). */
    public const PHASE1_REASON = 'adapter not delivered in trellis-php phase 1';

    /**
     * The known external provider set (SPEC §16.1's contracted candidates,
     * PHP ids). Validated by {@see self::supportedProviders()} and the
     * capability tests: every entry against
     * {@see self::providerCapabilityStatusSchema()} and the flattened
     * capability set against {@see Provider::capabilityDeclarations()}.
     */
    public const SUPPORTED_PROVIDERS = [
        [
            'providerId' => 'jscpd',
            'capabilityIds' => ['duplication.exact', 'duplication.normalized', 'duplication.near'],
            'unscored' => true,
            'status' => 'adapter-pending',
            'requestState' => 'unsupported',
            'reason' => self::PHASE1_REASON,
        ],
        [
            'providerId' => 'deptrac',
            'capabilityIds' => ['architecture.declared-rules'],
            'unscored' => true,
            'status' => 'adapter-pending',
            'requestState' => 'unsupported',
            'reason' => self::PHASE1_REASON,
        ],
        [
            'providerId' => 'dead-code-detector',
            'capabilityIds' => ['reachability.contextual'],
            'unscored' => true,
            'status' => 'adapter-pending',
            'requestState' => 'unsupported',
            'reason' => self::PHASE1_REASON,
        ],
        [
            'providerId' => 'sonarphp',
            'capabilityIds' => ['reasoning.cognitive-complexity', 'bugs.selected-syntax-rules'],
            'unscored' => true,
            'status' => 'deferred',
            'requestState' => 'unsupported',
            'reason' => self::PHASE1_REASON . '; gated like upstream SonarJS (SPEC §16.7): no permitted '
                . 'SonarPHP distribution route or metric interface is established for trellis-php',
            'decision' => [
                'outcome' => 'deferred',
                'record' => 'docs/parity/contract.md',
                'issue' => 'trellis-db3e',
                'prerequisite' => 'trellis-7f5d',
            ],
        ],
    ];

    /** @var list<array<string, mixed>>|null */
    private static ?array $validated = null;

    /** Seeds tracker id shape (`trellis-db3e`). */
    private static function seedsId(): StringSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): StringSchema => Z::string()
            ->regex('^trellis-[a-z0-9]{4}$', 'must be a seeds tracker id'));
    }

    /**
     * The recorded decision behind a `deferred` status (SPEC §16.7). The
     * outcome is a literal `deferred`: clearance is never recorded by editing
     * this value — it is a new versioned change that revises this schema with
     * the clearance evidence.
     */
    public static function deferredDecision(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'outcome' => Z::literal('deferred'),
            'record' => Primitives::relativePath()->refine(
                static fn(mixed $path): bool => str_starts_with((string) $path, 'docs/'),
                'the decision record is a repo-relative path under docs/',
            ),
            'issue' => self::seedsId(),
            // The separately tracked prerequisite that would clear the deferral.
            'prerequisite' => self::seedsId(),
        ]));
    }

    /**
     * One known external provider: its id, the capabilities it is contracted to
     * own, its current support status, the state a request resolves to while
     * that status stands, and the located reason recorded with it.
     * (Upstream `providerCapabilityStatusSchema`; the `Schema` suffix stays
     * because {@see self::providerCapabilityStatus()} is the lookup.)
     */
    public static function providerCapabilityStatusSchema(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'providerId' => Provider::providerId(),
            'capabilityIds' => Z::array(Primitives::dottedId())->min(1),
            'unscored' => Z::literal(true),
            'status' => Z::enum(self::PROVIDER_SUPPORT_STATUSES),
            'requestState' => Provider::providerState()->optional(),
            'reason' => Z::string()->min(1),
            'decision' => self::deferredDecision()->optional(),
        ])->superRefine(static function (array $entry, RefinementContext $ctx): void {
            if (Provider::isNativeId($entry['providerId'])) {
                $ctx->addIssue(
                    "external provider metadata must not use the reserved 'trellis.' namespace",
                    ['providerId'],
                );
            }
            $requestState = $entry['requestState'] ?? null;
            if ($entry['status'] === 'delivered') {
                if ($requestState !== null) {
                    $ctx->addIssue(
                        'a delivered capability resolves per run — requestState records only capabilities whose requests cannot execute',
                        ['requestState'],
                    );
                }
            } elseif ($requestState !== 'unsupported') {
                $ctx->addIssue(
                    "a provider in this table has no executable capability: its requests resolve to 'unsupported'",
                    ['requestState'],
                );
            }
            $hasDecision = array_key_exists('decision', $entry);
            if ($entry['status'] === 'deferred' && !$hasDecision) {
                $ctx->addIssue('a deferred provider must carry the recorded decision', ['status']);
            }
            if ($entry['status'] !== 'deferred' && $hasDecision) {
                $ctx->addIssue('only a deferred provider carries a decision record', ['decision']);
            }
        }));
    }

    /**
     * The validated table (memoized): every entry against the status schema
     * and capability ownership unique across providers — a drifted table
     * fails here, loudly, before any consumer reads it.
     *
     * @return list<array<string, mixed>>
     */
    public static function supportedProviders(): array
    {
        if (self::$validated === null) {
            /** @var list<array<string, mixed>> $validated */
            $validated = Z::array(self::providerCapabilityStatusSchema())->parse(self::SUPPORTED_PROVIDERS);
            Provider::capabilityDeclarations()->parse(self::declarationsOf($validated));
            self::$validated = $validated;
        }

        return self::$validated;
    }

    /** Whether `$id` names a known external provider (unknown ids are operational errors, SPEC §16.3). */
    public static function isKnownProviderId(string $id): bool
    {
        return self::providerCapabilityStatus($id) !== null;
    }

    /**
     * The recorded capability status for a known provider id; `null` for
     * unknown ids (upstream `undefined`).
     *
     * @return array<string, mixed>|null
     */
    public static function providerCapabilityStatus(string $id): ?array
    {
        foreach (self::supportedProviders() as $entry) {
            if ($entry['providerId'] === $id) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * The supported provider ids in table order.
     *
     * @return list<string>
     */
    public static function supportedProviderIds(): array
    {
        return array_map(static fn(array $entry): string => $entry['providerId'], self::supportedProviders());
    }

    /**
     * The capability declarations implied by the table (ownership already
     * validated).
     *
     * @return list<array{providerId: string, capabilityId: string}>
     */
    public static function supportedCapabilityDeclarations(): array
    {
        return self::declarationsOf(self::supportedProviders());
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return list<array{providerId: string, capabilityId: string}>
     */
    private static function declarationsOf(array $entries): array
    {
        $declarations = [];
        foreach ($entries as $entry) {
            foreach ($entry['capabilityIds'] as $capabilityId) {
                $declarations[] = ['providerId' => $entry['providerId'], 'capabilityId' => $capabilityId];
            }
        }

        return $declarations;
    }
}
