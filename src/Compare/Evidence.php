<?php

declare(strict_types=1);

namespace Trellis\Compare;

use stdClass;
use Trellis\Contract\Analysis;
use Trellis\Contract\Report;
use Trellis\Contract\Version;
use Trellis\Support\Json;
use Trellis\Support\Num;

/**
 * Port of src/compare/evidence.ts — evidence-basis comparison (SPEC §16.6 —
 * plan `pl-43c5` step 6, trellis-bd0c).
 *
 * Compatibility is evaluated **per measurement** over the recorded analysis
 * identity (§16.2) — never per whole report, and never by assuming a core
 * version alone establishes comparable evidence. Each provider carried on
 * either side gets its own verdict:
 *
 * - **Producer semantics** — provider identity (pinned tool/adapter version,
 *   mode, provider options), the parser that read the inputs, and the
 *   normalized analysis options. A change here is a different measurement:
 *   the provider's evidence is `noncomparable` with a reason per changed
 *   component — never diffed into fictitious improvement/regression or
 *   new/resolved finding churn.
 * - **Scope semantics** — the selected source sets and file paths (never
 *   the content fingerprints). A changed selection is a different analysis
 *   (§16.6 input/config identity): `noncomparable`, never silently trended.
 * - **Content provenance** — the selected files' fingerprints. A revision
 *   change is the *expected input* of a comparison: the evidence still
 *   compares, with an explicit `input-revision-changed` caveat on external
 *   entries so the diff is read as the revision, not a measurement change.
 *
 * Absence is explicit, never a failure: a provider not carried on a side
 * (or carried `unrequested`) reads as `unrequested` there — never as a
 * regression, an `unavailable` failure, or resolved-finding churn. A
 * pre-provider (schema 1.0.0) report carries no analyses at all, so every
 * provider on the other side reads as not carried there.
 *
 * Diffs are computed only for **external** entries carrying measured output
 * (namespaced metrics/findings inside the entry) and only when both sides
 * are `complete` with identical producer and scope semantics — partial or
 * absent evidence is never diffed. Native entries never duplicate the
 * report's own metrics/findings (§6.6): their entry verdict is the
 * recorded-identity view, while their values are diffed by the scored-basis
 * comparison ({@see Compare}), which this evidence verdict never fragments.
 *
 * Shapes (plain arrays, upstream key order):
 *
 * - `EvidenceIssue` — `{code, message}` with `code` one of
 *   {@see self::ISSUE_CODES};
 * - `EvidenceSide` — `{state, scoring}` (`unrequested`/`null` when the report
 *   does not carry the provider);
 * - `EvidenceProviderComparison` — `{providerId, status, baseline, current,
 *   reasons, caveats, metrics?, findings?}` with `status` one of
 *   {@see self::PROVIDER_STATUSES};
 * - `EvidenceComparison` — `{providers}` (sorted by provider id);
 * - `CarriedProducer` — `{provider, analysis}` (the identities that made the
 *   measurement, never the content).
 */
final class Evidence
{
    /** Machine-readable codes for per-measurement evidence facts. */
    public const ISSUE_CODES = [
        'provider-identity',
        'parser-identity',
        'analysis-options',
        'selection',
        'state-gap',
        'not-carried',
        'input-revision-changed',
    ];

    /**
     * What a per-provider comparison concluded:
     *
     * - `comparable` — both sides complete with identical producer/scope
     *   semantics (external entries diffed);
     * - `noncomparable` — carried on both sides, but the recorded basis differs
     *   or a side shows a gap — never diffed;
     * - `unrequested` — not carried (or `unrequested`) on either side;
     * - `absent-on-baseline` / `absent-on-current` — carried on one side only;
     *   the other side reads as unrequested.
     */
    public const PROVIDER_STATUSES = ['comparable', 'noncomparable', 'unrequested', 'absent-on-baseline', 'absent-on-current'];

    /**
     * The producer semantics of a carried entry, or `null` when it recorded no
     * analysis identity.
     *
     * @param array<string, mixed> $entry
     * @return array{provider: array<string, mixed>, analysis: array<string, mixed>}|null
     */
    private static function carriedProducer(array $entry): ?array
    {
        return array_key_exists('analysis', $entry)
            ? ['provider' => $entry['provider'], 'analysis' => $entry['analysis']]
            : null;
    }

    /**
     * A short human label for a provider identity (bounded: no option dumps).
     *
     * @param array<string, mixed> $provider
     */
    private static function providerLabel(array $provider): string
    {
        return "{$provider['id']} {$provider['toolVersion']} (adapter {$provider['adapterVersion']}, mode {$provider['mode']})";
    }

    /**
     * The canonical serialization of one option set (sorted keys, §16.2) —
     * `JSON.stringify(canonicalOptions(options))`.
     */
    private static function optionsLabel(mixed $options): string
    {
        $map = $options instanceof stdClass ? get_object_vars($options) : (array) $options;
        $canonical = array_map(
            static fn(mixed $value): mixed => is_float($value) ? Num::normalize($value) : $value,
            Analysis::canonicalOptions($map),
        );

        return Json::encode(Json::object($canonical));
    }

    /** `JSON.stringify(value)` for comparisons of normalized contract values. */
    private static function json(mixed $value): string
    {
        return Json::encode($value instanceof stdClass ? get_object_vars($value) : $value);
    }

    /**
     * Which producer-semantics components differ between two carried analyses
     * (§16.2): provider identity, parser, or normalized options — one coded
     * reason per changed component, never a whole-report verdict.
     *
     * @param array{provider: array<string, mixed>, analysis: array<string, mixed>} $baseline
     * @param array{provider: array<string, mixed>, analysis: array<string, mixed>} $current
     * @return list<array{code: string, message: string}>
     */
    public static function producerSemanticsDifferences(array $baseline, array $current): array
    {
        $issues = [];
        $before = $baseline['provider'];
        $after = $current['provider'];
        if (self::providerIdentityDiffers($before, $after)) {
            $issues[] = [
                'code' => 'provider-identity',
                'message' => 'provider identity differs (' . self::providerLabel($before) . ' vs '
                    . self::providerLabel($after) . '): the pinned tool or its wiring changed',
            ];
        }
        $parserBefore = $baseline['analysis']['parser'];
        $parserAfter = $current['analysis']['parser'];
        if (self::json($parserBefore) !== self::json($parserAfter)) {
            $issues[] = [
                'code' => 'parser-identity',
                'message' => "parser differs ({$parserBefore['engine']} {$parserBefore['version']} vs "
                    . "{$parserAfter['engine']} {$parserAfter['version']}): the same evidence cannot continue across parsers",
            ];
        }
        $optionsBefore = self::optionsLabel($baseline['analysis']['options'] ?? []);
        $optionsAfter = self::optionsLabel($current['analysis']['options'] ?? []);
        if ($optionsBefore !== $optionsAfter) {
            $issues[] = [
                'code' => 'analysis-options',
                'message' => "normalized analysis options differ ({$optionsBefore} vs {$optionsAfter}): the normalized configuration changed",
            ];
        }

        return $issues;
    }

    /**
     * Whether two provider identities differ in kind, tool or adapter
     * version, mode, or normalized provider options.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private static function providerIdentityDiffers(array $before, array $after): bool
    {
        return $before['kind'] !== $after['kind']
            || $before['toolVersion'] !== $after['toolVersion']
            || $before['adapterVersion'] !== $after['adapterVersion']
            || $before['mode'] !== $after['mode']
            || self::optionsLabel($before['options'] ?? []) !== self::optionsLabel($after['options'] ?? []);
    }

    /**
     * Which scope semantics differ between two selections: the source sets
     * and/or the selected paths (bounded messages).
     *
     * @param array<string, mixed> $baseline analysis identity
     * @param array<string, mixed> $current analysis identity
     * @return list<array{code: string, message: string}>
     */
    private static function selectionDifferences(array $baseline, array $current): array
    {
        $issues = [];
        $setsBefore = array_values($baseline['selection']['sourceSets']);
        $setsAfter = array_values($current['selection']['sourceSets']);
        if (self::json($setsBefore) !== self::json($setsAfter)) {
            $issues[] = [
                'code' => 'selection',
                'message' => 'source sets differ (' . implode(', ', $setsBefore) . ' vs ' . implode(', ', $setsAfter)
                    . '): the analysis selected a different scope',
            ];
        }
        $paths = static fn(array $identity): array => array_map(
            static fn(array $file): string => $file['path'],
            array_values($identity['selection']['files']),
        );
        if (self::json($paths($baseline)) !== self::json($paths($current))) {
            $issues[] = [
                'code' => 'selection',
                'message' => 'selected file sets differ (' . count($baseline['selection']['files']) . ' vs '
                    . count($current['selection']['files']) . ' files): the analysis selected different inputs',
            ];
        }

        return $issues;
    }

    /**
     * The content fingerprints of a selection — provenance, compared separately
     * from scope and producer semantics.
     *
     * @param array<string, mixed> $analysis
     */
    private static function contentFingerprints(array $analysis): string
    {
        return Json::encode(array_map(
            static fn(array $file): array => [$file['path'], $file['fingerprint']],
            array_values($analysis['selection']['files']),
        ));
    }

    /**
     * The carried entries of one report, keyed by provider id.
     *
     * @param array<string, mixed> $report
     * @return array<string, array<string, mixed>>
     */
    private static function carriedByProvider(array $report): array
    {
        $byId = [];
        foreach (Report::carriedAnalyses($report) as $entry) {
            $byId[$entry['provider']['id']] = $entry;
        }

        return $byId;
    }

    /**
     * How one side carries a provider: `absent` (not carried or unrequested), a
     * state `gap`, or `complete` with identity.
     *
     * @param array<string, mixed>|null $entry
     */
    private static function carriedKind(?array $entry): string
    {
        if ($entry === null || $entry['state'] === 'unrequested') {
            return 'absent';
        }
        if ($entry['state'] === 'complete' && array_key_exists('analysis', $entry)) {
            return 'complete';
        }

        return 'gap';
    }

    /**
     * @param array<string, mixed>|null $entry
     * @return array{state: string, scoring: string|null}
     */
    private static function sideOf(?array $entry): array
    {
        return $entry === null
            ? ['state' => 'unrequested', 'scoring' => null]
            : ['state' => $entry['state'], 'scoring' => $entry['scoring']];
    }

    /**
     * The not-carried reason for one side: explicit unrequested absence, never
     * a regression (§16.6).
     *
     * @param array<string, mixed> $report
     * @return array{code: string, message: string}
     */
    private static function notCarriedIssue(string $providerId, string $side, array $report): array
    {
        $preProvider = $report['schemaVersion'] === Version::PRE_PROVIDER_SCHEMA_VERSION;

        return [
            'code' => 'not-carried',
            'message' => $preProvider
                ? "the {$side} report (schema 1.0.0) predates the provider-evidence area: \"{$providerId}\" reads as unrequested there, never as a regression"
                : "the {$side} report does not request \"{$providerId}\": it reads as unrequested, never as a regression or an unavailable failure",
        ];
    }

    /**
     * The state-gap reason for one side: partial or absent evidence is never
     * diffed as churn.
     *
     * @param array<string, mixed> $entry
     * @return array{code: string, message: string}
     */
    private static function stateGapIssue(string $side, array $entry): array
    {
        return [
            'code' => 'state-gap',
            'message' => "the {$side} analysis is {$entry['state']}: partial or absent evidence is never diffed as new/resolved churn",
        ];
    }

    /**
     * The state-gap reason for one side when it carries a gap, else none.
     *
     * @param array<string, mixed>|null $entry
     * @return list<array{code: string, message: string}>
     */
    private static function stateGapIssues(string $side, string $kind, ?array $entry): array
    {
        return $kind === 'gap' && $entry !== null ? [self::stateGapIssue($side, $entry)] : [];
    }

    /**
     * Resolve a provider absent on at least one side: `unrequested` when
     * neither side carries it, else absent on the one side that does not.
     *
     * @param array<string, mixed> $result
     * @param array<string, mixed> $baseline
     * @param array<string, mixed> $current
     * @return array<string, mixed>
     */
    private static function absentResult(
        array $result,
        string $providerId,
        string $baselineKind,
        string $currentKind,
        array $baseline,
        array $current,
    ): array {
        if ($baselineKind === 'absent' && $currentKind === 'absent') {
            $result['status'] = 'unrequested';
        } elseif ($baselineKind === 'absent') {
            $result['status'] = 'absent-on-baseline';
            $result['reasons'][] = self::notCarriedIssue($providerId, 'baseline', $baseline);
        } else {
            $result['status'] = 'absent-on-current';
            $result['reasons'][] = self::notCarriedIssue($providerId, 'current', $current);
        }

        return $result;
    }

    /**
     * Resolve a provider complete on both sides: evaluate the recorded basis,
     * then diff external evidence.
     *
     * @param array<string, mixed> $result
     * @param array<string, mixed> $baselineEntry
     * @param array<string, mixed> $currentEntry
     */
    private static function resolveCompletePair(array &$result, array $baselineEntry, array $currentEntry): void
    {
        $baselineProducer = self::carriedProducer($baselineEntry);
        $currentProducer = self::carriedProducer($currentEntry);
        if ($baselineProducer === null || $currentProducer === null) {
            return; // unreachable: complete entries carry identity
        }
        $basis = [
            ...self::producerSemanticsDifferences($baselineProducer, $currentProducer),
            ...self::selectionDifferences($baselineProducer['analysis'], $currentProducer['analysis']),
        ];
        if ($basis !== []) {
            array_push($result['reasons'], ...$basis);

            return;
        }
        $result['status'] = 'comparable';
        if ($baselineProducer['provider']['kind'] !== 'external') {
            return; // native evidence lives in the report areas
        }
        if (self::contentFingerprints($baselineProducer['analysis']) !== self::contentFingerprints($currentProducer['analysis'])) {
            $result['caveats'][] = [
                'code' => 'input-revision-changed',
                'message' => "the selected files' content fingerprints differ between the runs: the evidence diff reflects the source revision, not a measurement change",
            ];
        }
        $result['metrics'] = Diff::compareMetricValues($baselineEntry['metrics'] ?? [], $currentEntry['metrics'] ?? []);
        $result['findings'] = Diff::compareFindings($baselineEntry['findings'] ?? [], $currentEntry['findings'] ?? []);
    }

    /**
     * @param array<string, mixed> $baseline
     * @param array<string, mixed> $current
     * @param array<string, mixed>|null $baselineEntry
     * @param array<string, mixed>|null $currentEntry
     * @return array<string, mixed>
     */
    private static function compareProvider(
        string $providerId,
        array $baseline,
        array $current,
        ?array $baselineEntry,
        ?array $currentEntry,
    ): array {
        $result = [
            'providerId' => $providerId,
            'status' => 'noncomparable',
            'baseline' => self::sideOf($baselineEntry),
            'current' => self::sideOf($currentEntry),
            'reasons' => [],
            'caveats' => [],
        ];
        $baselineKind = self::carriedKind($baselineEntry);
        $currentKind = self::carriedKind($currentEntry);

        if ($baselineKind === 'absent' || $currentKind === 'absent') {
            return self::absentResult($result, $providerId, $baselineKind, $currentKind, $baseline, $current);
        }
        if ($baselineKind === 'gap' || $currentKind === 'gap') {
            // A state gap on a side: located, never diffed as churn.
            array_push(
                $result['reasons'],
                ...self::stateGapIssues('baseline', $baselineKind, $baselineEntry),
                ...self::stateGapIssues('current', $currentKind, $currentEntry),
            );

            return $result;
        }
        // Both sides are complete with recorded identities: evaluate per basis.
        if ($baselineEntry !== null && $currentEntry !== null) {
            self::resolveCompletePair($result, $baselineEntry, $currentEntry);
        }

        return $result;
    }

    /**
     * Compare the two reports' provider evidence per measurement (see the class
     * docblock): one entry per provider id carried on either side, sorted by
     * id, each with its own status, reasons, caveats and (external, comparable
     * entries only) namespaced metric/finding diffs. Pure: no I/O. The scored
     * basis ({@see Compare}) never consumes this — the two bases are
     * independent.
     *
     * @param array<string, mixed> $baseline
     * @param array<string, mixed> $current
     * @return array{providers: list<array<string, mixed>>}
     */
    public static function compareEvidence(array $baseline, array $current): array
    {
        $baselineById = self::carriedByProvider($baseline);
        $currentById = self::carriedByProvider($current);
        $ids = array_values(array_unique(array_map(
            'strval',
            [...array_keys($baselineById), ...array_keys($currentById)],
        )));
        usort($ids, strcmp(...));

        return [
            'providers' => array_map(
                static fn(string $id): array => self::compareProvider(
                    $id,
                    $baseline,
                    $current,
                    $baselineById[$id] ?? null,
                    $currentById[$id] ?? null,
                ),
                $ids,
            ),
        ];
    }
}
