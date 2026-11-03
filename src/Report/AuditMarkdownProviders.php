<?php

declare(strict_types=1);

namespace Trellis\Report;

use LogicException;
use Trellis\Contract\Version;

/**
 * Port of src/report/audit-markdown-providers.ts — Markdown rendering of the
 * report's optional-provider evidence area (SPEC §6.6, §16.2 — plan
 * `pl-43c5` step 17, trellis-bba6).
 *
 * The section mirrors the terminal view ({@see AuditTerminalProviders}, step
 * 16) in vocabulary and semantics — it reuses that class's helpers
 * (`STATE_LABELS`, `provenance`, `coverageSummary`, `cloneUnitSummary`, and
 * the §16.2/§16.5 notes) so the three renderers can never disagree about a
 * state, a provenance, a coverage claim or a clone unit:
 *
 * - the section appears **only when the report actually carries an external
 *   analysis** — a default native-only audit renders byte-identically, with
 *   no provider noise, and a pre-provider (schema 1.0.0) artifact renders
 *   the same way (no evidence area, never relabeled, §16.6);
 * - every carried analysis is shown with its state (distinguishing *not
 *   requested* from a completed analysis that found nothing), its provenance,
 *   and — when it did not run or ran partially — its located reason: an
 *   unavailable/incomplete/deferred analysis is explained as such, never
 *   rendered as a clean zero;
 * - the structural score stays separate from the advisory dimensions: the
 *   section header says the evidence is never folded into the score, overall
 *   evidence completeness is stated as an independent quantity from score
 *   completeness (§16.2), no provider metric or finding ever appears among
 *   the score contributions, and provider pairs and native clone groups are
 *   distinct units, never summed (§16.5);
 * - findings stay bounded (the total is always printed), each with its
 *   evidence location, in the report's deterministic order — never re-ranked
 *   here — and the section points at the JSON report for the full evidence.
 */
final class AuditMarkdownProviders
{
    /** The section heading: advisory engineering evidence, explicitly unscored (§16.5). */
    public const PROVIDER_SECTION_TITLE
        = 'Provider analyses (optional engineering evidence — never folded into the score)';

    /**
     * Where the fuller evidence lives: the JSON report carries the complete
     * evidence area (selections, clone members, diagnostics and metrics).
     */
    private const FULL_EVIDENCE_POINTER
        = "Full evidence: the JSON report carries every analysis's selection, clone members, diagnostics and metrics.";

    /**
     * Evidence completeness is an independent quantity from score
     * completeness (§16.2): the sloppiness index and its contributions stay
     * native-only.
     */
    private const INDEPENDENCE_NOTE
        = 'Evidence completeness is independent of score completeness; advisory analyses never enter the sloppiness index or its contributions (SPEC §16.5).';

    /** A free-text value as inert Markdown on one line: it cannot break the bullet list or inject markup ({@see Text::cell()}). */
    private static function inline(string $text): string
    {
        return Text::cell($text);
    }

    /**
     * The overall-evidence lines: the verdict, then the independence note (§16.2).
     *
     * @param array<string, mixed> $report
     * @return list<string>
     */
    private static function evidenceCompletenessLines(array $report): array
    {
        if ($report['schemaVersion'] === Version::PRE_PROVIDER_SCHEMA_VERSION) {
            throw new LogicException('external provider evidence requires an evidence-carrying (1.1.0) report');
        }
        $verdict = $report['evidence']['completeness'] === 'complete'
            ? 'Evidence: ' . AuditTerminalProviders::EVIDENCE_COMPLETE_NOTE . '.'
            : 'Evidence: ' . AuditTerminalProviders::EVIDENCE_INCOMPLETE_NOTE . '.';

        return [$verdict, '', self::INDEPENDENCE_NOTE];
    }

    /**
     * The entry's clone-evidence bullets: distinct units, never summed (§16.5).
     *
     * @param array<string, mixed> $analysis
     * @return list<string>
     */
    private static function cloneBullets(array $analysis): array
    {
        if (!isset($analysis['cloneEvidence'])) {
            return [];
        }

        return [
            '- clone evidence: ' . AuditTerminalProviders::cloneUnitSummary($analysis['cloneEvidence'])
                . ' — ' . AuditTerminalProviders::NEVER_SUMMED_NOTE,
            '- match modes: ' . AuditTerminalProviders::MATCH_MODES_NOTE,
        ];
    }

    /**
     * The entry's findings: bounded, in the report's deterministic order
     * (never re-ranked here), each with its evidence location; the total is
     * always printed. A completed analysis with zero findings is an explicit
     * positive result — never the same silence as a provider that never ran.
     *
     * @param array<string, mixed> $analysis
     * @return list<string>
     */
    private static function findingBullets(array $analysis, int $limit): array
    {
        $findings = $analysis['findings'] ?? [];
        if ($findings === []) {
            return $analysis['state'] === 'complete' ? ['- ' . AuditTerminalProviders::ZERO_FINDINGS_NOTE] : [];
        }
        $bounded = AuditFormat::boundFindings($findings, $limit);
        $lines = ['- provider findings (' . count($bounded['shown']) . " of {$bounded['total']}):"];
        foreach ($bounded['shown'] as $finding) {
            $lines[] = '  - ' . Text::code($finding['kind']) . ' ' . self::inline(AuditFormat::findingLocation($finding))
                . ' — ' . self::inline($finding['summary']);
        }

        return $lines;
    }

    /**
     * One external analysis's rendered block: heading, provenance, coverage, reason and bounded evidence.
     *
     * @param array<string, mixed> $analysis
     * @return list<string>
     */
    private static function analysisBlock(array $analysis, int $findingLimit): array
    {
        $lines = [
            '### ' . self::inline($analysis['provider']['id']) . ' — ' . AuditTerminalProviders::STATE_LABELS[$analysis['state']],
            '',
            '- provenance: ' . self::inline(AuditTerminalProviders::provenance($analysis)),
        ];
        if ($analysis['state'] === 'unrequested') {
            $lines[] = '- ' . AuditTerminalProviders::NOT_REQUESTED_NOTE;

            return $lines;
        }
        if (isset($analysis['reason'])) {
            $lines[] = '- reason: ' . self::inline($analysis['reason']);
        }
        $lines[] = '- coverage: ' . self::inline(AuditTerminalProviders::coverageSummary($analysis));
        array_push($lines, ...self::cloneBullets($analysis));
        $metrics = $analysis['metrics'] ?? [];
        if ($metrics !== []) {
            $lines[] = '- metrics: ' . self::inline(AuditTerminalProviders::metricList($metrics));
        }

        return [...$lines, ...self::findingBullets($analysis, $findingLimit)];
    }

    /**
     * The optional-provider evidence section of the Markdown report: one
     * block per carried external analysis (in the report's provider-id order
     * — never re-ranked), headed by the overall evidence completeness and its
     * independence from the score, and closed by the pointer to the fuller
     * JSON evidence. Returns an empty list — and the Markdown report stays
     * byte-identical — when the report carries no external analysis (a
     * default native-only audit, or a pre-provider schema 1.0.0 artifact).
     *
     * @param array<string, mixed> $report
     * @return list<string>
     */
    public static function providerAnalysesSection(array $report, int $findingLimit): array
    {
        $analyses = AuditTerminalProviders::externalAnalyses($report);
        if ($analyses === []) {
            return [];
        }
        $lines = ['## ' . self::PROVIDER_SECTION_TITLE, '', ...self::evidenceCompletenessLines($report)];
        foreach ($analyses as $analysis) {
            array_push($lines, '', ...self::analysisBlock($analysis, $findingLimit));
        }
        $lines[] = '';
        $lines[] = self::FULL_EVIDENCE_POINTER;

        return $lines;
    }
}
