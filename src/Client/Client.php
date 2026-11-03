<?php

declare(strict_types=1);

namespace Trellis\Client;

use DateTimeInterface;
use Trellis\Audit\AuditRunError;
use Trellis\Audit\Run as AuditRun;
use Trellis\Compare\Policy;
use Trellis\Compare\Run as CompareRun;
use Trellis\Fleet\Assess;
use Trellis\Fleet\Run as FleetRun;
use Trellis\Fleet\Targets;
use Trellis\Guides\GuideError;
use Trellis\Guides\Guides;
use Trellis\History\Run as HistoryRun;
use Trellis\Standards\Brand;
use Trellis\Standards\Drift;

/**
 * Port of src/client/index.ts — the typed SDK over the same deterministic
 * core services the CLI folds (SPEC §12, §13.1). Every method is a direct
 * call to one core service, so a programmatic call and the matching
 * `trellis` command of the same inputs produce deep-equal results — the "one
 * code path" proof (the parity tests cover measurement AND policy).
 *
 * Types mirror the core (upstream `// Mirrors src/<x>`); request and response
 * shapes are the core's plain arrays, documented as PHPStan aliases below:
 *
 * - `AuditRequest` mirrors src/audit `WorkspaceAuditOptions`
 *   ({@see AuditRun::runWorkspaceAudit()}), `WorkspaceAuditResult` its result;
 * - `CompareRequest` mirrors src/compare `CompareRunOptions`
 *   ({@see CompareRun::runComparison()}), `CompareRunResult` its result;
 * - `FleetRequest` mirrors src/fleet `FleetRunOptions`
 *   ({@see FleetRun::runFleetTargets()}), `FleetReport` its result;
 * - `ReportQuery` mirrors src/history `ReportRunOptions`
 *   ({@see HistoryRun::buildReport()}), `HistoryReport` its result;
 * - `DriftRequest` mirrors src/standards `DriftOptions`
 *   ({@see Drift::driftRepo()}), `DriftReport` its result; `BrandReport`
 *   mirrors {@see Brand::checkBrand()};
 * - `Guide` mirrors src/guides ({@see Guides::getGuide()}).
 *
 * Re-exports: upstream re-exports `AuditRunError`, `GuideError`,
 * `GUIDE_NAMES`, `assessPolicy` and `assessFleet` so a script applies the
 * CLI's exit-code rule without reaching past the SDK. PHP has no
 * re-exports: the errors are the core classes themselves
 * ({@see AuditRunError}, {@see GuideError}, plus the operational classes
 * listed by `Trellis\Cli\ExitCodes::OPERATIONAL_ERRORS`), {@see self::GUIDE_NAMES}
 * aliases the core constant, and {@see self::assessPolicy()} /
 * {@see self::assessFleet()} delegate to the core rules.
 *
 * **Optional provider evidence (SPEC §16.4).** Request optional providers
 * through the `providers` block of a `config` array (or of the `configPath`
 * file) — the same declarative block the CLI's `--provider` flag translates
 * into. The evidence is advisory, namespaced and unscored, so a provider
 * request never changes the index. In trellis-php phase 1 every requested
 * provider (`jscpd`, `deptrac`, `dead-code-detector`, `sonarphp`) is
 * reported as located `unsupported` evidence.
 *
 * Unlike the CLI, the SDK leaves process state alone (memory limit, cycle
 * collector): that is the caller's to tune.
 *
 * @phpstan-type AuditRequest array{config?: array<string, mixed>, configPath?: string, baselinePath?: string, history?: bool, db?: string, duplicationBudget?: array{maxTokens: int, maxMatchWork: int}, onProgress?: callable(array<string, mixed>): void, now?: DateTimeInterface}
 * @phpstan-type PolicyAssessment array{failed: bool, results: list<array<string, mixed>>}
 * @phpstan-type WorkspaceAuditResult array{report: array<string, mixed>, policy: PolicyAssessment, baseline?: array<string, mixed>, historyRunId?: int}
 * @phpstan-type CompareRequest array{config?: array<string, mixed>, configPath?: string}
 * @phpstan-type CompareRunResult array{baseline: array<string, mixed>, current: array<string, mixed>, comparison: array<string, mixed>, policy: PolicyAssessment|null}
 * @phpstan-type FleetRequest array{history?: bool, db?: string, now?: DateTimeInterface}
 * @phpstan-type FleetReport array{auditedAt: string, entries: list<array<string, mixed>>, summary: array{ok: int, error: int, policyFailed: int}}
 * @phpstan-type FleetAssessment array{failed: bool, reasons: list<string>}
 * @phpstan-type ReportQuery array{db?: string, repo?: string, since?: string}
 * @phpstan-type DriftRequest array{canonicalVersion?: string, allowedDeltas?: list<array{file: string, paths?: list<string>, reason: string}>, repoId?: string}
 * @phpstan-type Guide array{name: string, content: string}
 */
final class Client
{
    /** The bundled guide names (mirrors src/guides `GUIDE_NAMES`). */
    public const GUIDE_NAMES = Guides::GUIDE_NAMES;

    /**
     * Read bundled task instructions. Identical to `trellis guide <name>`; no
     * workspace I/O.
     *
     * @return Guide
     * @throws GuideError for an unknown name (the message lists the supported names)
     */
    public static function guide(string $name): array
    {
        return Guides::getGuide($name);
    }

    /**
     * Audit one workspace and return its §6.4 report plus the policy
     * assessment. Stateless by default — pass `history: true` to record the
     * run and resolve a stored baseline, or `baselinePath` for an explicit
     * artifact. Identical to `trellis audit`.
     *
     * @param AuditRequest $opts
     * @return WorkspaceAuditResult
     */
    public static function audit(string $repoPath, array $opts = []): array
    {
        return AuditRun::runWorkspaceAudit($repoPath, $opts);
    }

    /**
     * Compare two saved report artifacts without running an audit (SPEC §9)
     * — the pure comparison plus the policy assessment when a configuration
     * is supplied. Identical to `trellis compare`.
     *
     * @param CompareRequest $opts
     * @return CompareRunResult
     */
    public static function compare(string $baselinePath, string $currentPath, array $opts = []): array
    {
        return CompareRun::runComparison($baselinePath, $currentPath, $opts);
    }

    /**
     * Check one repo against the static parts of the CLI brand standard
     * (docs/brand-standard.md) — findings only, never scored. Identical to
     * `trellis brand`.
     *
     * @return array{repo: string, rules: list<string>, findings: list<array{rule: string, detail: string}>}
     */
    public static function brand(string $repoPath): array
    {
        return Brand::checkBrand($repoPath);
    }

    /**
     * Compare one repo against the bundled canonical set and return its drift
     * report (SPEC §11 — a separate capability that never enters the
     * sloppiness index). Identical to `trellis drift`.
     *
     * @param DriftRequest $opts
     * @return array<string, mixed>
     */
    public static function drift(string $repoPath, array $opts = []): array
    {
        return Drift::driftRepo($repoPath, $opts);
    }

    /**
     * Audit every target in a `targets.yaml` through the deterministic core
     * and return the aggregate fleet report — each entry preserves the
     * target's full §6.4 report and its declarative §9 policy assessment;
     * canonical drift rides along as a separate, non-scoring capability
     * (SPEC §11). Stateless by default. Identical to `trellis fleet`.
     *
     * @param FleetRequest $opts
     * @return FleetReport
     */
    public static function fleet(string $targetsPath = Targets::TARGETS_FILE, array $opts = []): array
    {
        return FleetRun::runFleetTargets($targetsPath, $opts);
    }

    /**
     * Project the run-history dashboard from the central store: the
     * sloppiness snapshot and per-repo compatible index series (SPEC §10).
     * Identical to `trellis report`.
     *
     * @param ReportQuery $query
     * @return array<string, mixed>
     */
    public static function report(array $query = []): array
    {
        return HistoryRun::buildReport($query);
    }

    /**
     * The declarative §9 policy rule the CLI's exit code applies (mirrors
     * src/compare `assessPolicy`).
     *
     * @param array<string, mixed> $report
     * @param array<string, mixed> $policy
     * @param array<string, mixed> $options
     * @return PolicyAssessment
     */
    public static function assessPolicy(array $report, array $policy, array $options = []): array
    {
        return Policy::assessPolicy($report, $policy, $options);
    }

    /**
     * The fleet exit rollup the CLI applies (mirrors src/fleet `assessFleet`):
     * failed iff a target errored or tripped its declarative policy.
     *
     * @param FleetReport $report
     * @return FleetAssessment
     */
    public static function assessFleet(array $report): array
    {
        return Assess::assessFleet($report);
    }
}
