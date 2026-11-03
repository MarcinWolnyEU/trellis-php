<?php

declare(strict_types=1);

namespace Trellis\Store;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOStatement;
use Trellis\Report\AuditJson;
use Trellis\Support\Json;
use Trellis\Support\Num;
use Trellis\Support\Path;

/**
 * Port of src/store/audit-store.ts — SQLite audit report storage and
 * compatible score history (SPEC §10).
 *
 * The typed surface over the append-only `audit_runs` history, built over an
 * already-open, already-migrated PDO handle by {@see self::auditStore()}
 * (composed into the central store by {@see Store::openStore()} — never use
 * it with an unmigrated handle).
 *
 * `StoredAuditRun` shape (a row read back, columns mapped to camelCase):
 * `{kind: "sloppiness", id, repoRoot, repoIdentity, schemaVersion,
 * analyzerVersion, scoringVersion, sloppinessIndex, partial, completeness,
 * reportJson, auditedAt}` — `sloppinessIndex` is the 0–100 index (lower is
 * better; an integral value reads back as `int`), `partial` a bool.
 *
 * `SloppinessTrendPoint` shape (same-scale indices only, SPEC §10):
 * `{auditedAt, index, partial, completeness}`.
 */
final class AuditStore
{
    /** The `audit_runs` columns, in a fixed order, for every SELECT that maps to a `StoredAuditRun`. */
    private const AUDIT_RUN_COLUMNS = 'id, repo_root, repo_identity, schema_version, analyzer_version, scoring_version, '
        . 'sloppiness_index, partial, completeness, report_json, audited_at';

    private readonly PDO $db;
    private PDOStatement $insertStmt;
    private PDOStatement $latestStmt;
    private PDOStatement $runsAllStmt;
    private PDOStatement $runsSinceStmt;
    private PDOStatement $runsDescStmt;
    private PDOStatement $reposStmt;

    private function __construct(PDO $db)
    {
        $this->db = $db;
        $columns = self::AUDIT_RUN_COLUMNS;
        $this->insertStmt = $db->prepare(
            'INSERT INTO audit_runs
             (repo_root, repo_identity, schema_version, analyzer_version, scoring_version,
              sloppiness_index, partial, completeness, report_json, audited_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $this->latestStmt = $db->prepare(
            "SELECT {$columns} FROM audit_runs WHERE repo_identity = ? ORDER BY audited_at DESC, id DESC LIMIT 1",
        );
        $this->runsAllStmt = $db->prepare(
            "SELECT {$columns} FROM audit_runs WHERE repo_identity = ? ORDER BY audited_at ASC, id ASC",
        );
        $this->runsSinceStmt = $db->prepare(
            "SELECT {$columns} FROM audit_runs WHERE repo_identity = ? AND audited_at >= ? ORDER BY audited_at ASC, id ASC",
        );
        $this->runsDescStmt = $db->prepare(
            "SELECT {$columns} FROM audit_runs WHERE repo_identity = ? ORDER BY audited_at DESC, id DESC",
        );
        $this->reposStmt = $db->prepare('SELECT DISTINCT repo_identity FROM audit_runs ORDER BY repo_identity ASC');
    }

    /**
     * Build the audit store over an already-open, already-migrated database.
     * Composed into the central store by {@see Store::openStore()} — never
     * call this with an unmigrated handle.
     */
    public static function auditStore(PDO $db): self
    {
        return new self($db);
    }

    /**
     * Map a raw `audit_runs` row to the camelCase `StoredAuditRun` surface.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function toStoredAuditRun(array $row): array
    {
        $index = $row['sloppiness_index'];

        return [
            'kind' => 'sloppiness',
            'id' => (int) $row['id'],
            'repoRoot' => (string) $row['repo_root'],
            'repoIdentity' => (string) $row['repo_identity'],
            'schemaVersion' => (string) $row['schema_version'],
            'analyzerVersion' => (string) $row['analyzer_version'],
            'scoringVersion' => (string) $row['scoring_version'],
            'sloppinessIndex' => Num::normalize(is_int($index) || is_float($index) ? $index : (float) $index),
            'partial' => (int) $row['partial'] !== 0,
            'completeness' => (string) $row['completeness'],
            'reportJson' => (string) $row['report_json'],
            'auditedAt' => (string) $row['audited_at'],
        ];
    }

    /**
     * Parse a `StoredAuditRun`'s `report_json` back into the §6.4 report it
     * was rendered from. The column is always canonical report JSON trellis
     * wrote itself, so this is an internal round-trip, not an external
     * boundary — no schema validation (see
     * {@see CompatibleRuns::decodedStoredReport()} for the defensive read).
     *
     * @param array<string, mixed> $run
     * @return array<string, mixed>
     */
    public static function storedAuditReport(array $run): array
    {
        /** @var array<string, mixed> */
        return Json::decode($run['reportJson']);
    }

    /** The canonical absolute form of a workspace root: resolved, symlinks followed when it exists. */
    private static function canonicalRoot(string $root): string
    {
        $absolute = Path::resolve($root);
        $real = realpath($absolute);

        return $real === false ? $absolute : Path::toPosix($real);
    }

    /**
     * Derive the collision-resistant repository identity for a workspace root
     * (SPEC §10): `<label>#<sha256(canonical root)[:12]>`, where the label is
     * the canonical root's directory basename. The hash is over the canonical
     * absolute path (POSIX separators on every OS), so unrelated directories
     * that share a basename never collide, while one checkout reached through
     * different spellings or symlinks keeps a single identity. Pure filesystem
     * function: no Git.
     *
     * trellis-php deviation (docs/parity/compare-store-history.md): upstream
     * labels the identity with the root manifest's `name`. That name is text of
     * the audited repository, so a pull request renaming the package started a
     * new history with no baseline; the identity is now a function of where
     * the operator ran the audit only. Migration 0003 relabels older rows.
     */
    public static function repoIdentity(string $root): string
    {
        $canonical = self::canonicalRoot($root);
        $hash = substr(hash('sha256', $canonical), 0, 12);

        return Path::basename($canonical) . "#{$hash}";
    }

    /**
     * Run a prepared SELECT to completion and map its rows.
     *
     * @param list<string> $params
     * @return list<array<string, mixed>>
     */
    private static function rows(PDOStatement $statement, array $params): array
    {
        $statement->execute($params);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $statement->closeCursor();

        return array_map(self::toStoredAuditRun(...), array_values($rows));
    }

    /** The current instant as `Date.prototype.toISOString()` prints it. */
    private static function nowIso(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * Persist a §6.4 report: one `audit_runs` row. The report is re-validated
     * and serialized via {@see AuditJson::renderAuditJson()}, so two
     * audits with an equal measurement payload and pinned `auditedAt` persist
     * identical JSON. Returns the new run id.
     *
     * @param array<string, mixed> $report
     */
    public function insertAuditRun(array $report): int
    {
        $json = AuditJson::renderAuditJson($report);
        $index = $report['score']['index'];
        $statement = $this->insertStmt;
        $statement->bindValue(1, $report['repo']['root']);
        $statement->bindValue(2, self::repoIdentity($report['repo']['root']));
        $statement->bindValue(3, $report['schemaVersion']);
        $statement->bindValue(4, $report['analyzerVersion']);
        $statement->bindValue(5, $report['scoringVersion']);
        // Bound as JS number text (exact shortest round-trip) into the REAL column.
        $statement->bindValue(6, Num::jsString($index));
        $statement->bindValue(7, $report['score']['partial'] ? 1 : 0, PDO::PARAM_INT);
        $statement->bindValue(8, $report['completeness']);
        $statement->bindValue(9, $json);
        $statement->bindValue(10, $report['run']['auditedAt'] ?? self::nowIso());
        $statement->execute();
        $statement->closeCursor();

        return (int) $this->db->lastInsertId();
    }

    /**
     * The most recent audit run for `$identity` (ties broken by insertion
     * order), or `null`.
     *
     * @return array<string, mixed>|null
     */
    public function latestAuditRun(string $identity): ?array
    {
        return self::rows($this->latestStmt, [$identity])[0] ?? null;
    }

    /**
     * All audit runs for `$identity` (optionally since `$since`), oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function auditRuns(string $identity, ?string $since = null): array
    {
        return $since === null
            ? self::rows($this->runsAllStmt, [$identity])
            : self::rows($this->runsSinceStmt, [$identity, $since]);
    }

    /**
     * The scored-basis-compatible run series for `$identity`: every stored run
     * whose scored basis is comparable with `$reference` (step-6 verdicts,
     * reused — see {@see CompatibleRuns}), oldest first. Advisory-only
     * provider changes never exclude a run; a changed scored measurement or
     * scoring basis does. Incompatible runs are excluded, never silently
     * trended.
     *
     * @param array<string, mixed> $reference
     * @return list<array<string, mixed>>
     */
    public function compatibleAuditRuns(string $identity, array $reference, ?string $since = null): array
    {
        return array_values(array_filter(
            $this->auditRuns($identity, $since),
            static fn(array $run): bool => CompatibleRuns::scoredBasisCompatible($run, $reference),
        ));
    }

    /**
     * The most recent scored-basis-compatible run for `$identity` — the
     * prior-run selection for baseline comparison (SPEC §9). Walks back from
     * the newest row instead of accepting it blindly: the latest run may be
     * an incompatible basis (or a foreign row), and the latest *compatible*
     * run is the baseline. Consumers read it before inserting the new run.
     *
     * @param array<string, mixed> $reference
     * @return array<string, mixed>|null
     */
    public function latestCompatibleRun(string $identity, array $reference): ?array
    {
        // Walk back from the newest row: the first stored run whose scored
        // basis is comparable with the reference is the baseline candidate —
        // never the latest row blindly (AC: find the latest compatible).
        foreach (self::rows($this->runsDescStmt, [$identity]) as $run) {
            if (CompatibleRuns::scoredBasisCompatible($run, $reference)) {
                return $run;
            }
        }

        return null;
    }

    /**
     * The compatible sloppiness-index series for `$identity`, oldest first.
     *
     * @param array<string, mixed> $reference
     * @return list<array{auditedAt: string, index: int|float, partial: bool, completeness: string}>
     */
    public function sloppinessTrend(string $identity, array $reference, ?string $since = null): array
    {
        return array_map(
            static fn(array $run): array => [
                'auditedAt' => $run['auditedAt'],
                'index' => $run['sloppinessIndex'],
                'partial' => $run['partial'],
                'completeness' => $run['completeness'],
            ],
            $this->compatibleAuditRuns($identity, $reference, $since),
        );
    }

    /**
     * Distinct repository identities with at least one recorded audit run,
     * sorted ascending.
     *
     * @return list<string>
     */
    public function auditRepos(): array
    {
        $this->reposStmt->execute();
        $identities = $this->reposStmt->fetchAll(PDO::FETCH_COLUMN);
        $this->reposStmt->closeCursor();

        return array_map('strval', array_values($identities));
    }
}
