<?php

declare(strict_types=1);

namespace Trellis\Metrics;

use Trellis\Syntax\FileSyntax;
use Trellis\Syntax\SyntaxInventory;

/**
 * Port of src/metrics/analyze-duplication.ts — duplication analysis over the
 * shared syntax inventory (SPEC §5.3, trellis-6e4c).
 *
 * {@see self::analyzeDuplication()} consumes the one shared parse
 * ({@see SyntaxInventory}) and runs the normalized-token clone detector
 * ({@see Duplication}) **per source set** — `production` and `test` are always
 * measured separately, and token streams are never matched across sets.
 * `generated`, `vendored`, `declaration-only`, and excluded files are never
 * tokenized, so no clone can cross those scopes.
 *
 * Outputs per scope:
 *
 * - stable clone groups (`clone-group-<n>` ids assigned after deterministic
 *   sorting) with member line ranges and copy counts;
 * - the **unique duplicated lines** numerator: the union of code-classified
 *   lines (the syntax layer's §5.1 line rules) covered by any member range,
 *   counted once per file — overlapping or nested groups never double-count;
 * - the **density** over the documented compatible denominator: the scope's
 *   total code-classified lines (a ratio of compatible quantities);
 * - contract `MetricValue`s (`duplication.groups.<set>`,
 *   `duplication.duplicated-lines.<set>`, `duplication.density.<set>`) and
 *   one `duplication.clone-group` finding per group.
 *
 * State rules (SPEC §3.3):
 *
 * - Any resource exhaustion discards uncommitted groups/totals: every scope
 *   metric is `incomplete` with the located reason and no value. A stopped
 *   traversal is never published as complete or as measured zero debt.
 * - A scope containing files with parse diagnostics is `incomplete` with
 *   partial values (same rule as complexity, SPEC §5.1).
 * - A scope with zero code-classified lines has a `not-applicable` density
 *   (a 0/0 ratio is meaningless); counts stay finite (`0`) and `complete`.
 *
 * Shapes (plain arrays, upstream key order):
 *
 * - DuplicationOptions: `['budget' => DuplicationBudget]` (default
 *   {@see Duplication::DEFAULT_DUPLICATION_BUDGET}).
 * - DuplicationScope: `['sourceSet' => string, 'files' => int, 'tokenCount' => int,
 *   'codeLines' => int|null, 'duplicatedLines' => int|null, 'density' =>
 *   int|float|null, 'groups' => list<CloneGroup>, 'diagnosticFiles' =>
 *   list<string>, 'exhaustion' => BudgetExhaustion|null]` — `codeLines` /
 *   `duplicatedLines` are null when the pass did not commit totals; `density`
 *   is null when the scope has no code lines (or no committed totals).
 * - DuplicationAnalysis: `['scopes' => ['production' => DuplicationScope,
 *   'test' => DuplicationScope], 'metrics' => list<MetricValue> (sorted by
 *   id), 'findings' => list<Finding> (scope then group order)]`.
 */
final class AnalyzeDuplication
{
    /** The source sets duplication measurement covers (SPEC §3.1: scored sets, separately). */
    public const MEASURED_SETS = ['production', 'test'];

    /**
     * Measure duplication over the shared syntax inventory. Pure and
     * synchronous: the inventory already holds every parse, so same inventory
     * in ⇒ byte-equal measurement out (SPEC §3.5).
     *
     * @param array{budget?: array{maxTokens: int, maxMatchWork: int}} $options
     * @return array{scopes: array{production: array<string, mixed>, test: array<string, mixed>}, metrics: list<array<string, mixed>>, findings: list<array<string, mixed>>}
     */
    public static function analyzeDuplication(SyntaxInventory $inventory, array $options = []): array
    {
        $budget = $options['budget'] ?? Duplication::DEFAULT_DUPLICATION_BUDGET;
        $bySet = ['production' => [], 'test' => []];
        foreach ($inventory->files as $file) {
            if (isset($bySet[$file->sourceSet])) {
                $bySet[$file->sourceSet][] = $file;
            }
        }
        $scopes = [
            'production' => self::measureScope('production', $bySet['production'], $budget),
            'test' => self::measureScope('test', $bySet['test'], $budget),
        ];
        $metrics = [...self::scopeMetrics($scopes['production']), ...self::scopeMetrics($scopes['test'])];
        usort($metrics, static fn(array $a, array $b): int => strcmp($a['id'], $b['id']) <=> 0);
        $findings = [...self::groupFindings($scopes['production']), ...self::groupFindings($scopes['test'])];

        return ['scopes' => $scopes, 'metrics' => $metrics, 'findings' => $findings];
    }

    /**
     * Measure one source set: tokenize, detect, and fold groups into scope totals.
     *
     * @param list<FileSyntax> $files
     * @param array{maxTokens: int, maxMatchWork: int} $budget
     * @return array<string, mixed>
     */
    private static function measureScope(string $sourceSet, array $files, array $budget): array
    {
        $detection = DuplicationCandidate::measureCandidateScope($files, $budget);
        $totals = $detection['totals'];

        return [
            'sourceSet' => $sourceSet,
            'files' => count($files),
            'tokenCount' => $detection['tokenCount'],
            'codeLines' => $totals['codeLines'] ?? null,
            'duplicatedLines' => $totals['duplicatedLines'] ?? null,
            'density' => $totals['density'] ?? null,
            'groups' => $detection['groups'],
            'diagnosticFiles' => $detection['diagnosticFiles'],
            'exhaustion' => Duplication::locateBudgetExhaustion($detection['exhaustion']),
        ];
    }

    /**
     * The reason a scope could not be fully analyzed (SPEC §3.3), if any.
     *
     * @param array<string, mixed> $scope
     */
    private static function scopeReason(array $scope): ?string
    {
        $exhaustion = $scope['exhaustion'];
        if ($exhaustion !== null && $exhaustion['kind'] === 'token-count') {
            return "token budget of {$exhaustion['limit']} exceeded "
                . "(at least {$scope['tokenCount']} observed tokens in {$scope['sourceSet']}, phase {$exhaustion['phase']}); "
                . 'duplication not measured';
        }
        if ($exhaustion !== null && $exhaustion['kind'] === 'match-work') {
            return "match-work budget of {$exhaustion['limit']} exceeded in {$exhaustion['phase']}; duplication not measured";
        }
        if ($exhaustion !== null) {
            return "{$exhaustion['kind']} limit {$exhaustion['limit']} in {$exhaustion['phase']}; duplication not measured";
        }

        return ScopeMetric::diagnosticsReason($scope);
    }

    /**
     * Known compatible numerator/denominator, absent for unmeasured or empty scopes.
     *
     * @param array<string, mixed> $scope
     * @return array{numerator: int, denominator: int}|null
     */
    private static function metricFraction(array $scope): ?array
    {
        if (
            $scope['exhaustion'] !== null
            || $scope['codeLines'] === null
            || $scope['codeLines'] === 0
            || $scope['duplicatedLines'] === null
        ) {
            return null;
        }

        return ['numerator' => $scope['duplicatedLines'], 'denominator' => $scope['codeLines']];
    }

    /**
     * Emit the per-scope metric set: ids carry the source set as their last segment.
     *
     * @param array<string, mixed> $scope
     * @return list<array<string, mixed>>
     */
    private static function scopeMetrics(array $scope): array
    {
        $set = $scope['sourceSet'];
        $reason = self::scopeReason($scope);
        $unmeasured = $scope['exhaustion'] !== null;
        $density = $scope['density'] === null ? null : Erosion::roundTo($scope['density'], 6);
        $fraction = self::metricFraction($scope);
        $detail = $fraction === null
            ? []
            : $fraction + ['detail' => ['tokenCount' => $scope['tokenCount'], 'files' => $scope['files']]];

        return [
            ScopeMetric::metric("duplication.groups.{$set}", 'count', $unmeasured ? null : count($scope['groups']), $reason),
            ScopeMetric::metric("duplication.duplicated-lines.{$set}", 'lines', $scope['duplicatedLines'], $reason, $detail),
            ScopeMetric::metric("duplication.density.{$set}", 'ratio', $density, $reason, $fraction ?? []),
        ];
    }

    /**
     * One finding per clone group (SPEC §6.2); group order is already deterministic.
     *
     * @param array<string, mixed> $scope
     * @return list<array<string, mixed>>
     */
    private static function groupFindings(array $scope): array
    {
        $findings = [];
        foreach ($scope['groups'] as $group) {
            $first = $group['members'][0] ?? null;
            $members = [];
            foreach ($group['members'] as $member) {
                $members[] = [
                    'path' => $member['path'],
                    'startLine' => $member['range']['start']['line'],
                    'endLine' => $member['range']['end']['line'],
                ];
            }
            $findings[] = [
                'kind' => 'duplication.clone-group',
                'path' => $first['path'] ?? '',
                'range' => $first['range'] ?? ['start' => ['line' => 1], 'end' => ['line' => 1]],
                'summary' => count($group['members']) . " copies of {$group['tokenCount']} normalized tokens",
                'facts' => [
                    'groupId' => $group['id'],
                    'lineOverlap' => LineOverlap::cloneLineOverlap($group['members']),
                    'sourceSet' => $scope['sourceSet'],
                    'memberCount' => count($group['members']),
                    'tokenCount' => $group['tokenCount'],
                    'members' => $members,
                ],
            ];
        }

        return $findings;
    }
}
