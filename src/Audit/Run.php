<?php

declare(strict_types=1);

namespace Trellis\Audit;

use DateTimeInterface;
use Trellis\Compare\Load as ArtifactLoad;
use Trellis\Compare\Policy;
use Trellis\Config\Load as ConfigLoad;
use Trellis\Store\AuditStore;
use Trellis\Store\Store;

/**
 * Port of src/audit/run.ts — the core audit service (SPEC §12, §13.1,
 * trellis-9a88): configuration, measurement, baseline, policy and opt-in
 * history — the one code path the CLI and SDK both fold.
 *
 *   configuration (`config`, else `configPath`, else the root's `trellis.yaml`)
 *   → the deterministic core ({@see Audit::auditWorkspace()})
 *   → baseline resolution (`baselinePath`, else the latest compatible stored
 *     run when `history` is on)
 *   → declarative policy assessment ({@see Policy::assessPolicy()})
 *   → opt-in persistence.
 *
 * The default run is stateless: no database is opened and no file is written
 * (SPEC §8, §10). The measurement pass itself stays pure — persistence and
 * policy evaluation happen here, outside it (SPEC §4).
 *
 * Options (`WorkspaceAuditOptions`, mirrors the CLI flags):
 *
 * - `config?` — a preloaded audit configuration (§6.5): a plain array, raw or
 *   already parsed — it is validated and defaulted like a loaded `trellis.yaml`
 *   (`ConfigLoad::parseAuditConfig()`, idempotent for a parsed one), and an
 *   invalid one is a `ConfigError`; pass at most one of `config` / `configPath`;
 * - `configPath?` — explicit `trellis.yaml` path (`--config`);
 * - `baselinePath?` — a saved baseline report artifact (§9); absent → the
 *   opt-in history supplies the baseline;
 * - `history?` — opt-in persistence (§10): record the run and resolve a stored
 *   baseline; default `false`;
 * - `db?` — SQLite history path (meaningful only with `history`); defaults to
 *   `$TRELLIS_DB` or `~/.trellis-php/trellis.db`;
 * - `duplicationBudget?` — `{maxTokens, maxMatchWork}` (§5.3), a resource
 *   knob, never a scoring input;
 * - `onProgress?` — `callable(array $event): void`, the bounded progress sink;
 * - `now?` — `DateTimeInterface` for `run.auditedAt` (determinism hook).
 *
 * Result (`WorkspaceAuditResult`): `{report, policy, baseline?, historyRunId?}`
 * — the §6.4 report, the independent §9 policy assessment
 * (`{failed, results}`), the baseline the policy compared against when one was
 * resolved, and the `audit_runs` row id exactly when the run was persisted.
 *
 * Operational errors (exit `1` class): {@see AuditRunError} (bad options),
 * `ConfigError` (unreadable/invalid configuration, file or `config` option),
 * `ReportArtifactError` (unloadable baseline), `StoreError`/`PDOException`
 * (history). A failed policy is a result, never an exception.
 */
final class Run
{
    /**
     * Run one audit end to end (see the class docblock for the contract).
     *
     * @param array{config?: array<string, mixed>, configPath?: string, baselinePath?: string, history?: bool, db?: string, duplicationBudget?: array{maxTokens: int, maxMatchWork: int}, onProgress?: callable(array<string, mixed>): void, now?: DateTimeInterface} $opts
     * @return array{report: array<string, mixed>, policy: array{failed: bool, results: list<array<string, mixed>>}, baseline?: array<string, mixed>, historyRunId?: int}
     */
    public static function runWorkspaceAudit(string $root, array $opts = []): array
    {
        $history = self::historyEnabled($opts);
        $config = self::resolveConfig($root, $opts);
        // Load an explicit baseline up front: a broken artifact is an
        // operational error (ReportArtifactError) and must not cost the
        // measurement pass.
        $explicitBaseline = isset($opts['baselinePath'])
            ? ArtifactLoad::loadReportArtifact($opts['baselinePath'])
            : null;
        $report = Audit::auditWorkspace($root, self::coreOptions($config, $opts));
        $recorded = $history ? self::recordRun($report, $opts['db'] ?? null) : [];
        $baseline = $explicitBaseline ?? ($recorded['baseline'] ?? null);
        $policy = Policy::assessPolicy($report, $config['policy'], self::policyOptions($config, $baseline));

        $result = ['report' => $report, 'policy' => $policy];
        if ($baseline !== null) {
            $result['baseline'] = $baseline;
        }
        if (isset($recorded['historyRunId'])) {
            $result['historyRunId'] = $recorded['historyRunId'];
        }

        return $result;
    }

    /**
     * Whether the run is persisted (`history: true`); a `db` without history
     * is a usage error, since audits are stateless by default.
     *
     * @param array<string, mixed> $opts
     */
    private static function historyEnabled(array $opts): bool
    {
        $history = ($opts['history'] ?? false) === true;
        if (isset($opts['db']) && !$history) {
            throw new AuditRunError(
                'db is meaningful only with history: audits are stateless by default (SPEC §10) — '
                    . 'pass --history (CLI) or history: true (SDK) to record the run',
            );
        }

        return $history;
    }

    /**
     * The deterministic core's options: the resolved configuration plus the
     * pass-through knobs the caller set.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $opts
     * @return array<string, mixed>
     */
    private static function coreOptions(array $config, array $opts): array
    {
        $coreOptions = ['config' => $config];
        foreach (['duplicationBudget', 'onProgress', 'now'] as $key) {
            if (isset($opts[$key])) {
                $coreOptions[$key] = $opts[$key];
            }
        }

        return $coreOptions;
    }

    /**
     * Policy options: the current configuration, preceded by the baseline
     * when one was resolved.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed>|null $baseline
     * @return array<string, mixed>
     */
    private static function policyOptions(array $config, ?array $baseline): array
    {
        $policyOptions = ['compare' => ['currentConfig' => $config]];

        return $baseline === null ? $policyOptions : ['baseline' => $baseline, ...$policyOptions];
    }

    /**
     * Resolve the audit configuration from the options (at most one explicit
     * source).
     *
     * @param array<string, mixed> $opts
     * @return array<string, mixed>
     */
    private static function resolveConfig(string $root, array $opts): array
    {
        if (isset($opts['config']) && isset($opts['configPath'])) {
            throw new AuditRunError('pass at most one of config and configPath');
        }
        if (isset($opts['config'])) {
            // A PHP caller naturally passes a plain array: validate and default
            // it exactly like a loaded trellis.yaml.
            return ConfigLoad::parseAuditConfig($opts['config']);
        }
        if (isset($opts['configPath'])) {
            return ConfigLoad::loadAuditConfigFile($opts['configPath']);
        }

        return ConfigLoad::loadAuditConfig($root);
    }

    /**
     * Persist the run and resolve the stored baseline (SPEC §10): the latest
     * prior run for this repository identity whose scored basis is compatible
     * with the new report (advisory-only provider changes never fragment the
     * baseline, a changed scored measurement or scoring basis does), read
     * **before** the new run is inserted so a first run has no baseline.
     *
     * @param array<string, mixed> $report
     * @return array{baseline?: array<string, mixed>, historyRunId: int}
     */
    private static function recordRun(array $report, ?string $db): array
    {
        $store = Store::openStore($db);
        try {
            $identity = AuditStore::repoIdentity($report['repo']['root']);
            $prior = $store->latestCompatibleRun($identity, $report);
            $historyRunId = $store->insertAuditRun($report);
            $recorded = [];
            if ($prior !== null) {
                $recorded['baseline'] = AuditStore::storedAuditReport($prior);
            }
            $recorded['historyRunId'] = $historyRunId;

            return $recorded;
        } finally {
            $store->close();
        }
    }
}
