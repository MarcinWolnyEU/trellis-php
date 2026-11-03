<?php

declare(strict_types=1);

namespace Trellis\Contract;

use Trellis\Contract\Schema\EnumSchema;
use Trellis\Contract\Schema\ObjectSchema;
use Trellis\Contract\Schema\RefinementContext;
use Trellis\Contract\Schema\SchemaCache;
use Trellis\Contract\Schema\Z;

/**
 * Port of src/contract/evidence.ts — the report's evidence area (SPEC §6.6,
 * §16.2).
 *
 * The §6.4 report gains an **additive per-analysis evidence area**: one entry
 * per carried analysis, native or external, each carrying the analysis
 * result — provider identity, one of the five §16.2 states, analysis
 * identity, observed coverage — plus the two report-level declarations that
 * make completeness honest:
 *
 * - `scoring` — the analysis's role in the report's score (§16.5): **scored**
 *   analyses feed the index; **advisory** analyses never do. Score
 *   completeness is computed only from the declared scored inputs, so an
 *   absent, unavailable or incomplete advisory analysis can never flip a
 *   complete native score to partial — and a scored prerequisite's failure
 *   still does.
 * - `metricIds` — the native metric ids the analysis owns. Native evidence
 *   (values, findings) lives in the report's own areas and is never
 *   duplicated per entry; external evidence is namespaced inside its entry
 *   and never owns native metrics (§16.5).
 *
 * The area also carries the **overall evidence completeness** — rolled up
 * from every carried analysis state plus the native metric states — which is
 * an independent quantity from score completeness (§16.2): neither implies
 * the other.
 */
final class Evidence
{
    /** The role one carried analysis plays in the report's score (§16.5). */
    public const SCORING_ROLES = ['scored', 'advisory'];

    /**
     * Analysis states that leave a gap (§16.2): the analysis ran partially
     * (`incomplete`) or could not run at all (`unavailable` / `unsupported`).
     * `complete` and `unrequested` never degrade anything — an unrequested
     * analysis is an explicit absence, not a failed promise.
     */
    private const GAP_STATES = ['incomplete', 'unavailable', 'unsupported'];

    public static function scoringRole(): EnumSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): EnumSchema => Z::enum(self::SCORING_ROLES));
    }

    /**
     * One carried analysis's report entry (§6.6): the analysis result plus the
     * scoring role and native metric ownership declarations. Structural rules
     * beyond the §16.2 state matrix:
     *
     * - native entries own at least one metric id and carry **no measured
     *   output** — native metrics and findings live in the report's own areas,
     *   so the entry is the ownership declaration, never a diverging copy;
     * - external entries own no native metric ids — their namespaced evidence
     *   lives inside the entry.
     */
    public static function reportAnalysis(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => AnalysisResult::analysisResult()
            ->extend([
                'scoring' => self::scoringRole(),
                'metricIds' => Z::array(Primitives::dottedId()),
            ])
            ->superRefine(static function (array $entry, RefinementContext $ctx): void {
                if (!Primitives::isSortedUnique($entry['metricIds'])) {
                    $ctx->addIssue('owned metric ids must be unique and sorted', ['metricIds']);
                }
                if ($entry['provider']['kind'] === 'native') {
                    if (count($entry['metricIds']) === 0) {
                        $ctx->addIssue('a native analysis owns at least one metric id', ['metricIds']);
                    }
                    foreach (['metrics', 'findings', 'cloneEvidence'] as $field) {
                        if (array_key_exists($field, $entry)) {
                            $ctx->addIssue(
                                "native evidence lives in the report's metrics map and findings, never duplicated per entry: \"{$field}\" must be absent",
                                [$field],
                            );
                        }
                    }

                    return;
                }
                if (count($entry['metricIds']) > 0) {
                    $ctx->addIssue(
                        'external evidence is namespaced inside its entry and never owns native metric ids',
                        ['metricIds'],
                    );
                }
            }));
    }

    /**
     * The evidence area (§6.6): the carried analyses — unique, in provider-id
     * order, so the same analyses always serialize identically — plus the
     * overall evidence completeness rolled up from them (and the native metric
     * states; see {@see self::rollUpEvidenceCompleteness()}).
     */
    public static function evidenceArea(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'completeness' => Z::enum(['complete', 'incomplete']),
            'analyses' => Z::array(self::reportAnalysis()),
        ])->superRefine(static function (array $area, RefinementContext $ctx): void {
            /** @var list<string> $ids `analyses` is the parsed array schema's output (a list) */
            $ids = array_map(static fn(array $analysis): string => $analysis['provider']['id'], $area['analyses']);
            if (!Primitives::isSortedUnique($ids)) {
                $ctx->addIssue('analyses must be unique and ordered by provider id', ['analyses']);
            }
        }));
    }

    /**
     * Overall evidence completeness (§16.2, §3.3): `incomplete` when any carried
     * analysis shows a gap (ran partially or could not run) or any native
     * metric is `incomplete`. `unrequested` analyses never degrade it, and it
     * is an independent quantity from score completeness — an incomplete
     * advisory analysis makes the evidence incomplete without touching the
     * score.
     *
     * @param list<array<string, mixed>> $analyses report analyses
     * @param list<array<string, mixed>> $metrics metric values
     * @return 'complete'|'incomplete'
     */
    public static function rollUpEvidenceCompleteness(array $analyses, array $metrics): string
    {
        foreach ($analyses as $analysis) {
            if (in_array($analysis['state'], self::GAP_STATES, true)) {
                return 'incomplete';
            }
        }

        return States::rollUpCompleteness(array_map(static fn(array $metric): string => $metric['state'], $metrics));
    }

    /**
     * Score completeness (§16.5): computed **only from the declared scored
     * inputs** — a scored analysis that shows a gap, or an `incomplete` metric
     * a scored analysis owns. Advisory analyses and the metrics they own never
     * enter it, so an absent or incomplete optional analysis can never flip a
     * complete native score to partial; a scored prerequisite's failure still
     * does.
     *
     * @param list<array<string, mixed>> $analyses report analyses
     * @param array<string, array<string, mixed>> $metrics metric id → metric value
     * @return 'complete'|'incomplete'
     */
    public static function rollUpScoreCompleteness(array $analyses, array $metrics): string
    {
        foreach ($analyses as $analysis) {
            if ($analysis['scoring'] !== 'scored') {
                continue;
            }
            if (in_array($analysis['state'], self::GAP_STATES, true)) {
                return 'incomplete';
            }
            foreach ($analysis['metricIds'] as $id) {
                if (($metrics[$id]['state'] ?? null) === 'incomplete') {
                    return 'incomplete';
                }
            }
        }

        return 'complete';
    }
}
