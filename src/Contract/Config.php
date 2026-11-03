<?php

declare(strict_types=1);

namespace Trellis\Contract;

use Trellis\Contract\Schema\ObjectSchema;
use Trellis\Contract\Schema\RefinementContext;
use Trellis\Contract\Schema\SchemaCache;
use Trellis\Contract\Schema\StringSchema;
use Trellis\Contract\Schema\Z;

/**
 * Port of src/contract/config.ts — audit configuration contract (SPEC §6.5,
 * §16.3) — declarative data, never code.
 *
 * Per-repo configuration (`trellis.yaml`, optional; sensible defaults without
 * it) describes source exclusions/classification, optional provider
 * selection, and the failure policy. It contains **no executable hooks**: the
 * schema is pure data (strings, numbers, lists, maps), and strict objects
 * reject any unknown key — including any attempt to smuggle in hook commands
 * or to override scoring weights. Policy budgets gate the run (§9); they
 * never mutate how the index is computed (§7).
 *
 * **Provider selection (§16.4)** is the `providers` block: a strict map of
 * known optional-provider ids to per-provider request data. The trellis-php
 * ids are `jscpd`, `deptrac` (upstream `dependency-cruiser`),
 * `dead-code-detector` (upstream `knip`) and the gated `sonarphp` (upstream
 * `sonarjs`) — conventions §6.7. Selection is *additive evidence only* — a
 * requested provider never changes the native measurement or the score
 * (§16.5), and an absent block (the default) requests nothing. Unknown
 * provider ids are rejected by the schema itself (an unknown request is
 * invalid configuration, an operational error, §16.3 — never a silently
 * ignored key); requesting a provider whose adapter is not delivered (every
 * provider in trellis-php phase 1) is *valid* configuration and resolves to
 * located `unsupported` evidence.
 *
 * Loading/discovery of the config file itself lives in
 * {@see \Trellis\Config\Load}; this class defines only the contract.
 */
final class Config
{
    /** The most globs `source.exclude` and `source.classify` may each hold (trellis-php hardening). */
    public const MAX_GLOBS = 256;
    /** The most `/`-separated segments one source glob may have (trellis-php hardening). */
    public const MAX_GLOB_SEGMENTS = 64;
    /** The longest source glob, in bytes (trellis-php hardening). */
    public const MAX_GLOB_LENGTH = 1024;

    /**
     * Source handling: `exclude` adds glob exclusions to the documented
     * defaults; `classify` maps globs to explicit source-set overrides (SPEC
     * §3.1, §6.5).
     */
    public static function sourceConfig(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'exclude' => Z::array(self::glob())->max(self::MAX_GLOBS, 'at most ' . self::MAX_GLOBS . ' exclude globs')->default([]),
            'classify' => Z::record(self::glob(), Z::enum(Coverage::SOURCE_SETS))
                ->refine(
                    static fn(mixed $value): bool => !is_array($value) || count($value) <= self::MAX_GLOBS,
                    'at most ' . self::MAX_GLOBS . ' classify globs',
                )
                ->default([]),
        ]));
    }

    /**
     * One source glob (trellis-php hardening, docs/parity/contract.md): at most {@see self::MAX_GLOB_LENGTH} bytes and
     * {@see self::MAX_GLOB_SEGMENTS} `/`-separated segments, which bounds the cost of every match
     * (`Trellis\Discovery\Glob`).
     */
    private static function glob(): StringSchema
    {
        return Z::string()->min(1)->max(self::MAX_GLOB_LENGTH)->refine(
            static fn(mixed $value): bool => !is_string($value) || substr_count($value, '/') < self::MAX_GLOB_SEGMENTS,
            'a glob may have at most ' . self::MAX_GLOB_SEGMENTS . ' segments',
        );
    }

    /** A metric budget: the run fails when the measured value exceeds `max`. */
    public static function metricBudget(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'max' => Primitives::finiteNumber()->nonnegative(),
        ]));
    }

    /**
     * Score-regression tolerance against a baseline report (SPEC §9). The two
     * knobs are independent bounds:
     *
     * - `maxIncrease` — **absolute** tolerance in index points (0–100 scale):
     *   the run fails when `current.index - baseline.index` exceeds it.
     * - `maxIncreasePercent` — **relative** tolerance as a percentage of the
     *   baseline index: the run fails when the increase exceeds
     *   `baseline.index × maxIncreasePercent / 100`.
     *
     * When both are set, exceeding either bound fails. A `regression` block
     * with neither knob tolerates zero increase.
     */
    public static function regressionPolicy(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'maxIncrease' => Primitives::finiteNumber()->min(0)->max(100)->optional(),
            'maxIncreasePercent' => Primitives::finiteNumber()->min(0)->optional(),
        ]));
    }

    /**
     * A required optional-provider analysis id (SPEC §16.3). `requireEvidence`
     * *demands* provider evidence: a required analysis that is unrequested,
     * unavailable, unsupported or incomplete fails the policy closed (exit
     * `2`, report still emitted) even when the native score is complete and
     * clean — while an absent optional provider with no requirement never
     * violates policy and never touches the score (§16.5).
     *
     * The values are **supported analysis ids** — the external provider ids
     * of the supported-provider capability table
     * ({@see \Trellis\Providers\Capabilities}). Two near-miss vocabularies are
     * rejected at parse time as actionable configuration errors: native
     * analyzer ids (`trellis.*`) and namespaced evidence ids
     * (`provider.<id>.<metric>`).
     */
    public static function requiredAnalysisId(): StringSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): StringSchema => Primitives::dottedId()
            ->superRefine(static function (string $id, RefinementContext $ctx): void {
                if (Provider::isNativeId($id)) {
                    $ctx->addIssue(
                        'policy requirements demand optional provider evidence — native analyzers always run and are governed by metric budgets, never by requireEvidence',
                    );
                }
                if (str_starts_with($id, Provider::EVIDENCE_NAMESPACE . '.')) {
                    $ctx->addIssue(
                        'policy requirements name an analysis id ("jscpd"), not a namespaced evidence id ("provider.jscpd.pairs") — budgets consume evidence ids',
                    );
                }
            }));
    }

    /**
     * One jscpd duplication-evidence request (§16.1, §16.2): the match mode the
     * analysis runs. Exactly one mode per request: a different mode is a
     * different analysis identity, never a silent reconfiguration of the same
     * evidence. Detection thresholds are not configurable here.
     */
    public static function jscpdProviderRequest(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'mode' => Z::enum(CloneEvidence::CLONE_MATCH_MODES),
        ]));
    }

    /**
     * A request for a provider whose adapter is gated (`sonarphp`, peer of
     * SonarJS §16.7): valid configuration — the id is known — carrying no
     * options, because no executable capability exists to configure. It
     * resolves to located `unsupported` evidence with the capability table's
     * recorded reason.
     *
     * deptrac and dead-code-detector already carry their declarative subsets
     * ({@see ArchitecturePolicy}, {@see ReachabilityPolicy}) while their
     * adapters are not delivered: such requests are valid configuration and
     * still resolve to located `unsupported` evidence in phase 1.
     */
    public static function undeliveredProviderRequest(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([]));
    }

    /**
     * Optional provider selection (§16.4): exactly the requestable provider
     * ids, each with its own request shape — an unknown id is an unrecognized
     * key, so the schema itself keeps the vocabulary honest (§16.3). The key
     * set is cross-checked against the supported-provider capability table by
     * the contract tests; keep both in sync when a provider ships.
     */
    public static function providerSelection(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'jscpd' => self::jscpdProviderRequest()->optional(),
            'deptrac' => ArchitecturePolicy::deptracProviderRequest()->optional(),
            'dead-code-detector' => ReachabilityPolicy::deadCodeDetectorProviderRequest()->optional(),
            'sonarphp' => self::undeliveredProviderRequest()->optional(),
        ]));
    }

    /**
     * Failure policy only — never mutates scoring weights (SPEC §6.5, §7).
     * `failOnNew` lists finding kinds whose appearance relative to a baseline
     * fails the run (§9). `budgets` may name native metric ids or a provider's
     * namespaced evidence ids (`provider.<id>.<metric>`, evaluated only over
     * that analysis's carried evidence); `requireEvidence` lists the optional
     * provider analyses whose evidence the policy demands (§16.3).
     */
    public static function policyConfig(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'maxIndex' => Primitives::finiteNumber()->min(0)->max(100)->optional(),
            'regression' => self::regressionPolicy()->optional(),
            'budgets' => Z::record(Primitives::dottedId(), self::metricBudget())->default([]),
            'failOnNew' => Z::array(Primitives::dottedId())->default([]),
            'requireEvidence' => Z::array(self::requiredAnalysisId())->default([]),
        ]));
    }

    /**
     * The whole audit configuration. `parse([])` yields the documented
     * defaults; `dump()` renders the empty maps (`classify`, `providers`,
     * `budgets`) as `{}`.
     */
    public static function auditConfig(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'source' => self::sourceConfig()->prefault([]),
            'providers' => self::providerSelection()->prefault([]),
            'policy' => self::policyConfig()->prefault([]),
        ]));
    }
}
