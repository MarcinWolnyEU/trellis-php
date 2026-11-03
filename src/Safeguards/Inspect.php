<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Port of src/safeguards/inspect.ts (SPEC §5.5, trellis-a97d): the
 * safeguard inspection orchestrator.
 *
 * {@see Inspect::inspectSafeguards()} runs every surface inspector over one
 * shared {@see SafeguardContext} and returns the full safeguard panel: one
 * SafeguardResult per supported id (always all fourteen, in fixed id order —
 * `absent` is a stated result, not an omission) plus the broken hook/check
 * reference findings, deterministically sorted. The first eight ids are
 * upstream's panel; the six after them (`ci-pipeline` and the tool-catalog
 * checks of {@see ToolChecks}) are the PHP extension of SPEC §5.5.
 *
 * Safeguards are **not** metrics: the results feed §6.3 of the report and
 * contribute nothing to the sloppiness index in either direction. Passing
 * execution is never inferred — the inspection reads configuration only.
 */
final class Inspect
{
    /** Ids whose evidence does not depend on a CI file being read. */
    private const CI_INDEPENDENT = ['ci-pipeline', 'agent-hooks'];

    /** The safeguard ids always reported, in report order: upstream's eight, then the PHP extension. */
    public const SAFEGUARD_IDS = [
        'pre-commit-hook',
        'agent-hooks',
        'lint-script',
        'typecheck-script',
        'test-script',
        'coverage-budget',
        'file-size-budget',
        'duplication-budget',
        'ci-pipeline',
        'architecture-check',
        'dependency-check',
        'security-check',
        'code-quality-check',
        'performance-check',
    ];

    /**
     * Inspect every supported safeguard surface below `$root`. Reads files
     * only — never executes hooks, imports executable configs, or requires
     * Git. Absent surfaces report `absent`; unsupported constructs report
     * `unknown`.
     *
     * Returns the SafeguardInspection `{results, findings}`:
     * - `results`: one SafeguardResult (upstream `src/contract/safeguard.ts`)
     *   per {@see self::SAFEGUARD_IDS} entry, in that order —
     *   `{id, evidence, locations: list<{path, range?}>, notes?: string}`;
     * - `findings`: broken hook/check references (upstream
     *   `src/contract/finding.ts`) — `{kind, path, range, summary, facts}`,
     *   sorted by (path, line, kind, summary).
     *
     * @return array{results: list<array{id: string, evidence: string, locations: list<array<string, mixed>>, notes?: string}>, findings: list<array<string, mixed>>}
     */
    public static function inspectSafeguards(string $root): array
    {
        ShellMemo::reset();
        ConfigText::resetBudget();
        try {
            return self::inspectContext(Context::loadSafeguardContext($root));
        } finally {
            // (round 30: an inspection leaves the YAML budget unspent, as it found it; a CI file that is a limit of any kind spends it for the rest of
            // the inspection, and a YAML file parsed after the inspection, outside one, was refused)
            ConfigText::resetBudget();
        }
    }

    /**
     * The inspection of a loaded context (the seam the paths are tested through: whatever the context holds, the results show paths the report accepts).
     *
     * @return array{results: list<array{id: string, evidence: string, locations: list<array<string, mixed>>, notes?: string}>, findings: list<array<string, mixed>>}
     */
    public static function inspectContext(SafeguardContext $ctx): array
    {
        $byId = [
            'pre-commit-hook' => Hooks::inspectGitHooks($ctx),
            'agent-hooks' => AgentHooks::inspectAgentHooks($ctx),
            ...Budgets::inspectBudgets($ctx),
            'ci-pipeline' => CiPipeline::inspect($ctx),
            ...ToolChecks::inspect($ctx),
        ];
        foreach (Scripts::CHECK_KINDS as ['kind' => $kind, 'id' => $id]) {
            $byId[$id] = Scripts::inspectCheckScript($ctx, $kind);
        }
        $unreadCi = Wiring::unreadCiNote($ctx);
        $limited = Wiring::unreadByLimit($ctx);
        $results = [];
        $findings = [];
        foreach (self::SAFEGUARD_IDS as $id) {
            $evidence = $byId[$id] ?? null;
            if ($evidence === null) {
                continue;
            }
            $evidence = self::capped(RepoPaths::clean(self::withUnreadCiNote($evidence, $id, $unreadCi, $limited)));
            $result = ['id' => $id, 'evidence' => $evidence['level'], 'locations' => $evidence['locations']];
            if ($evidence['notes'] !== []) {
                $result['notes'] = implode('; ', array_map(Bounded::text(...), $evidence['notes']));
            }
            $results[] = $result;
            array_push($findings, ...$evidence['findings']);
        }
        array_push($findings, ...Budgets::findBrokenScriptReferences($ctx));

        // The one choke point of the report's size: every note and every string of a finding is at most Bounded::MAX_TEXT
        // bytes plus the 36 of the cut marker. A result's `notes` field joins at most Bounded::MAX_NOTES + 3 notes, each cut
        // above: under 90 KB, not 2 KiB.
        return ['results' => $results, 'findings' => Bounded::bound(array_map(static fn(array $finding): array => RepoPaths::finding($finding, Context::MANIFEST_PATH), self::listedFindings($findings)))];
    }

    /**
     * The findings sorted, at most {@see Bounded::MAX_FINDINGS} of them, then one summary that counts every broken reference
     * not listed: the ones the sources left out and the ones cut here.
     *
     * @param list<array<string, mixed>> $findings
     * @return list<array<string, mixed>>
     */
    private static function listedFindings(array $findings): array
    {
        [$real, $notListed] = Wiring::splitFindings($findings);
        usort($real, self::compareFindings(...));
        $notListed += max(0, count($real) - Bounded::MAX_FINDINGS);
        $listed = array_slice($real, 0, Bounded::MAX_FINDINGS);
        if ($notListed > 0) {
            $listed[] = Wiring::moreFindings($listed[0]['path'] ?? Context::MANIFEST_PATH, $notListed);
        }

        return $listed;
    }

    /**
     * A result that is only `configured` — or `absent` — may be wired or satisfied by CI that was not read or not
     * followed: its note says so, naming the sources, and a "no CI workflow references it" statement is narrowed to
     * the CI that was read. The level does not change, except that an `absent` result reads `unknown` when a CI file was not read because
     * of a limit ({@see Wiring::unreadByLimit()}): the check may be in it. (`ci-pipeline` reports unread files itself; agent hooks do not
     * depend on CI; a hook that is not installed (`absent`) is not a CI check, so `pre-commit-hook` is exempt there only.)
     *
     * @param array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>} $evidence
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    private static function withUnreadCiNote(array $evidence, string $id, ?string $note, bool $limited): array
    {
        $applies = in_array($evidence['level'], ['configured', 'absent'], true)
            && !in_array($id, self::CI_INDEPENDENT, true)
            && !($id === 'pre-commit-hook' && $evidence['level'] === 'absent');
        if ($note === null || !$applies) {
            return $evidence;
        }
        $evidence['notes'] = array_map(static fn(string $text): string => (string) preg_replace(
            ['~no CI workflow references the script~', '~no (.+?) reference found in scripts or CI~', '~no pre-commit/action step or \'pre-commit run\' reference found~'],
            ['no CI file that was read references the script', 'no $1 reference found in scripts or the CI that was read', 'no pre-commit/action step or \'pre-commit run\' reference found in the CI that was read'],
            $text,
        ), $evidence['notes']);
        $evidence['notes'][] = $note;
        if ($limited && $evidence['level'] === 'absent') {
            $evidence['level'] = 'unknown';
        }

        return $evidence;
    }

    /**
     * A result lists at most {@see Bounded::MAX_LOCATIONS} locations and {@see Bounded::MAX_NOTES} notes, each note at most
     * {@see Bounded::MAX_TEXT} bytes; a note counts the rest, **exactly**: what the inspectors left out ({@see Bounded},
     * `hidden`) plus what is cut here. The level was computed from everything before this.
     *
     * @param array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>, hidden?: array{matches: int, locations: int, notes: int}} $evidence
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    private static function capped(array $evidence): array
    {
        $hidden = $evidence['hidden'] ?? ['matches' => 0, 'locations' => 0, 'notes' => 0];
        unset($evidence['hidden']);
        $locations = max(0, count($evidence['locations']) - Bounded::MAX_LOCATIONS);
        $notes = max(0, count($evidence['notes']) - Bounded::MAX_NOTES);
        $evidence['locations'] = array_slice($evidence['locations'], 0, Bounded::MAX_LOCATIONS);
        $evidence['notes'] = array_slice($evidence['notes'], 0, Bounded::MAX_NOTES);
        $locations += $hidden['locations'];
        $notes += $hidden['notes'];
        if ($locations > 0) {
            $evidence['notes'][] = "and {$locations} more locations are not listed";
        }
        if ($notes > 0) {
            $evidence['notes'][] = "and {$notes} more notes are not listed";
        }
        if ($hidden['matches'] > 0 && $locations === 0 && $notes === 0) {
            $evidence['notes'][] = "and {$hidden['matches']} more matches are not listed";
        }

        return $evidence;
    }
    /**
     * Deterministic finding order: path, then start line, then kind, then summary.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private static function compareFindings(array $a, array $b): int
    {
        return strcmp($a['path'], $b['path'])
            ?: ($a['range']['start']['line'] <=> $b['range']['start']['line'])
            ?: strcmp($a['kind'], $b['kind'])
            ?: strcmp($a['summary'], $b['summary']);
    }
}
