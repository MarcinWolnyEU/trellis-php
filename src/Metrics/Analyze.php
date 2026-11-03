<?php

declare(strict_types=1);

namespace Trellis\Metrics;

use Trellis\Support\Num;
use Trellis\Syntax\FileSyntax;
use Trellis\Syntax\Sloc;
use Trellis\Syntax\SyntaxInventory;

/**
 * Port of src/metrics/analyze.ts — complexity & erosion analysis over the
 * shared syntax inventory (SPEC §5.1–5.2, trellis-fbc5).
 *
 * {@see self::analyzeComplexity()} consumes the one shared parse
 * ({@see SyntaxInventory}) and produces:
 *
 * - per-function measurements (CC, max nesting, SLOC, mass);
 * - per-source-set aggregates (`production` and `test` always separate)
 *   with per-package summed-mass breakdowns;
 * - contract `MetricValue`s, one id per metric per source set
 *   (`complexity.functions.production`, `erosion.eroded-share.test`, …);
 * - ranked `complexity.hotspot` findings with exact paths and line ranges.
 *
 * State rules (SPEC §3.3, §5.1 — documented per metric):
 *
 * - Counts and total mass are always finite (`0` when empty) → `complete`.
 * - Distributions (p50/p90/max CC, max nesting) and the eroded-mass share
 *   are `not-applicable` for a function-free scope (no sample / 0⁄0 ratio).
 * - A scope containing files with parse diagnostics is `incomplete` with
 *   the partial values that could be measured and a reason naming the
 *   count of affected files — `not-applicable` never hides a failure.
 *
 * The analysis never reads files, never re-parses, and never scores: same
 * inventory in ⇒ equal measurement out (SPEC §3.5).
 *
 * Output shapes are documented on {@see Types} (FunctionMeasurement,
 * ScopeAggregate, ComplexityAnalysis); metric values and findings are the
 * contract `MetricValue` / `Finding` arrays in upstream key order.
 *
 * @phpstan-type PackageAggregate array{packagePath: string, files: int, sloc: int, functionCount: int, mass: float|int, erodedMass: float|int, erodedCount: int, erodedShare: float|int|null}
 * @phpstan-type ScopeAggregate array{sourceSet: string, files: int, sloc: int, functionCount: int, mass: float|int, erodedMass: float|int, erodedCount: int, erodedShare: float|int|null, diagnosticFiles: list<string>, cc: array{p50: int|float, p90: int|float, max: int|float}|null, maxNesting: int|null, packages: list<PackageAggregate>}
 */
final class Analyze
{
    /** The source sets complexity measurement covers (SPEC §3.1: scored sets, separately). */
    private const MEASURED_SETS = ['production', 'test'];

    /**
     * Measure complexity and structural erosion over the shared syntax
     * inventory (see the class docblock for states and outputs). Pure and
     * synchronous: the inventory already holds every parse.
     *
     * @return array{
     *     functions: list<array<string, mixed>>,
     *     scopes: array{production: array<string, mixed>, test: array<string, mixed>},
     *     metrics: list<array<string, mixed>>,
     *     findings: list<array<string, mixed>>
     * }
     */
    public static function analyzeComplexity(SyntaxInventory $inventory): array
    {
        $measuredFiles = array_values(array_filter(
            $inventory->files,
            static fn(FileSyntax $file): bool => in_array($file->sourceSet, self::MEASURED_SETS, true),
        ));
        $functions = [];
        foreach ($measuredFiles as $file) {
            array_push($functions, ...self::measureFile($file));
        }
        $scopes = [];
        foreach (self::MEASURED_SETS as $set) {
            $scopes[$set] = self::scopeAggregate(
                $set,
                array_values(array_filter($measuredFiles, static fn(FileSyntax $file): bool => $file->sourceSet === $set)),
                array_values(array_filter($functions, static fn(array $fn): bool => $fn['sourceSet'] === $set)),
            );
        }
        $metrics = [...self::scopeMetrics($scopes['production']), ...self::scopeMetrics($scopes['test'])];
        usort($metrics, static fn(array $a, array $b): int => strcmp($a['id'], $b['id']));

        return [
            'functions' => $functions,
            'scopes' => ['production' => $scopes['production'], 'test' => $scopes['test']],
            'metrics' => $metrics,
            'findings' => self::hotspotFindings($functions),
        ];
    }

    /**
     * Code-classified lines within `$range` (1-based, inclusive) of one classified file.
     *
     * @param list<string> $lines
     * @param array{start: array{line: int}, end: array{line: int}} $range
     */
    private static function functionSloc(array $lines, array $range): int
    {
        $sloc = 0;
        $last = min($range['end']['line'], count($lines));
        for ($line = $range['start']['line']; $line <= $last; $line++) {
            if (($lines[$line - 1] ?? null) === Sloc::CODE) {
                $sloc++;
            }
        }

        return $sloc;
    }

    /**
     * Measure every function of one file against its (once-computed) line classification.
     *
     * @return list<array<string, mixed>>
     */
    private static function measureFile(FileSyntax $file): array
    {
        if ($file->functions === []) {
            return [];
        }
        $lines = Sloc::classifyLines($file->sourceFile);
        $measurements = [];
        foreach ($file->functions as $fn) {
            ['cc' => $cc, 'maxNesting' => $maxNesting] = Complexity::measureFunctionComplexity($fn);
            $sloc = self::functionSloc($lines, $fn->range);
            $mass = Erosion::functionMass($cc, $sloc);
            $measurements[] = [
                'identity' => $fn->identity['state'] === 'identified'
                    ? [...$fn->identity, 'sourceSet' => $file->sourceSet]
                    : $fn->identity,
                'path' => $file->path,
                'packagePath' => $file->packagePath,
                'sourceSet' => $file->sourceSet,
                'name' => $fn->name,
                'kind' => $fn->kind,
                'range' => $fn->range,
                'cc' => $cc,
                'maxNesting' => $maxNesting,
                'sloc' => $sloc,
                'mass' => $mass,
                'eroded' => Erosion::isEroded($cc),
            ];
        }

        return $measurements;
    }

    /**
     * Per-package breakdown of one scope, sorted by package path.
     *
     * @param list<FileSyntax> $files
     * @param list<array<string, mixed>> $functions
     * @return list<PackageAggregate>
     */
    private static function packageAggregates(array $files, array $functions): array
    {
        $packagePaths = array_values(array_unique(array_map(static fn(FileSyntax $file): string => $file->packagePath, $files)));
        usort($packagePaths, strcmp(...));
        $packages = [];
        foreach ($packagePaths as $packagePath) {
            $ownedFiles = array_values(array_filter($files, static fn(FileSyntax $file): bool => $file->packagePath === $packagePath));
            $ownedFunctions = array_values(array_filter($functions, static fn(array $fn): bool => $fn['packagePath'] === $packagePath));
            $packages[] = Erosion::packageAggregate(
                $packagePath,
                count($ownedFiles),
                self::codeLines($ownedFiles),
                self::contributions($ownedFunctions),
            );
        }

        return $packages;
    }

    /**
     * Aggregate one source set's files and function measurements into a scope.
     *
     * @param list<FileSyntax> $files
     * @param list<array<string, mixed>> $functions
     * @return ScopeAggregate
     */
    private static function scopeAggregate(string $sourceSet, array $files, array $functions): array
    {
        $aggregate = Erosion::aggregateMass(count($files), self::codeLines($files), self::contributions($functions));
        $diagnosticFiles = [];
        foreach ($files as $file) {
            if ($file->diagnostics !== []) {
                $diagnosticFiles[] = $file->path;
            }
        }
        usort($diagnosticFiles, strcmp(...));
        $nesting = array_map(static fn(array $fn): int => $fn['maxNesting'], $functions);

        return ['sourceSet' => $sourceSet] + $aggregate + [
            'diagnosticFiles' => $diagnosticFiles,
            'cc' => Erosion::ccDistribution(array_map(static fn(array $fn): int => $fn['cc'], $functions)),
            'maxNesting' => $nesting === [] ? null : max($nesting),
            'packages' => self::packageAggregates($files, $functions),
        ];
    }

    /** @param list<FileSyntax> $files */
    private static function codeLines(array $files): int
    {
        $sum = 0;
        foreach ($files as $file) {
            $sum += $file->lines['code'];
        }

        return $sum;
    }

    /**
     * The MassContribution view of function measurements (upstream passes the
     * measurements themselves, which structurally carry `mass`/`eroded`).
     *
     * @param list<array<string, mixed>> $functions
     * @return list<array{mass: float|int, eroded: bool}>
     */
    private static function contributions(array $functions): array
    {
        return array_map(static fn(array $fn): array => ['mass' => $fn['mass'], 'eroded' => $fn['eroded']], $functions);
    }

    /**
     * Rounded per-package detail rows for the eroded-share metric.
     *
     * @param ScopeAggregate $scope
     * @return list<array<string, mixed>>
     */
    private static function packageDetail(array $scope): array
    {
        return array_map(static fn(array $pkg): array => [
            'packagePath' => $pkg['packagePath'],
            'functions' => $pkg['functionCount'],
            'mass' => Erosion::roundTo($pkg['mass'], 3),
            'erodedMass' => Erosion::roundTo($pkg['erodedMass'], 3),
            'erodedShare' => $pkg['erodedShare'] === null ? null : Erosion::roundTo($pkg['erodedShare'], 6),
        ], $scope['packages']);
    }

    /**
     * Emit the per-scope metric set: ids carry the source set as their last
     * segment; a scope with parse diagnostics is `incomplete` with partial
     * values ({@see ScopeMetric}).
     *
     * @param ScopeAggregate $scope
     * @return list<array<string, mixed>>
     */
    private static function scopeMetrics(array $scope): array
    {
        $set = $scope['sourceSet'];
        $reason = ScopeMetric::diagnosticsReason($scope);
        $share = $scope['erodedShare'] === null ? null : Erosion::roundTo($scope['erodedShare'], 6);
        $cc = $scope['cc'];

        return [
            ScopeMetric::metric("complexity.functions.{$set}", 'count', $scope['functionCount'], $reason, [
                'detail' => ['files' => $scope['files'], 'sloc' => $scope['sloc']],
            ]),
            ScopeMetric::metric("complexity.cc.p50.{$set}", 'cc', $cc['p50'] ?? null, $reason),
            ScopeMetric::metric("complexity.cc.p90.{$set}", 'cc', $cc['p90'] ?? null, $reason),
            ScopeMetric::metric("complexity.cc.max.{$set}", 'cc', $cc['max'] ?? null, $reason),
            ScopeMetric::metric("complexity.nesting.max.{$set}", 'depth', $scope['maxNesting'], $reason),
            ScopeMetric::metric("erosion.mass.{$set}", 'mass', Erosion::roundTo($scope['mass'], 3), $reason),
            ScopeMetric::metric("erosion.eroded-count.{$set}", 'count', $scope['erodedCount'], $reason),
            ScopeMetric::metric("erosion.eroded-share.{$set}", 'ratio', $share, $reason, [
                ...((float) $scope['mass'] === 0.0
                    ? []
                    : [
                        'numerator' => Erosion::roundTo($scope['erodedMass'], 3),
                        'denominator' => Erosion::roundTo($scope['mass'], 3),
                    ]),
                'detail' => ['thresholdCc' => Types::EROSION_CC_THRESHOLD, 'packages' => self::packageDetail($scope)],
            ]),
        ];
    }

    /**
     * Deterministic hotspot rank order: mass descending, then path, line, name.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private static function byHotspotRank(array $a, array $b): int
    {
        if ($a['mass'] !== $b['mass']) {
            return $b['mass'] <=> $a['mass'];
        }
        if ($a['path'] !== $b['path']) {
            return strcmp($a['path'], $b['path']) < 0 ? -1 : 1;
        }
        if ($a['range']['start']['line'] !== $b['range']['start']['line']) {
            return $a['range']['start']['line'] <=> $b['range']['start']['line'];
        }

        return strcmp($a['name'], $b['name']) <=> 0;
    }

    /**
     * Ranked `complexity.hotspot` findings for every eroded function (SPEC §5.1, §6.2).
     *
     * @param list<array<string, mixed>> $functions
     * @return list<array<string, mixed>>
     */
    private static function hotspotFindings(array $functions): array
    {
        $eroded = array_values(array_filter($functions, static fn(array $fn): bool => $fn['eroded']));
        usort($eroded, self::byHotspotRank(...));
        $findings = [];
        foreach ($eroded as $index => $fn) {
            $mass = Erosion::roundTo($fn['mass'], 3);
            $findings[] = [
                'kind' => 'complexity.hotspot',
                'path' => $fn['path'],
                'range' => $fn['range'],
                'identity' => $fn['identity'],
                'summary' => sprintf(
                    'CC %d, mass %s, nesting %d, SLOC %d',
                    $fn['cc'],
                    // `${n}` interpolation: JS number text, never PHP's 14-digit float string.
                    Num::jsString($mass),
                    $fn['maxNesting'],
                    $fn['sloc'],
                ),
                'facts' => [
                    'rank' => $index + 1,
                    'name' => $fn['name'],
                    'functionKind' => $fn['kind'],
                    'sourceSet' => $fn['sourceSet'],
                    'cc' => $fn['cc'],
                    'maxNesting' => $fn['maxNesting'],
                    'sloc' => $fn['sloc'],
                    'mass' => $mass,
                ],
            ];
        }

        return $findings;
    }
}
