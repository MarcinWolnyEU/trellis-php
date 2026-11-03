<?php

declare(strict_types=1);

namespace Trellis\Contract;

use Trellis\Version as PackageVersion;

/**
 * Port of src/contract/version.ts — contract version constants (SPEC §3.5, §6).
 *
 * Three versions travel with every report:
 *
 * - **Analyzer version** — the trellis-php release that produced the
 *   measurements; aliased from the package `VERSION` so the two can never
 *   drift apart.
 * - **Scoring version** — the provisional-formula version (SPEC §7). Any
 *   recalibration bumps it together with its test expectations.
 * - **Schema version** — the report/configuration contract version (§6). One
 *   version covers the whole §6 contract family (metrics, findings,
 *   safeguards, coverage, report, configuration); any breaking contract
 *   change bumps it.
 *
 * Version-aware reading (SPEC §16.6): this trellis reads every version in
 * {@see self::SUPPORTED_SCHEMA_VERSIONS} and no others. Each version keeps its
 * own interpretation — a pre-provider report (1.0.0) never reads as carrying
 * provider provenance — and an unknown or newer-incompatible version fails
 * actionably instead of loading with guessed semantics.
 */
final class Version
{
    /** Analyzer version: the trellis-php release (package version). */
    public const ANALYZER_VERSION = PackageVersion::VERSION;

    /** Scoring version: the provisional formula (SPEC §7). */
    public const SCORING_VERSION = '0.2.0-provisional';

    /**
     * Schema version for the §6 report/configuration contract family.
     *
     * `1.2.0` requires scoped identity on native hotspots. `1.1.0` adds the
     * additive per-analysis evidence area (§6.6): per-analysis
     * provenance/status, overall evidence completeness independent of score
     * completeness, and score completeness computed only from the report's
     * declared scored inputs. Native metric values and the scoring formula are
     * unchanged.
     */
    public const SCHEMA_VERSION = '1.2.0';

    /** Evidence-carrying reports before scoped hotspot identity. */
    public const PRE_IDENTITY_SCHEMA_VERSION = '1.1.0';

    /**
     * The pre-provider schema version (`1.0.0`): reports from before the
     * evidence area. Still readable with its original interpretation —
     * completeness is the metric-state rollup, `score.partial` folds into it,
     * and the report is never relabeled as carrying provider provenance
     * (§16.6).
     */
    public const PRE_PROVIDER_SCHEMA_VERSION = '1.0.0';

    /** Every schema version this trellis reads, oldest first (§16.6). */
    public const SUPPORTED_SCHEMA_VERSIONS = [
        self::PRE_PROVIDER_SCHEMA_VERSION,
        self::PRE_IDENTITY_SCHEMA_VERSION,
        self::SCHEMA_VERSION,
    ];

    /** Whether `$version` names a schema version this trellis reads (§16.6). */
    public static function isSupportedSchemaVersion(string $version): bool
    {
        return in_array($version, self::SUPPORTED_SCHEMA_VERSIONS, true);
    }
}
