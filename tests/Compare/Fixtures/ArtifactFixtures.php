<?php

declare(strict_types=1);

namespace Trellis\Tests\Compare\Fixtures;

use Trellis\Contract\HotspotIdentity;
use Trellis\Report\AuditJson;
use Trellis\Tests\Support\TempDir;

/**
 * Stand-ins for upstream's `auditFixture("clean" | "sloppy")`
 * (src/report/audit-fixtures.ts), which audits seeded fixture workspaces
 * through the real audit core. The audit core is another trellis-php package,
 * so the load/run tests use two schema-validated (schema 1.2.0) reports
 * shaped like those audits: the same native analyzer set over different
 * workspaces — a clean one (index 0, no findings) and a sloppy one (a
 * positive index, an `import-cycle` and an identified `complexity.hotspot`).
 * The pair is comparable on the scored basis (same analyzers, catalogs and
 * producer semantics) with a `source-scope-changed` caveat.
 */
final class ArtifactFixtures
{
    /** The native analyses both fixtures carry, over `$paths`. */
    private static function analyses(array $paths): array
    {
        return [
            CompareFixtures::nativeComplexityAnalysis([
                'metricIds' => ['complexity.cc.max.production'],
                'paths' => $paths,
            ]),
            CompareFixtures::nativeComplexityAnalysis([
                'id' => 'trellis.cycles',
                'metricIds' => ['import-cycle.groups'],
                'paths' => $paths,
            ]),
        ];
    }

    /**
     * A complete metric with an explicit unit.
     *
     * @return array<string, mixed>
     */
    private static function metric(string $id, int|float $value, string $unit): array
    {
        return ['id' => $id, 'state' => 'complete', 'value' => $value, 'unit' => $unit];
    }

    /**
     * An identified scoped hotspot (schema 1.2.0) for a named PHP function.
     *
     * @return array<string, mixed>
     */
    public static function hotspot(string $path, int $line, string $name): array
    {
        return [
            'kind' => 'complexity.hotspot',
            'path' => $path,
            'range' => ['start' => ['line' => $line], 'end' => ['line' => $line + 20]],
            'summary' => 'CC 14',
            'identity' => [
                'version' => HotspotIdentity::HOTSPOT_IDENTITY_VERSION,
                'state' => 'identified',
                'sourceSet' => 'production',
                'scopes' => [['kind' => 'namespace', 'name' => 'App', 'member' => 'none']],
                'function' => ['kind' => 'function-declaration', 'name' => $name, 'member' => 'none'],
            ],
        ];
    }

    /**
     * The clean audit: index 0, every metric complete at zero, no findings.
     *
     * @return array<string, mixed>
     */
    public static function clean(): array
    {
        return CompareFixtures::evidenceReport(self::analyses(['src/Alpha.php']), [
            'index' => 0,
            'metrics' => [
                'complexity.cc.max.production' => self::metric('complexity.cc.max.production', 2, 'cc'),
                'import-cycle.groups' => self::metric('import-cycle.groups', 0, 'count'),
            ],
        ]);
    }

    /**
     * The sloppy audit: a positive index, a new cycle and a new hotspot.
     *
     * @return array<string, mixed>
     */
    public static function sloppy(): array
    {
        $paths = ['src/Alpha.php', 'src/Beta.php', 'src/Cycle/A.php', 'src/Cycle/B.php'];
        $report = CompareFixtures::evidenceReport(self::analyses($paths), [
            'index' => 37,
            'metrics' => [
                'complexity.cc.max.production' => self::metric('complexity.cc.max.production', 14, 'cc'),
                'import-cycle.groups' => self::metric('import-cycle.groups', 1, 'count'),
            ],
            'findings' => [
                self::hotspot('src/Beta.php', 3, 'tangled'),
                [
                    'kind' => 'import-cycle',
                    'path' => 'src/Cycle/A.php',
                    'range' => ['start' => ['line' => 1], 'end' => ['line' => 1]],
                    'summary' => 'runtime cycle src/Cycle/A.php → src/Cycle/B.php → src/Cycle/A.php',
                ],
            ],
        ]);
        $report['sourceCoverage'] = ['production' => ['files' => 4, 'sloc' => 120], 'test' => ['files' => 0]];

        return $report;
    }

    /**
     * Save a report as a JSON artifact exactly as the JSON renderer emits it.
     *
     * @param array<string, mixed> $report
     */
    public static function save(string $dir, string $name, array $report): string
    {
        TempDir::write($dir, [$name => AuditJson::renderAuditJson($report)]);

        return "{$dir}/{$name}";
    }
}
