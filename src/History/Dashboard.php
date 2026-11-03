<?php

declare(strict_types=1);

namespace Trellis\History;

use Trellis\Store\CompatibleRuns;
use Trellis\Store\Store;

/**
 * Port of src/history/dashboard.ts — the audit history dashboard with
 * scored-basis-compatible index series (SPEC §10, §11).
 *
 * Shapes (plain arrays, upstream key order):
 *
 * - `AuditSnapshotEntry` — one repo's headline state (its most recent audit
 *   run): `{repo, index, partial, completeness, scoringVersion, auditedAt,
 *   runs, indexDelta}` — `repo` the repository identity (`<label>#<hash>`),
 *   `index` the 0–100 sloppiness index (lower is better), `runs` the total
 *   audit runs recorded within the `since` window, `indexDelta` the index
 *   move vs the previous compatible run (positive = worse) or `null` on a
 *   first run;
 * - `AuditRunPoint` — `{auditedAt, index, partial, completeness,
 *   scoringVersion}`;
 * - `AuditRepoHistory` — `{repo, runs}` (the compatible series, oldest first);
 * - `HistoryReport` — the `trellis report` document: `{scope: {repo, since},
 *   audits: {snapshot, repos}}` — the query scope echoed back (`null` =
 *   all repos / all time), the latest run per repo sorted by identity, and
 *   the per-repo compatible series for every repo with a run in the window.
 *
 * `HistoryOptions` = `{repo?, since?}`: limit to one repo identity, and only
 * runs audited at or after an ISO-8601 instant (SPEC §12 flags).
 */
final class Dashboard
{
    /**
     * Project a `StoredAuditRun` onto an `AuditRunPoint` for the series.
     *
     * @param array<string, mixed> $run
     * @return array<string, mixed>
     */
    private static function toRunPoint(array $run): array
    {
        return [
            'auditedAt' => $run['auditedAt'],
            'index' => $run['sloppinessIndex'],
            'partial' => $run['partial'],
            'completeness' => $run['completeness'],
            'scoringVersion' => $run['scoringVersion'],
        ];
    }

    /**
     * Build one repo's snapshot row: the latest run's headline plus the index
     * move against the previous scored-basis-compatible run (`null` on a first
     * run — and on a series restart: a changed scored basis never trends
     * across the change).
     *
     * @param array<string, mixed> $latest
     * @param array<string, mixed>|null $anchor
     * @return array<string, mixed>
     */
    private static function snapshotEntry(Store $store, array $latest, ?array $anchor, int $runCount): array
    {
        $compatible = $anchor === null ? [] : $store->compatibleAuditRuns($latest['repoIdentity'], $anchor);
        $previous = count($compatible) >= 2 ? $compatible[count($compatible) - 2] : null;

        return [
            'repo' => $latest['repoIdentity'],
            'index' => $latest['sloppinessIndex'],
            'partial' => $latest['partial'],
            'completeness' => $latest['completeness'],
            'scoringVersion' => $latest['scoringVersion'],
            'auditedAt' => $latest['auditedAt'],
            'runs' => $runCount,
            'indexDelta' => $previous === null ? null : $latest['sloppinessIndex'] - $previous['sloppinessIndex'],
        ];
    }

    /**
     * Assemble one repo's compatible series, or `null` when it has no run in
     * the window.
     *
     * @param array<string, mixed> $latest
     * @param array<string, mixed>|null $anchor
     * @return array{repo: string, runs: list<array<string, mixed>>}|null
     */
    private static function repoHistory(Store $store, array $latest, ?array $anchor, ?string $since): ?array
    {
        if ($anchor === null) {
            return null;
        }
        $runs = $store->compatibleAuditRuns($latest['repoIdentity'], $anchor, $since);
        if ($runs === []) {
            return null;
        }

        return ['repo' => $latest['repoIdentity'], 'runs' => array_map(self::toRunPoint(...), $runs)];
    }

    /**
     * Build the `trellis report` dashboard from the central history. The
     * sloppiness snapshot reflects each repo's most recent audit run overall
     * (where things stand now), while the per-repo series anchor on that
     * latest run's decoded provenance and honor the `since` window and the
     * scored-basis compatibility rules. A latest row that does not decode (a
     * foreign writer) still headlines the snapshot but has no comparable
     * series and no index delta — unknown provenance never implies
     * compatibility. A `repo` filter narrows both sections to a single repo;
     * a repo with no run in the window is dropped from the series but still
     * shown in the snapshot if it has any latest run.
     *
     * @param array{repo?: string, since?: string} $opts
     * @return array{scope: array{repo: string|null, since: string|null}, audits: array{snapshot: list<array<string, mixed>>, repos: list<array<string, mixed>>}}
     */
    public static function buildHistory(Store $store, array $opts = []): array
    {
        $repo = $opts['repo'] ?? null;
        $since = $opts['since'] ?? null;
        $auditRepos = $repo !== null && $repo !== '' ? [$repo] : $store->auditRepos();
        $snapshot = [];
        $repos = [];
        foreach ($auditRepos as $identity) {
            $latest = $store->latestAuditRun($identity);
            if ($latest === null) {
                continue;
            }
            $anchor = CompatibleRuns::decodedStoredReport($latest);
            $snapshot[] = self::snapshotEntry($store, $latest, $anchor, count($store->auditRuns($identity, $since)));
            $detail = self::repoHistory($store, $latest, $anchor, $since);
            if ($detail !== null) {
                $repos[] = $detail;
            }
        }

        return [
            'scope' => ['repo' => $repo, 'since' => $since],
            'audits' => ['snapshot' => $snapshot, 'repos' => $repos],
        ];
    }
}
