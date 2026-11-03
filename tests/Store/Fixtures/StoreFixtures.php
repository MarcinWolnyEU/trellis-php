<?php

declare(strict_types=1);

namespace Trellis\Tests\Store\Fixtures;

use PDO;
use Trellis\Contract\Version;
use Trellis\Tests\Contract\Fixtures\ReportFixtures;

/**
 * The local helpers upstream's store and history tests declare
 * (`makeAuditReport`, the raw foreign-row inserts), shared once.
 */
final class StoreFixtures
{
    /**
     * audit-store.test.ts / dashboard.test.ts `makeAuditReport()`: a minimal
     * but §6.4-valid audit report; run metadata is pinned for determinism.
     * Upstream quirk kept: passing an `identity` override drops `repo.identity`
     * (the label then falls back to the root's basename).
     *
     * @param array{root?: string, identity?: string, analyzerVersion?: string, scoringVersion?: string, index?: int|float, auditedAt?: string, evidence?: array<string, mixed>} $overrides
     * @return array<string, mixed>
     */
    public static function makeAuditReport(array $overrides = []): array
    {
        $repo = ['root' => $overrides['root'] ?? '/tmp/fixture'];
        if (!array_key_exists('identity', $overrides)) {
            $repo['identity'] = 'fixture';
        }

        return [
            'schemaVersion' => Version::SCHEMA_VERSION,
            'analyzerVersion' => $overrides['analyzerVersion'] ?? Version::ANALYZER_VERSION,
            'scoringVersion' => $overrides['scoringVersion'] ?? Version::SCORING_VERSION,
            'repo' => $repo,
            'sourceCoverage' => ['production' => ['files' => 1, 'sloc' => 10], 'test' => ['files' => 0]],
            'completeness' => 'complete',
            'evidence' => $overrides['evidence'] ?? ReportFixtures::fixtureEvidenceArea(['complexity.average-cc']),
            'metrics' => [
                'complexity.average-cc' => [
                    'id' => 'complexity.average-cc',
                    'state' => 'complete',
                    'value' => 2,
                    'unit' => 'cc',
                ],
            ],
            'score' => [
                'index' => $overrides['index'] ?? 12,
                'direction' => 'lower-is-better',
                'partial' => false,
                'contributions' => [
                    ['dimension' => 'complexity', 'points' => 12, 'metricIds' => ['complexity.average-cc']],
                ],
            ],
            'findings' => [],
            'safeguards' => [],
            'run' => ['auditedAt' => $overrides['auditedAt'] ?? '2026-06-06T00:00:00.000Z'],
        ];
    }

    /**
     * Insert a raw `audit_runs` row through a second, unvalidated connection
     * to the same database file — the way a foreign writer might.
     *
     * @param array{repo_root: string, repo_identity: string, schema_version: string, analyzer_version: string, scoring_version: string, sloppiness_index: int|float, partial: int, completeness: string, report_json: string, audited_at: string} $row
     */
    public static function insertRawRun(string $dbPath, array $row): void
    {
        $db = new PDO('sqlite:' . $dbPath);
        self::insertRow($db, $row);
        $db = null;
    }

    /**
     * Insert one raw `audit_runs` row on an open connection.
     *
     * @param array<string, int|float|string> $row
     */
    public static function insertRow(PDO $db, array $row): void
    {
        $statement = $db->prepare(
            'INSERT INTO audit_runs
             (repo_root, repo_identity, schema_version, analyzer_version, scoring_version,
              sloppiness_index, partial, completeness, report_json, audited_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([
            $row['repo_root'],
            $row['repo_identity'],
            $row['schema_version'],
            $row['analyzer_version'],
            $row['scoring_version'],
            $row['sloppiness_index'],
            $row['partial'],
            $row['completeness'],
            $row['report_json'],
            $row['audited_at'],
        ]);
        $statement->closeCursor();
    }
}
