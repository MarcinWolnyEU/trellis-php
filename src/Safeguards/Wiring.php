<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;
use WeakMap;

/**
 * Port of src/safeguards/wiring.ts (SPEC §5.5, trellis-a97d):
 * enforcement-point wiring.
 *
 * A safeguard is `structurally-wired` only when its configuration is
 * verifiably connected to an enforcement point — a CI `run:` step invoking
 * the check, or a composer script chain reachable from one through
 * documented references (`@name`, `composer [run[-script]] name`).
 * Executable runners (`php scripts/check-all.php`, composer PHP callbacks
 * `App\\Check::all`) are opaque: the chain stops at them and their internal
 * behavior stays unverified, so a check reachable *only* through a runner is
 * `configured`, never wired.
 */
final class Wiring
{
    /** What a note says of a script no CI step reaches; {@see CommandSurfaces::unreachedNote()} replaces it when CI reaches the script in a step that does not gate. */
    public const NO_REFERENCE = 'no CI workflow references the script';

    /** @var WeakMap<SafeguardContext, array<string, array{workflow: string, chain: list<string>, depth: int}>>|null */
    private static ?WeakMap $reachCache = null;
    /** @var WeakMap<SafeguardContext, array<string, array{workflow: string, chain: list<string>, depth: int}>>|null */
    private static ?WeakMap $weakReachCache = null;

    /** How many scripts of a reach chain a note keeps (the rest is counted). */
    private const CHAIN_TAIL = 4;

    /** The finding kind for broken hook/check references (SPEC §5.5). */
    public const BROKEN_REFERENCE_KIND = 'safeguard.broken-reference';

    /**
     * Every script name a composer script references, across its commands, in order.
     *
     * @param array{name: string, body: string, line: int, commands: list<string>} $script
     * @return list<string>
     */
    public static function scriptReferences(array $script): array
    {
        $names = [];
        foreach ($script['commands'] as $command) {
            array_push($names, ...Shell::extractRunReferences($command));
        }

        return $names;
    }

    /**
     * Scripts reachable from CI `run:` steps via documented references, with
     * the first discovered reach path per script (`Reach` =
     * `{workflow: string, chain: list<string>, depth: int}` — the workflow anchoring the
     * chain, the last {@see self::CHAIN_TAIL} script names from the CI-referenced script to this
     * one (a bounded tail, so a chain of thousands of links costs linear memory) and how many
     * scripts precede this one; `depth` 0 is a direct reference). Direct references seed the set;
     * transitive references follow script commands. Unbounded chains are cycle-safe
     * (each script is visited once). Computed once per context. Look entries up with `isset($reach[$name])`.
     *
     * @return array<string, array{workflow: string, chain: list<string>, depth: int}>
     */
    public static function ciReachableScripts(SafeguardContext $ctx): array
    {
        self::$reachCache ??= new WeakMap();

        return self::$reachCache[$ctx] ??= self::computeReach($ctx, false);
    }

    /**
     * Scripts that CI references only in a step that does not gate: behind a masking `|| true`, or in a command a
     * walker collected as non-gating (`allow_failure`, `continue-on-error`, a manual job, …). Same shape as
     * {@see self::ciReachableScripts()}; a script that CI also reaches in a gating step is in that map, not necessarily here.
     *
     * @return array<string, array{workflow: string, chain: list<string>, depth: int}>
     */
    public static function ciNonGatingReachableScripts(SafeguardContext $ctx): array
    {
        self::$weakReachCache ??= new WeakMap();

        return self::$weakReachCache[$ctx] ??= self::computeReach($ctx, true);
    }

    /** @return array<string, array{workflow: string, chain: list<string>, depth: int}> */
    private static function computeReach(SafeguardContext $ctx, bool $nonGating): array
    {
        $byName = self::scriptsByName($ctx);
        $reach = [];
        $queue = [];
        foreach ($ctx->workflows as $workflow) {
            foreach (self::seedReferences($workflow, $nonGating) as $name) {
                self::visit($byName, $reach, $queue, $name, $workflow['path'], [], 0);
            }
        }
        for ($head = 0; $head < count($queue); $head++) {
            $current = $queue[$head];
            $via = $reach[$current];
            foreach (self::scriptReferences($byName[$current]) as $next) {
                self::visit($byName, $reach, $queue, $next, $via['workflow'], array_slice([...$via['chain'], $current], -self::CHAIN_TAIL), $via['depth'] + 1);
            }
        }

        return $reach;
    }

    /**
     * Mark script `$name` reached (once) and queue it.
     *
     * @param array<string, array{name: string, body: string, line: int, commands: list<string>}> $byName
     * @param array<string, array{workflow: string, chain: list<string>, depth: int}> $reach
     * @param list<string> $queue
     * @param list<string> $chain
     */
    private static function visit(array $byName, array &$reach, array &$queue, string $name, string $workflow, array $chain, int $depth): void
    {
        if (!isset($byName[$name]) || isset($reach[$name])) {
            return;
        }
        $reach[$name] = ['workflow' => $workflow, 'chain' => $chain, 'depth' => $depth];
        $queue[] = $name;
    }

    /**
     * The script names a workflow's commands reference: in its gating commands, or (`$nonGating`) behind a mask
     * and in its non-gating commands.
     *
     * @param array{commands: list<array{text: string, line: int}>, nonGating?: list<array{text: string, line: int, why?: string}>} $workflow
     * @return list<string>
     */
    private static function seedReferences(array $workflow, bool $nonGating): array
    {
        $names = [];
        foreach ($workflow['commands'] as $command) {
            array_push($names, ...($nonGating ? Shell::underMask(static fn(): array => Shell::extractRunReferences($command['text'])) : Shell::extractRunReferences($command['text'])));
        }
        foreach ($nonGating ? ($workflow['nonGating'] ?? []) : [] as $command) {
            array_push($names, ...Shell::extractRunReferences($command['text']), ...Shell::underMask(static fn(): array => Shell::extractRunReferences($command['text'])));
        }

        return $names;
    }

    /**
     * Names of the scripts reachable from `$seeds` (the seeds that exist
     * included) through documented references, in discovery order.
     *
     * @param list<string> $seeds
     * @return list<string>
     */
    public static function reachableFrom(SafeguardContext $ctx, array $seeds): array
    {
        $byName = self::scriptsByName($ctx);
        $seen = [];
        $queue = [];
        foreach ($seeds as $seed) {
            if (isset($byName[$seed]) && !isset($seen[$seed])) {
                $seen[$seed] = true;
                $queue[] = $seed;
            }
        }
        for ($head = 0; $head < count($queue); $head++) {
            foreach (self::scriptReferences($byName[$queue[$head]]) as $next) {
                if (isset($byName[$next]) && !isset($seen[$next])) {
                    $seen[$next] = true;
                    $queue[] = $next;
                }
            }
        }

        return $queue;
    }

    /**
     * Check kinds invoked **directly** by CI `run:` commands (e.g. a bare
     * `vendor/bin/pest` step), as a set keyed by kind.
     *
     * @return array<string, true>
     */
    public static function ciDirectChecks(SafeguardContext $ctx): array
    {
        $kinds = [];
        foreach ($ctx->workflows as $workflow) {
            foreach ($workflow['commands'] as $command) {
                foreach (Shell::recognizeChecks($command['text']) as $kind) {
                    $kinds[$kind] = true;
                }
            }
            foreach ($workflow['uses'] as $uses) {
                $action = CiActions::kindOf($uses);
                if ($action !== null) {
                    $kinds[$action] = true;
                }
            }
        }

        return $kinds;
    }

    /**
     * Where CI `run:` commands (and the actions of {@see CiActions}) invoke a check of `$kind` directly, as
     * `{path, range?}` locations in CI file then line order: at most {@see Bounded::MAX_SURFACES}, `$more` counts the rest.
     *
     * @return list<array{path: string, range?: array{start: array{line: int}, end: array{line: int}}}>
     */
    public static function ciDirectCheckLocations(SafeguardContext $ctx, string $kind, int &$more = 0): array
    {
        $locations = [];
        foreach ($ctx->workflows as $workflow) {
            foreach ($workflow['commands'] as $command) {
                if (in_array($kind, Shell::recognizeChecks($command['text']), true)) {
                    self::keep($locations, ['path' => $workflow['path'], 'range' => Types::lineRange($command['line'])], $more);
                }
            }
            foreach ($workflow['uses'] as $uses) {
                if (CiActions::kindOf($uses) === $kind) {
                    self::keep($locations, ['path' => $workflow['path']], $more);
                }
            }
        }

        return $locations;
    }

    /**
     * Append `$location` unless {@see Bounded::MAX_SURFACES} are kept; the rest are only counted in `$more`.
     *
     * @param list<array{path: string, range?: array{start: array{line: int}, end: array{line: int}}}> $locations
     * @param array{path: string, range?: array{start: array{line: int}, end: array{line: int}}} $location
     */
    private static function keep(array &$locations, array $location, int &$more): void
    {
        if (count($locations) < Bounded::MAX_SURFACES) {
            $locations[] = $location;
        } else {
            $more++;
        }
    }

    /**
     * A note for a result whose CI wiring could not be fully checked: a CI file that was not read (unparseable,
     * over a limit, a Scripted Pipeline) or a construct that was not followed (`include:`, `orbs:`, a local
     * composite action, `@Library`, …) could reach the check. A short fixed pointer — the sources are listed once,
     * in `ci-pipeline` — or `null` when every CI file was read and nothing was left unfollowed.
     */
    public static function unreadCiNote(SafeguardContext $ctx): ?string
    {
        foreach ($ctx->ciConfigs as $file) {
            if (isset($file['issue']) || $file['externals'] !== []) {
                return 'the check may be reached through CI that was not read or not followed; see ci-pipeline';
            }
        }

        return null;
    }

    /**
     * Whether a CI file was not read because of a limit (over the size, command or nesting limits, or the budget of the inspection): the
     * check an `absent` id looks for may be in it, so the level is `unknown`, as on every other limit path. A file that is not parseable,
     * a Scripted Pipeline or a construct that is not followed leaves the note only.
     */
    public static function unreadByLimit(SafeguardContext $ctx): bool
    {
        foreach ($ctx->ciConfigs as $file) {
            if (isset($file['issue']) && CiIssue::isLimit($file['issue'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether any single command of a composer script satisfies `$matcher`. Array scripts are evaluated one
     * command at a time, never as their ` && `-joined body: `["phpunit", "foo || true"]` must not let the
     * second command mask the first.
     *
     * @param array{name: string, body: string, line: int, commands: list<string>} $script
     * @param Closure(string): bool $matcher
     */
    public static function scriptRuns(array $script, Closure $matcher): bool
    {
        foreach ($script['commands'] as $command) {
            if ($matcher($command)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Describe a reach chain for a note (`ci.yml: ci → check:all → lint`); a long chain shows its last links
     * (`ci.yml: … 3998 more → s3998 → s3999 → s4000`).
     *
     * @param array{workflow: string, chain: list<string>, depth?: int} $reach
     */
    public static function describeReach(string $script, array $reach): string
    {
        $hidden = ($reach['depth'] ?? count($reach['chain'])) - count($reach['chain']);
        $links = implode(' → ', [...$reach['chain'], $script]);

        return $reach['workflow'] . ': ' . ($hidden > 0 ? "… {$hidden} more → " : '') . $links;
    }

    /**
     * Findings with the summary findings of {@see self::moreFindings()} taken out: the real ones, and how many references
     * the summaries said are not listed (so a count in a note or a new summary equals what is hidden).
     *
     * @param list<array<string, mixed>> $findings
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    public static function splitFindings(array $findings): array
    {
        $real = [];
        $more = 0;
        foreach ($findings as $finding) {
            if (isset($finding['facts']['notListed'])) {
                $more += (int) $finding['facts']['notListed'];
            } else {
                $real[] = $finding;
            }
        }

        return [$real, $more];
    }

    /**
     * The finding that stands for `$more` broken references that are not listed.
     *
     * @return array{kind: string, path: string, range: array{start: array{line: int}, end: array{line: int}}, summary: string, facts: array{notListed: int}}
     */
    public static function moreFindings(string $path, int $more): array
    {
        return [
            'kind' => self::BROKEN_REFERENCE_KIND,
            'path' => $path,
            'range' => Types::lineRange(1),
            'summary' => "and {$more} more broken references are not listed",
            'facts' => ['notListed' => $more],
        ];
    }

    /**
     * Broken-reference findings for repo-local paths named in `$command` that
     * do not exist below the root. `$origin` locates the reference (path +
     * 1-based line); the summary names the missing target. Deterministic
     * input order is preserved; the caller sorts findings globally.
     *
     * @param array{path: string, line: int} $origin
     * @param list<string> $localPaths
     * @return list<array{kind: string, path: string, range: array{start: array{line: int}, end: array{line: int}}, summary: string, facts: array{reference: string, source: string}}>
     */
    public static function brokenPathFindings(
        SafeguardContext $ctx,
        array $origin,
        string $command,
        string $referencedBy,
        array $localPaths,
    ): array {
        $findings = [];
        foreach ($localPaths as $rel) {
            if ($ctx->pathExists($rel)) {
                continue;
            }
            $findings[] = [
                'kind' => self::BROKEN_REFERENCE_KIND,
                'path' => $origin['path'],
                'range' => Types::lineRange($origin['line']),
                'summary' => "{$referencedBy} references '{$rel}', which does not exist",
                'facts' => ['reference' => $rel, 'source' => $command],
            ];
        }

        return $findings;
    }

    /**
     * Scripts by name; a duplicated key keeps the last entry, like a JSON decode.
     *
     * @return array<string, array{name: string, body: string, line: int, commands: list<string>}>
     */
    private static function scriptsByName(SafeguardContext $ctx): array
    {
        $byName = [];
        foreach ($ctx->scripts() as $script) {
            $byName[$script['name']] = $script;
        }

        return $byName;
    }
}
