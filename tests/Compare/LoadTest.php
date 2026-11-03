<?php

declare(strict_types=1);

/*
 * Port of src/compare/load.test.ts — saved report artifacts round-trip
 * through disk and re-validate against the §6.4 contract; every failure is
 * an operational ReportArtifactError. Upstream audits its clean/sloppy
 * fixture workspaces; these use the schema-validated stand-ins in
 * ArtifactFixtures (the audit core is another package).
 */

use Trellis\Compare\Compare;
use Trellis\Compare\Load;
use Trellis\Compare\ReportArtifactError;
use Trellis\Contract\Report;
use Trellis\Support\Json;
use Trellis\Tests\Compare\Fixtures\ArtifactFixtures as A;
use Trellis\Tests\Contract\Fixtures\Arr;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->dir = TempDir::create('trellis-compare-load-');
});

afterEach(function () {
    TempDir::remove($this->dir);
});

/** Persist raw contents under the test's temp dir and return the path. */
function loadTestSave(string $dir, string $name, string $contents): string
{
    TempDir::write($dir, [$name => $contents]);

    return "{$dir}/{$name}";
}

describe('loadReportArtifact', function () {
    test('round-trips a rendered report through disk with no Git or SQLite', function () {
        $path = A::save($this->dir, 'sloppy.json', A::sloppy());
        expect(Load::loadReportArtifact($path))->toBe(A::sloppy());
    });

    test('two saved artifacts compare directly', function () {
        $baselinePath = A::save($this->dir, 'baseline.json', A::clean());
        $currentPath = A::save($this->dir, 'current.json', A::sloppy());
        $comparison = Compare::compareReports(Load::loadReportArtifact($baselinePath), Load::loadReportArtifact($currentPath));
        expect($comparison['compatibility']['comparable'])->toBeTrue();
        expect($comparison['score']['delta'])->toBeGreaterThan(0);
        $newKinds = array_column($comparison['findings']['new'], 'kind');
        expect($newKinds)->toContain('import-cycle')
            ->and($newKinds)->toContain('complexity.hotspot');
    });

    test('throws an actionable operational error for an unreadable schema version', function () {
        $path = loadTestSave($this->dir, 'future.json', Json::encode([...A::clean(), 'schemaVersion' => '2.0.0']));
        try {
            Load::loadReportArtifact($path);
            $this->fail('expected a ReportArtifactError');
        } catch (ReportArtifactError $error) {
            expect($error->getMessage())->toContain('unsupported report schema version "2.0.0"')
                ->and($error->getMessage())->toContain('1.0.0, 1.1.0')
                ->and($error->getMessage())->toBe(
                    "{$path}: unsupported report schema version \"2.0.0\" — this trellis reads 1.0.0, 1.1.0, 1.2.0; re-audit the workspace or upgrade trellis",
                );
        }
    });

    test('loads pre-provider artifacts with their original interpretation', function () {
        // A schema-1.0.0 artifact (pre-evidence area) round-trips unchanged —
        // never relabeled as carrying provider provenance.
        $legacy = Arr::omit(A::clean(), 'evidence');
        $legacy['schemaVersion'] = '1.0.0';
        $path = loadTestSave($this->dir, 'legacy.json', Json::encode($legacy));
        $loaded = Load::loadReportArtifact($path);
        expect($loaded['schemaVersion'])->toBe('1.0.0');
        expect(Report::carriedAnalyses($loaded))->toBe([]);
    });

    test('throws an operational error for an unreadable path', function () {
        expect(fn() => Load::loadReportArtifact("{$this->dir}/missing.json"))
            ->toThrow(ReportArtifactError::class, 'cannot read report artifact (no such file or directory)');
    });

    test('throws an operational error for a non-JSON document', function () {
        $path = loadTestSave($this->dir, 'not-json.json', 'this is { not json');
        expect(fn() => Load::loadReportArtifact($path))->toThrow(ReportArtifactError::class, 'not a JSON document');
    });

    test('throws an operational error naming the schema violations', function () {
        $path = loadTestSave($this->dir, 'invalid.json', Json::encode(Arr::omit(A::clean(), 'schemaVersion')));
        try {
            Load::loadReportArtifact($path);
            $this->fail('expected a ReportArtifactError');
        } catch (ReportArtifactError $error) {
            expect($error->getMessage())->toContain('invalid audit report')
                ->and($error->path)->toBe($path);
        }
    });

    test('rejects a report that violates the cross-field honesty invariants', function () {
        // The clean fixture's metrics are all complete, so an "incomplete" claim
        // violates the §6.4 completeness rollup.
        $path = loadTestSave($this->dir, 'dishonest.json', Json::encode([...A::clean(), 'completeness' => 'incomplete']));
        expect(fn() => Load::loadReportArtifact($path))->toThrow(ReportArtifactError::class, 'completeness');
    });

    test('throws an operational error for a directory path', function () {
        expect(fn() => Load::loadReportArtifact($this->dir))->toThrow(ReportArtifactError::class, 'cannot read report artifact');
    });
});
