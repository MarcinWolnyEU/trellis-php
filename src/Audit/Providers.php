<?php

declare(strict_types=1);

namespace Trellis\Audit;

use LogicException;
use stdClass;
use Trellis\Analysis\Provenance;
use Trellis\Discovery\SourceInventory;
use Trellis\Providers\Capabilities;

/**
 * Port of src/audit/providers.ts — declarative provider selection → the
 * audit's execution plan and evidence (SPEC §16.3–16.5, plan `pl-43c5` step 15
 * — trellis-15e3), at the **phase-1 seam** (conventions §6.7).
 *
 * The `providers` block of the audit configuration (§6.5,
 * {@see \Trellis\Contract\Config::providerSelection()}) is pure data:
 * {@see self::providerExecutionPlan()} translates it into a **deterministic
 * execution plan** — one entry per explicitly requested provider, sorted by
 * provider id — and {@see self::runProviderAnalyses()} executes that plan into
 * the contract's analysis results, which assembly folds into the report's
 * additive evidence area (§6.6) as **advisory, namespaced, unscored**
 * evidence.
 *
 * Invariants (§16.4, §16.5):
 *
 * - **Default selects nothing.** An absent `providers` block (or an empty one)
 *   yields an empty plan: no source is staged, no process is launched, no
 *   scratch is created, and the report is byte-identical to the native-only
 *   pipeline.
 * - **Phase 1 delivers no adapter.** Upstream runs its delivered jscpd,
 *   dependency-cruiser and knip adapters here. trellis-php phase 1 delivers
 *   none: every requested PHP provider (`jscpd`, `deptrac`,
 *   `dead-code-detector`, and the gated `sonarphp`) resolves to located
 *   `unsupported` evidence ({@see self::undeliveredProviderEvidence()}) with
 *   the capability table's recorded reason — a request is valid configuration
 *   even when the capability cannot execute, and the recorded reason — never a
 *   fabricated clean result — is the surface (§16.2). Nothing is staged, no
 *   process is launched, no scratch is created, even for a requested
 *   provider.
 * - **Provider evidence never scores and never displaces native results**
 *   (§16.5): every result here is `kind: 'external'`; assembly keeps it out of
 *   the report's metrics map and findings list.
 *
 * Plan entry shapes (`ProviderAnalysisPlanEntry`, upstream's union with PHP
 * ids): `{providerId: 'dead-code-detector', request}`,
 * `{providerId: 'deptrac', request}`, `{providerId: 'jscpd', mode}`,
 * `{providerId: 'sonarphp'}`.
 */
final class Providers
{
    /**
     * Translate the declarative `providers` block into the deterministic
     * execution plan: one entry per requested provider, sorted by provider id.
     * The configuration schema (§6.5) has already rejected unknown ids and
     * malformed request data, so the plan is a pure projection — no
     * validation, no I/O, no execution.
     *
     * @param array<string, mixed> $config a parsed audit configuration
     * @return list<array<string, mixed>>
     */
    public static function providerExecutionPlan(array $config): array
    {
        $providers = $config['providers'] ?? [];
        if ($providers instanceof stdClass) {
            $providers = get_object_vars($providers);
        }
        $entries = [];
        if (isset($providers['jscpd'])) {
            $entries[] = ['providerId' => 'jscpd', 'mode' => $providers['jscpd']['mode']];
        }
        if (isset($providers['deptrac'])) {
            $entries[] = ['providerId' => 'deptrac', 'request' => $providers['deptrac']];
        }
        if (isset($providers['dead-code-detector'])) {
            $entries[] = ['providerId' => 'dead-code-detector', 'request' => $providers['dead-code-detector']];
        }
        if (isset($providers['sonarphp'])) {
            $entries[] = ['providerId' => 'sonarphp'];
        }
        usort($entries, static fn(array $a, array $b): int => strcmp($a['providerId'], $b['providerId']) <=> 0);

        return $entries;
    }

    /**
     * The staged selection for an external provider analysis: the audit's
     * measured production/test files with their classification and package
     * boundaries preserved — the same measured sets the native duplication
     * analyzer selects ({@see Provenance::MEASURED_SOURCE_SETS}), so provider
     * evidence rides alongside the native result over the same scope. (Kept
     * for the adapters a later phase delivers; phase 1 stages nothing.)
     *
     * @return list<array{path: string, sourceSet: string, packagePath: string}>
     */
    public static function measuredSelection(SourceInventory $source): array
    {
        $measured = array_flip(Provenance::MEASURED_SOURCE_SETS);
        $selection = [];
        foreach ($source->files as $file) {
            if (isset($measured[$file['sourceSet']])) {
                $selection[] = [
                    'path' => $file['path'],
                    'sourceSet' => $file['sourceSet'],
                    'packagePath' => $file['packagePath'],
                ];
            }
        }

        return $selection;
    }

    /**
     * The located `unsupported` evidence for a requested provider whose
     * adapter is not delivered (phase 1: every PHP provider) or is gated by a
     * recorded decision (§16.7, `sonarphp`): the capability table's recorded
     * reason, never a fabricated clean result. The `0.0.0` versions record
     * that no pinned artifact and no adapter exist while the entry stands;
     * `mode` records that the request names the capability set, not a
     * delivered analysis mode. Throws when the id has no capability record —
     * the config schema and the supported-provider table have drifted.
     *
     * @return array{provider: array<string, mixed>, state: string, reason: string}
     */
    public static function undeliveredProviderEvidence(string $providerId): array
    {
        $status = Capabilities::providerCapabilityStatus($providerId);
        if ($status === null) {
            throw new LogicException(
                "provider \"{$providerId}\" has no capability record — the config schema and the supported-provider table have drifted",
            );
        }
        $decision = $status['decision'] ?? null;
        $note = $decision === null
            ? ''
            : " (deferred by {$decision['record']}, issue {$decision['issue']}; prerequisite {$decision['prerequisite']})";

        return [
            'provider' => [
                'kind' => 'external',
                'id' => $providerId,
                'toolVersion' => '0.0.0',
                'adapterVersion' => '0.0.0',
                'mode' => 'capability-request',
                'options' => [],
            ],
            'state' => 'unsupported',
            'reason' => $status['reason'] . $note,
        ];
    }

    /**
     * Execute the configuration's provider plan over the audited workspace and
     * return the contract results (see the class docblock). Ordered by
     * provider id; a default (empty) plan returns `[]` without touching the
     * filesystem. In phase 1 every entry resolves to located `unsupported`
     * evidence without staging or launching anything; only a drifted
     * capability table throws (an operational error: the configuration
     * vocabulary and the capability metadata disagree), including a provider
     * the table records as `delivered` while no adapter is wired here.
     *
     * `$root` and `$source` are the inputs a delivered adapter stages from;
     * phase 1 reads neither.
     *
     * @param array<string, mixed> $config a parsed audit configuration
     * @return list<array<string, mixed>>
     */
    public static function runProviderAnalyses(string $root, SourceInventory $source, array $config): array
    {
        $plan = self::providerExecutionPlan($config);
        if ($plan === []) {
            return [];
        }
        $results = [];
        foreach ($plan as $entry) {
            $results[] = self::runPlannedEntry($entry);
        }

        return $results;
    }

    /**
     * Execute one planned entry (phase 1: the located unsupported evidence).
     *
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private static function runPlannedEntry(array $entry): array
    {
        $providerId = (string) $entry['providerId'];
        $status = Capabilities::providerCapabilityStatus($providerId);
        if ($status !== null && $status['status'] === 'delivered') {
            throw new LogicException(
                "provider \"{$providerId}\" is recorded as delivered, but trellis-php wires no adapter for it — "
                    . 'the capability table and the audit execution plan have drifted',
            );
        }

        return self::undeliveredProviderEvidence($providerId);
    }
}
