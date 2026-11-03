<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Port of src/safeguards/scripts.ts (SPEC §5.5, trellis-a97d): lint /
 * typecheck / test script inspection.
 *
 * The surface is the root `composer.json` `scripts` map. A script counts for
 * a check kind when its **body** contains a recognizable check invocation
 * (documented in {@see Shell}) — the script *name* is irrelevant, so custom
 * names like `check:lint` qualify through wiring, and named-tool dependency
 * presence (`require-dev: phpstan/phpstan`) never counts on its own.
 *
 * Evidence rules:
 *
 * - no manifest and no direct CI invocation → `absent`; an unparseable manifest → `unknown` for all three;
 * - a matching script exists → `configured`, located at its composer.json line;
 * - the matching script is reachable from a CI `run:` step (directly, or
 *   transitively through documented references), or CI invokes the same
 *   check command itself → `structurally-wired`;
 * - no matching script (or no manifest) but CI invokes the check command
 *   directly → `structurally-wired`, located at every such CI line;
 * - no gating match anywhere, but a script or CI command runs the check
 *   without being able to gate (behind `|| true`, `continue-on-error`,
 *   `allow_failure`, a manual job, an epilogue, …) → `configured`, located at
 *   that line, with a note that it runs but does not gate ({@see CommandSurfaces});
 * - add-on packages (Larastan, Bladestan, Dead Code Detector,
 *   PHPCompatibility) only add a note that dependency presence is not
 *   evidence — the level never changes;
 * - reachability stops at executable runners (`php scripts/check-all.php`,
 *   composer PHP callbacks): their internal behavior is unverified, so a
 *   check reachable only through one stays `configured` with an explanatory
 *   note.
 */
final class Scripts
{
    /** The safeguard id and human label per check kind. */
    public const CHECK_KINDS = [
        ['kind' => Shell::LINT, 'id' => 'lint-script', 'label' => 'lint'],
        ['kind' => Shell::TYPECHECK, 'id' => 'typecheck-script', 'label' => 'typecheck'],
        ['kind' => Shell::TEST, 'id' => 'test-script', 'label' => 'test'],
    ];

    /**
     * Add-on packages per check kind (`[package, label]`): they extend the tool, so presence is a note only.
     * Composer names differ from repository names (`tomasvotruba/bladestan`).
     */
    private const ADD_ONS = [
        Shell::TYPECHECK => [
            ['larastan/larastan', 'Larastan'],
            ['nunomaduro/larastan', 'Larastan'],
            ['tomasvotruba/bladestan', 'Bladestan'],
            ['shipmonk/dead-code-detector', 'Dead Code Detector'],
        ],
        Shell::LINT => [
            ['phpcompatibility/php-compatibility', 'PHPCompatibility'],
        ],
    ];
    /**
     * Inspect one check kind against the shared context.
     *
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    public static function inspectCheckScript(SafeguardContext $ctx, string $kind): array
    {
        $manifest = $ctx->manifest;
        if ($manifest !== null && isset($manifest['parseError'])) {
            return Types::surface('unknown', $manifest['path'], [
                "{$manifest['path']} is unparseable ({$manifest['parseError']})",
            ]);
        }
        $path = $manifest['path'] ?? Context::MANIFEST_PATH;
        $matches = $manifest === null ? [] : array_values(array_filter(
            $manifest['scripts'],
            static fn(array $script): bool => Wiring::scriptRuns($script, static fn(string $command): bool => in_array($kind, Shell::recognizeChecks($command), true)),
        ));
        $evidence = $matches === []
            ? self::inspectWithoutScript($ctx, $kind, $manifest !== null)
            : self::inspectScripts($ctx, $kind, $path, $matches);
        $unread = $manifest === null ? [] : array_values(array_filter(
            $manifest['scripts'],
            static fn(array $script): bool => isset($script['unreadable']),
        ));
        if ($unread !== [] && $evidence['level'] !== 'structurally-wired') {
            return self::unreadableEvidence($path, $kind, $unread);
        }

        return self::withAddOnNotes($evidence, $manifest['requires'] ?? [], $kind, $path);
    }

    /**
     * A check kind whose evidence is not wiring, while the manifest holds a script that was not read: that script may be the
     * check, so the level is `unknown` (never `absent` or `configured`). Located at each unread script, at most 20 of them;
     * the note names the reason, never the text of the script.
     *
     * @param list<array{name: string, line: int, unreadable: string}> $unread
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    private static function unreadableEvidence(string $path, string $kind, array $unread): array
    {
        $shown = array_slice($unread, 0, 20);
        $notes = array_map(
            static fn(array $script): string => "{$path} script '" . mb_strcut($script['name'], 0, 80, 'UTF-8') . "' is not read ({$script['unreadable']}); it may be the {$kind} check",
            $shown,
        );
        if (count($unread) > count($shown)) {
            $notes[] = 'and ' . (count($unread) - count($shown)) . ' more unread scripts';
        }

        return [
            'level' => 'unknown',
            'locations' => array_map(static fn(array $script): array => ['path' => $path, 'range' => Types::lineRange($script['line'])], $shown),
            'notes' => $notes,
            'findings' => [],
        ];
    }

    /**
     * No composer script runs the check. CI invoking it directly is still an enforcement point: wired,
     * located at every such CI line. Otherwise `absent` (with the dependency note when a manifest exists).
     *
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    private static function inspectWithoutScript(SafeguardContext $ctx, string $kind, bool $hasManifest): array
    {
        $more = 0;
        $locations = Wiring::ciDirectCheckLocations($ctx, $kind, $more);
        if ($locations !== []) {
            return [
                'level' => 'structurally-wired',
                'locations' => $locations,
                'notes' => ['CI invokes the check command directly; no composer script names it', ...($more > 0 ? ["and {$more} more CI lines run it"] : [])],
                'findings' => [],
            ];
        }
        $nonGating = self::nonGatingSurfaces($ctx, $kind);
        if ($nonGating['level'] !== 'absent') {
            return $nonGating;
        }
        if (!$hasManifest) {
            return Types::absent();
        }

        return [
            'level' => 'absent',
            'locations' => [],
            'notes' => ['dependency or tool-config presence alone is not evidence'],
            'findings' => [],
        ];
    }

    /**
     * The places the check runs without being able to gate: masked or non-gating commands and non-gating check actions,
     * bounded (what is left out is counted, not lost).
     *
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>, hidden?: array{matches: int, locations: int, notes: int}}
     */
    private static function nonGatingSurfaces(SafeguardContext $ctx, string $kind): array
    {
        $matches = static fn(string $command): bool => in_array($kind, Shell::recognizeChecks($command), true);
        $actions = new Bounded();
        foreach ($ctx->workflows as $workflow) {
            foreach ($workflow['nonGatingUses'] ?? [] as $uses) {
                if (CiActions::kindOf($uses) === $kind) {
                    $actions->add(Types::surface('configured', $workflow['path'], [CommandSurfaces::runsButDoesNotGate($kind, $workflow['path'], "{$uses} is a non-gating step")]));
                }
            }
        }

        return Hooks::mergeSurfaces([...CommandSurfaces::nonGating($ctx, $matches, $kind), ...$actions->all()]);
    }
    /**
     * Scripts whose body is the check: configured at their lines, wired when CI reaches one of them or runs the check itself.
     *
     * @param list<array{name: string, body: string, line: int, commands: list<string>}> $matches
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    private static function inspectScripts(SafeguardContext $ctx, string $kind, string $manifestPath, array $matches): array
    {
        $locations = array_map(
            static fn(array $script): array => ['path' => $manifestPath, 'range' => Types::lineRange($script['line'])],
            $matches,
        );
        $reach = Wiring::ciReachableScripts($ctx);
        foreach ($matches as $script) {
            if (isset($reach[$script['name']])) {
                $note = 'referenced from CI (' . Wiring::describeReach($script['name'], $reach[$script['name']]) . ')';

                return ['level' => 'structurally-wired', 'locations' => $locations, 'notes' => [$note], 'findings' => []];
            }
        }
        if (isset(Wiring::ciDirectChecks($ctx)[$kind])) {
            return [
                'level' => 'structurally-wired',
                'locations' => $locations,
                'notes' => ['CI invokes the same check command directly'],
                'findings' => [],
            ];
        }
        $several = count($matches) > 1;
        $notes = array_map(
            static fn(array $script): string => ($several ? "script '{$script['name']}': " : '') . CommandSurfaces::unreachedNote($ctx, $script['name'], Wiring::NO_REFERENCE),
            $matches,
        );
        $runners = self::runnerScripts($ctx->scripts(), $reach);
        if ($runners !== []) {
            $notes[] = 'CI reaches executable runner(s) ' . implode(', ', $runners) . '; runner behavior is unverified';
        }

        return ['level' => 'configured', 'locations' => $locations, 'notes' => $notes, 'findings' => []];
    }

    /**
     * Add-on packages that extend a check only through the tool itself: a note, never evidence,
     * and never a change to the level.
     *
     * @param array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>} $evidence
     * @param array<string, int> $requires
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    private static function withAddOnNotes(array $evidence, array $requires, string $kind, string $manifestPath): array
    {
        $labels = [];
        foreach (self::ADD_ONS[$kind] ?? [] as [$package, $label]) {
            if (isset($requires[$package]) && !isset($labels[$label])) {
                $labels[$label] = true;
                $evidence['notes'][] = "{$label} ({$package}) is declared in {$manifestPath}; dependency presence alone is not evidence";
            }
        }

        return $evidence;
    }
    /**
     * The CI-reached executable-runner scripts that block transitive wiring (for notes).
     *
     * @param list<array{name: string, body: string, line: int, commands: list<string>}> $scripts
     * @param array<string, array{workflow: string, chain: list<string>}> $reach
     * @return list<string>
     */
    private static function runnerScripts(array $scripts, array $reach): array
    {
        $names = [];
        foreach ($scripts as $script) {
            if (!isset($reach[$script['name']])) {
                continue;
            }
            foreach ($script['commands'] as $command) {
                if (Shell::isExecutableRunner($command)) {
                    $names[] = $script['name'];
                    break;
                }
            }
        }
        usort($names, strcmp(...));

        return $names;
    }
}
