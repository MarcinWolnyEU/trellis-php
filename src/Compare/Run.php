<?php

declare(strict_types=1);

namespace Trellis\Compare;

use InvalidArgumentException;
use Trellis\Config\ConfigError;
use Trellis\Config\Load as ConfigLoad;

/**
 * Port of src/compare/run.ts — the artifact-comparison service (SPEC §9,
 * §12, trellis-9a88): the `trellis compare <a.json> <b.json>` composition the
 * CLI and SDK both fold. Load two saved report artifacts (operational errors
 * only, via {@see Load::loadReportArtifact()}), compare them purely
 * ({@see Compare::compareReports()}), and — when a configuration is
 * supplied — evaluate its declarative `policy` block with the first artifact
 * as the baseline ({@see Policy::assessPolicy()}).
 *
 * No audit runs here, and nothing is written: comparison is a pure function
 * of the two artifacts plus the optional configuration. One code path — the
 * SDK's `compare()` is a direct call to this service.
 *
 * `CompareRunOptions` = `{config?, configPath?}`: a preloaded audit
 * configuration (a plain array, raw or parsed — validated and defaulted like a
 * loaded `trellis.yaml`, `ConfigLoad::parseAuditConfig()`), or an explicit
 * `trellis.yaml` path (the `--config` flag) whose `policy` block gates the
 * comparison — pass at most one.
 *
 * `CompareRunResult` = `{baseline, current, comparison, policy}`: the first
 * artifact (the baseline side), the second (the current side and the
 * policy's subject), the pure comparison, and the §9 policy evaluation — or
 * `null` when no configuration was supplied (comparison alone gates nothing).
 */
final class Run
{
    /**
     * Compare two saved report artifacts (see the class docblock). Throws only
     * operational errors: an unreadable/invalid artifact
     * ({@see ReportArtifactError}) or an unloadable configuration file or
     * invalid `config` option ({@see ConfigError}).
     *
     * @param array{config?: array<string, mixed>, configPath?: string} $opts
     * @return array{baseline: array<string, mixed>, current: array<string, mixed>, comparison: array<string, mixed>, policy: array{failed: bool, results: list<array<string, mixed>>}|null}
     * @throws ReportArtifactError|ConfigError
     */
    public static function runComparison(string $baselinePath, string $currentPath, array $opts = []): array
    {
        if (isset($opts['config']) && isset($opts['configPath'])) {
            throw new InvalidArgumentException('pass at most one of config and configPath');
        }
        $config = isset($opts['config'])
            ? ConfigLoad::parseAuditConfig($opts['config'])
            : (isset($opts['configPath']) ? ConfigLoad::loadAuditConfigFile($opts['configPath']) : null);
        $baseline = Load::loadReportArtifact($baselinePath);
        $current = Load::loadReportArtifact($currentPath);
        // The §6.4 report does not carry the audit configuration, so when one is
        // supplied it stands for both sides — a difference would be undetectable
        // here and the operator asserts the artifacts were produced under it.
        $compare = $config === null ? [] : ['baselineConfig' => $config, 'currentConfig' => $config];
        $comparison = Compare::compareReports($baseline, $current, $compare);
        $policy = $config === null
            ? null
            : Policy::assessPolicy($current, $config['policy'], ['baseline' => $baseline, 'compare' => $compare]);

        return ['baseline' => $baseline, 'current' => $current, 'comparison' => $comparison, 'policy' => $policy];
    }
}
