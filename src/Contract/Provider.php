<?php

declare(strict_types=1);

namespace Trellis\Contract;

use Trellis\Contract\Schema\ArraySchema;
use Trellis\Contract\Schema\EnumSchema;
use Trellis\Contract\Schema\ObjectSchema;
use Trellis\Contract\Schema\RecordSchema;
use Trellis\Contract\Schema\RefinementContext;
use Trellis\Contract\Schema\SchemaCache;
use Trellis\Contract\Schema\StringSchema;
use Trellis\Contract\Schema\Z;

/**
 * Port of src/contract/provider.ts — provider identity and capability
 * contracts (SPEC §16.1–16.2).
 *
 * A **provider** is a pinned, deterministic local analysis tool (SPEC §16.1)
 * — either a **native** trellis analyzer or an **external** pinned tool
 * (jscpd, deptrac, dead-code-detector, …) explicitly enabled by the operator.
 * This module types what identifies one: a stable id, the pinned tool
 * version, the trellis adapter version, and the exact mode/option set
 * supplied (§16.2), plus the capability declarations a registry dispatches
 * over.
 *
 * Determinism: identity carries only measurement-relevant data. Machine
 * paths, timestamps and durations are *execution metadata*, never identity —
 * they are structurally rejected here (reserved option keys) and may be
 * recorded only on {@see Analysis::executionMetadata()}, which never feeds
 * {@see Analysis::measurementIdentity()}.
 *
 * Namespace rules (§16.5): native analyzers own the `trellis.` id prefix;
 * external evidence ids and finding kinds own the reserved `provider.` prefix
 * (see {@see self::namespacedEvidenceId()}) so provider evidence can never
 * collide with native metrics or native finding kinds.
 */
final class Provider
{
    /**
     * The five allowed provider-analysis states (SPEC §16.2) — provider-only,
     * never conflated with the native analysis states ({@see States}) or the
     * native completeness rollup.
     */
    public const PROVIDER_STATES = ['unrequested', 'unavailable', 'unsupported', 'incomplete', 'complete'];

    /**
     * Producer kinds (§16.1): native trellis analyzers and external pinned
     * tools share one minimum result interface ({@see AnalysisResult}).
     */
    public const PRODUCER_KINDS = ['native', 'external'];

    /** Id namespace owned by native trellis analyzers (`trellis.duplication`, …). */
    public const NATIVE_NAMESPACE = 'trellis';

    /** Reserved id namespace for external-provider evidence (metrics, finding kinds). */
    public const EVIDENCE_NAMESPACE = 'provider';

    /**
     * Option keys reserved for execution metadata. Machine paths, timestamps
     * and durations describe *how* a run happened, never *which* analysis it
     * was; they are excluded from measurement identity and recorded only on
     * execution metadata.
     */
    private const RESERVED_EXECUTION_OPTION_KEYS = [
        'duration-ms',
        'duration',
        'elapsed-ms',
        'timestamp',
        'started-at',
        'finished-at',
        'machine-path',
        'scratch-path',
        'exit-code',
    ];

    public static function providerState(): EnumSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): EnumSchema => Z::enum(self::PROVIDER_STATES));
    }

    public static function producerKind(): EnumSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): EnumSchema => Z::enum(self::PRODUCER_KINDS));
    }

    /** Stable provider id — a dotted identifier (`trellis.duplication`, `jscpd`, `deptrac`). */
    public static function providerId(): StringSchema
    {
        return Primitives::dottedId();
    }

    /**
     * Normalized relevant configuration (§16.2): scalar options keyed by
     * kebab-case identifiers. Producers normalize away machine-specific values
     * (paths are repo-relative or absent) so identity stays deterministic.
     */
    public static function providerOptions(): RecordSchema
    {
        return SchemaCache::get(__METHOD__, static function (): RecordSchema {
            $key = Z::string()
                ->regex('^[a-z][a-z0-9-]*$', 'must be a kebab-case identifier')
                ->refine(
                    static fn(mixed $key): bool => !in_array($key, self::RESERVED_EXECUTION_OPTION_KEYS, true),
                    'machine paths, timestamps and durations are execution metadata, never analysis identity',
                );
            $value = Z::union([Z::string()->min(1), Primitives::finiteNumber(), Z::boolean()]);

            return Z::record($key, $value);
        });
    }

    /**
     * Provider identity (§16.2): stable id, pinned tool version, trellis
     * adapter version, and the exact mode/option set supplied. `kind` is
     * explicit and cross-checked against the id namespace: native analyzers
     * live under `trellis.*`, and an external tool never does.
     */
    public static function providerIdentity(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'kind' => self::producerKind(),
            'id' => self::providerId(),
            'toolVersion' => Primitives::versionString(),
            'adapterVersion' => Primitives::versionString(),
            'mode' => Z::string()->min(1),
            'options' => self::providerOptions(),
        ])->superRefine(static function (array $identity, RefinementContext $ctx): void {
            $isNativeId = self::isNativeId($identity['id']);
            if ($identity['kind'] === 'native' && !$isNativeId) {
                $ctx->addIssue("a native provider id must be under the 'trellis.' namespace", ['id']);
            }
            if ($identity['kind'] === 'external' && $isNativeId) {
                $ctx->addIssue("an external provider id must not use the reserved 'trellis.' namespace", ['id']);
            }
        }));
    }

    /** Whether `$id` is `trellis` or under the `trellis.` namespace. */
    public static function isNativeId(string $id): bool
    {
        return $id === self::NATIVE_NAMESPACE || str_starts_with($id, self::NATIVE_NAMESPACE . '.');
    }

    /** The namespaced identity external evidence uses: `provider.<providerId>.<name>`. */
    public static function namespacedEvidenceId(string $providerId, string $name): string
    {
        return self::EVIDENCE_NAMESPACE . ".{$providerId}.{$name}";
    }

    /** Whether `$id` is evidence of the given external provider (`provider.<providerId>.…`). */
    public static function isNamespacedEvidenceId(string $id, string $providerId): bool
    {
        return str_starts_with($id, self::EVIDENCE_NAMESPACE . ".{$providerId}.");
    }

    /** One capability declaration: the provider id and a capability it provides (`jscpd` / `duplication.near`). */
    public static function providerCapability(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'providerId' => self::providerId(),
            'capabilityId' => Primitives::dottedId(),
        ]));
    }

    /**
     * A set of capability declarations. A capability id has exactly one owning
     * provider: duplicate declarations (by the same or a different provider)
     * are rejected so a registry can never dispatch ambiguously.
     */
    public static function capabilityDeclarations(): ArraySchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ArraySchema => Z::array(self::providerCapability())
            ->superRefine(static function (array $declarations, RefinementContext $ctx): void {
                $owners = [];
                foreach ($declarations as $index => $declaration) {
                    $capabilityId = $declaration['capabilityId'];
                    if (isset($owners[$capabilityId])) {
                        $ctx->addIssue(
                            "capability \"{$capabilityId}\" is declared by both \"{$owners[$capabilityId]}\" and \"{$declaration['providerId']}\"",
                            [$index, 'capabilityId'],
                        );
                        continue;
                    }
                    $owners[$capabilityId] = $declaration['providerId'];
                }
            }));
    }
}
