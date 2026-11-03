<?php

declare(strict_types=1);

namespace Trellis\Report;

use LogicException;
use Trellis\Contract\CloneEvidence;
use Trellis\Contract\Coverage;
use Trellis\Contract\Report;
use Trellis\Contract\Version;
use Trellis\Support\Num;

/**
 * Port of src/report/audit-terminal-providers.ts — terminal rendering of the
 * report's optional-provider evidence area (SPEC §6.6, §16.2 — plan
 * `pl-43c5` step 16, trellis-fc9c).
 *
 * The block appears **only when the report actually carries an external
 * analysis** — a default native-only audit renders byte-identically, with no
 * provider noise. When it appears it is a distinct engineering-evidence
 * section, never conflated with the score contributions:
 *
 * - every carried analysis is shown with its state (distinguishing *not
 *   requested* from a completed analysis that found nothing), its concise
 *   provenance (mode, pinned tool and adapter versions), what it actually
 *   covered (analyzed files against its selection — asserted coverage, never
 *   inferred from an exit status) and, when it did not run or ran partially,
 *   its located reason. An unavailable/incomplete/deferred analysis is
 *   explained as such — never rendered as a clean zero.
 * - duplication evidence explains its own units: pairs (the provider's unit,
 *   counted per match mode) and groups, explicitly never interchangeable
 *   with the native detector's clone groups and never summed with them.
 * - the block states the overall evidence completeness — an independent
 *   quantity from score completeness (§16.2): an optional analysis's
 *   failure never labels the native score partial; the headline keeps
 *   carrying that verdict on its own.
 * - summaries stay bounded and preserve the report's deterministic order
 *   (analyses in provider-id order, findings in the entry's carried order —
 *   never re-ranked here), and the block points at the JSON report for the
 *   full evidence.
 *
 * The section's vocabulary — state labels, provenance, coverage and
 * clone-unit summaries, and the §16.2/§16.5 notes — is exposed as pure
 * helpers so the Markdown view ({@see AuditMarkdownProviders}) renders the
 * same semantics with the same words; the terminal output itself is
 * unchanged.
 */
final class AuditTerminalProviders
{
    /** The section title: advisory engineering evidence, explicitly unscored (§16.5). */
    private const SECTION_TITLE
        = 'provider analyses (optional engineering evidence — never folded into the score)';

    /** Where the fuller evidence lives: the JSON report carries the complete evidence area. */
    private const JSON_EVIDENCE_POINTER
        = "full evidence: the JSON report (--json) carries every analysis's selection, clone members, diagnostics and metrics";

    /**
     * State labels: `unrequested` reads as *not requested* — an explicit
     * absence, never confusable with a completed analysis that found nothing.
     * Shared with the Markdown view so the renderers agree (§16.2).
     */
    public const STATE_LABELS = [
        'unrequested' => 'not requested',
        'unavailable' => 'unavailable',
        'unsupported' => 'unsupported',
        'incomplete' => 'incomplete',
        'complete' => 'complete',
    ];

    /** The overall-evidence phrases (§16.2), shared with the Markdown view. */
    public const EVIDENCE_COMPLETE_NOTE
        = 'complete — every carried analysis ran over its full selection';

    public const EVIDENCE_INCOMPLETE_NOTE
        = "incomplete — at least one analysis did not run or ran partially (see each entry's reason)";

    /** The clone-unit separator (§16.5 clone-evidence contract), shared with the Markdown view. */
    public const NEVER_SUMMED_NOTE
        = 'provider pairs and native clone groups are distinct units, never summed';

    /** The match-mode legend (§16.5), shared with the Markdown view. */
    public const MATCH_MODES_NOTE
        = 'exact = identical text · normalized = renamed identifiers · near = similar text (pair-only, never grouped)';

    /** An unrequested analysis's explicit-absence note (§16.2), shared with the Markdown view. */
    public const NOT_REQUESTED_NOTE
        = 'not requested — no analysis ran and no evidence exists '
        . '(a completed analysis that found nothing is a different, positive result)';

    /** A completed analysis with zero findings is an explicit positive result, shared with the Markdown view. */
    public const ZERO_FINDINGS_NOTE = 'findings: none — the analysis completed and found none';

    /** Pluralize `$noun` for `$count` (shared with the Markdown view). */
    public static function plural(string $noun, int $count): string
    {
        return $noun . ($count === 1 ? '' : 's');
    }

    /**
     * The overall-evidence line (§16.2): visible whether or not anything failed.
     *
     * @param array<string, mixed> $report
     */
    private static function overallEvidenceLine(array $report): string
    {
        if ($report['schemaVersion'] === Version::PRE_PROVIDER_SCHEMA_VERSION) {
            throw new LogicException('external provider evidence requires an evidence-carrying (1.1.0) report');
        }

        return $report['evidence']['completeness'] === 'complete'
            ? '  evidence: ' . self::EVIDENCE_COMPLETE_NOTE
            : '  evidence: ' . self::EVIDENCE_INCOMPLETE_NOTE;
    }

    /**
     * One analysis's concise provenance: the mode it ran under and its pinned
     * versions (shared with the Markdown view).
     *
     * @param array<string, mixed> $analysis a report analysis entry
     */
    public static function provenance(array $analysis): string
    {
        $provider = $analysis['provider'];

        return "mode {$provider['mode']} · tool {$provider['toolVersion']} · adapter {$provider['adapterVersion']}";
    }

    /**
     * What an analysis actually covered, against its selection (asserted,
     * never exit-status-inferred) — the shared summary phrase. An analysis
     * without observed coverage reads as zero analyzed files.
     *
     * @param array<string, mixed> $analysis a report analysis entry
     */
    public static function coverageSummary(array $analysis): string
    {
        $coverage = $analysis['observedCoverage'] ?? [
            'analyzedFiles' => [],
            'diagnostics' => [],
            'unsupported' => [],
        ];
        $analyzed = count($coverage['analyzedFiles']);
        $selected = isset($analysis['analysis']) ? count($analysis['analysis']['selection']['files']) : $analyzed;
        $line = "analyzed {$analyzed} of {$selected} selected " . self::plural('file', $selected);
        $bySourceSet = $coverage['bySourceSet'] ?? [];
        $sets = [];
        foreach (Coverage::SOURCE_SETS as $set) {
            if (isset($bySourceSet[$set])) {
                $sets[] = "{$set} " . Num::jsString($bySourceSet[$set]);
            }
        }
        if ($sets !== []) {
            $line .= ' (' . implode(' · ', $sets) . ')';
        }
        $diagnostics = count($coverage['diagnostics']);
        if ($diagnostics > 0) {
            $line .= " · {$diagnostics} " . self::plural('diagnostic', $diagnostics);
        }
        $unsupported = count($coverage['unsupported']);
        if ($unsupported > 0) {
            $line .= " · {$unsupported} unsupported " . self::plural('file', $unsupported);
        }

        return $line;
    }

    /**
     * Pair and group counts, by match mode — the shared unit summary; distinct
     * units, never summed (§16.5 clone-evidence contract).
     *
     * @param list<array<string, mixed>> $evidence clone evidence entries
     */
    public static function cloneUnitSummary(array $evidence): string
    {
        $pairs = array_values(array_filter($evidence, static fn(array $clone): bool => $clone['kind'] === 'pair'));
        $groups = array_values(array_filter($evidence, static fn(array $clone): bool => $clone['kind'] === 'group'));
        $byMode = array_map(
            static fn(string $mode): string => "{$mode}: " . count(array_filter(
                $pairs,
                static fn(array $pair): bool => $pair['matchMode'] === $mode,
            )),
            CloneEvidence::CLONE_MATCH_MODES,
        );
        $pairCount = count($pairs);
        $groupCount = count($groups);

        return "{$pairCount} " . self::plural('pair', $pairCount) . ' (' . implode(' · ', $byMode) . ') · '
            . "{$groupCount} " . self::plural('group', $groupCount);
    }

    /**
     * Pair and group counts, by match mode — distinct units, never summed (§16.5 clone-evidence contract).
     *
     * @param array<string, mixed> $analysis
     * @return list<string>
     */
    private static function cloneEvidenceLines(array $analysis): array
    {
        if (!isset($analysis['cloneEvidence'])) {
            return [];
        }

        return [
            '    clone evidence: ' . self::cloneUnitSummary($analysis['cloneEvidence']) . ' — ' . self::NEVER_SUMMED_NOTE,
            '    match modes: ' . self::MATCH_MODES_NOTE,
        ];
    }

    /**
     * The entry's namespaced metrics, rendered with the shared metric formatter (§6.1).
     *
     * @param array<string, mixed> $analysis
     * @return list<string>
     */
    private static function metricLines(array $analysis): array
    {
        $metrics = $analysis['metrics'] ?? [];
        if ($metrics === []) {
            return [];
        }

        return ['    metrics: ' . self::metricList($metrics)];
    }

    /**
     * `id = value` for each metric, joined — shared by the terminal and Markdown views.
     *
     * @param list<array<string, mixed>> $metrics
     *
     * @internal shared with {@see AuditMarkdownProviders}
     */
    public static function metricList(array $metrics): string
    {
        return implode(' · ', array_map(
            static fn(array $metric): string => "{$metric['id']} = " . AuditFormat::formatMetric($metric),
            $metrics,
        ));
    }

    /**
     * The entry's findings: bounded, in the report's deterministic order (never re-ranked here).
     *
     * @param array<string, mixed> $analysis
     * @return list<string>
     */
    private static function findingLines(array $analysis, int $limit): array
    {
        $findings = $analysis['findings'] ?? [];
        if ($findings === []) {
            // A completed analysis with no findings is an explicit positive
            // result — never the same silence as a provider that never ran.
            return $analysis['state'] === 'complete' ? ['    ' . self::ZERO_FINDINGS_NOTE] : [];
        }
        $bounded = AuditFormat::boundFindings($findings, $limit);
        $kindWidth = Text::columnWidth(4, array_column($bounded['shown'], 'kind'));
        $lines = ['    provider findings (' . count($bounded['shown']) . " of {$bounded['total']})"];
        foreach ($bounded['shown'] as $finding) {
            $lines[] = '      ' . Text::pad($finding['kind'], $kindWidth) . '  '
                . AuditFormat::findingLocation($finding) . " · {$finding['summary']}";
        }

        return $lines;
    }

    /**
     * One external analysis's rendered lines: state, provenance, coverage, reason and bounded evidence.
     *
     * @param array<string, mixed> $analysis
     * @return list<string>
     */
    private static function analysisLines(array $analysis, int $idWidth, int $stateWidth, int $limit): array
    {
        $lines = [
            '  ' . Text::pad($analysis['provider']['id'], $idWidth) . '  '
                . Text::pad(self::STATE_LABELS[$analysis['state']], $stateWidth) . '  ' . self::provenance($analysis),
        ];
        if ($analysis['state'] === 'unrequested') {
            $lines[] = '    ' . self::NOT_REQUESTED_NOTE;

            return $lines;
        }
        if (isset($analysis['reason'])) {
            $lines[] = "    reason: {$analysis['reason']}";
        }
        $lines[] = '    coverage: ' . self::coverageSummary($analysis);

        return [
            ...$lines,
            ...self::cloneEvidenceLines($analysis),
            ...self::metricLines($analysis),
            ...self::findingLines($analysis, $limit),
        ];
    }

    /**
     * The carried external analyses, in the report's provider-id order.
     *
     * @param array<string, mixed> $report
     * @return list<array<string, mixed>>
     *
     * @internal shared with {@see AuditMarkdownProviders}
     */
    public static function externalAnalyses(array $report): array
    {
        return array_values(array_filter(
            Report::carriedAnalyses($report),
            static fn(array $analysis): bool => $analysis['provider']['kind'] === 'external',
        ));
    }

    /**
     * The optional-provider evidence section of the terminal report: one
     * block per carried external analysis (in the report's provider-id order
     * — never re-ranked), headed by the overall evidence completeness and
     * closed by the pointer to the fuller JSON evidence. Returns an empty
     * list — and the terminal report stays byte-identical — when the report
     * carries no external analysis (a default native-only audit).
     *
     * @param array<string, mixed> $report
     * @return list<string>
     */
    public static function providerAnalysisLines(array $report, int $findingLimit): array
    {
        $analyses = self::externalAnalyses($report);
        if ($analyses === []) {
            return [];
        }
        $idWidth = Text::columnWidth(6, array_map(
            static fn(array $analysis): string => $analysis['provider']['id'],
            $analyses,
        ));
        $stateWidth = Text::columnWidth(6, array_map(
            static fn(array $analysis): string => self::STATE_LABELS[$analysis['state']],
            $analyses,
        ));
        $lines = [self::SECTION_TITLE, self::overallEvidenceLine($report)];
        foreach ($analyses as $analysis) {
            array_push($lines, ...self::analysisLines($analysis, $idWidth, $stateWidth, $findingLimit));
        }
        $lines[] = self::JSON_EVIDENCE_POINTER;

        return $lines;
    }
}
