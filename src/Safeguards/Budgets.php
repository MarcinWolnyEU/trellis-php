<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;

/**
 * Port of src/safeguards/budgets.ts (SPEC §5.5, trellis-a97d): quality-budget
 * inspection — coverage, file-size, and duplication budgets plus the checks
 * that enforce them.
 *
 * Supported budget formats (declarative only):
 *
 * - **coverage** — a JSON budget file (`scripts/coverage-budgets.json` or
 *   `coverage-budgets.json`); failing that, the PHP peers: an Infection
 *   config (`infection.json5`, `infection.json`, `*.dist`) declaring
 *   `minMsi` / `minCoveredMsi` in plain JSON, and inline minimums on the
 *   enforcing command itself (`pest --coverage --min=N`,
 *   `infection --min-msi=N` / `--min-covered-msi=N`) in a composer script or
 *   a CI `run:` step;
 * - **file-size** — a JSON budget file (`scripts/file-size-budgets.json` or
 *   `file-size-budgets.json`);
 * - **duplication** — a `.jscpd.json` config (jscpd supports PHP), a
 *   declarative `jscpd` key in a companion root `package.json`, or — when
 *   neither exists — a composer script or CI step running `phpcpd`.
 *
 * Evidence rules:
 *
 * - a parseable budget surface exists → `configured`;
 * - additionally, an enforcing check reference exists — a composer script or
 *   CI `run:` command naming the budget file (or invoking `jscpd` /
 *   `infection`, which read their config by convention) — and that reference
 *   is CI-reachable → `structurally-wired`;
 * - an unparseable budget file, or an Infection config that is not plain
 *   JSON (JSON5 syntax is unsupported) → `unknown`: configuration that cannot
 *   be read declaratively is never guessed;
 * - PHPUnit's `<coverage>` settings are reporting only (PHPUnit has no
 *   minimum-coverage gate), so `phpunit.xml` is never a coverage budget;
 * - script bodies referencing **missing** local files (check scripts, budget
 *   JSON) produce located broken-reference findings (shared pass over every
 *   manifest script).
 */
final class Budgets
{
    /** Infection's config lookup order. */
    private const INFECTION_CONFIGS = ['infection.json5', 'infection.json', 'infection.json5.dist', 'infection.json.dist'];
    /** The Infection keys that hold a declarative mutation-coverage minimum. */
    private const INFECTION_MINIMUMS = ['minMsi', 'minCoveredMsi'];

    /**
     * Inspect all budget kinds; ids map to their evidence.
     *
     * @return array<string, array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}>
     */
    public static function inspectBudgets(SafeguardContext $ctx): array
    {
        $specs = self::specs();

        return [
            'coverage-budget' => self::inspectCoverage($ctx, $specs['coverage-budget']),
            'file-size-budget' => self::inspectBudget($ctx, $specs['file-size-budget']),
            'duplication-budget' => self::inspectDuplication($ctx, $specs['duplication-budget']),
        ];
    }

    /**
     * Shared broken-reference pass over every manifest script: a script body naming a repo-local file that does not
     * exist is a broken check reference, located at the script's composer.json line. At most
     * {@see Bounded::MAX_FINDINGS} are listed; one more finding counts the rest.
     *
     * @return list<array<string, mixed>>
     */
    public static function findBrokenScriptReferences(SafeguardContext $ctx): array
    {
        $findings = [];
        $more = 0;
        foreach ($ctx->scripts() as $script) {
            $broken = Wiring::brokenPathFindings(
                $ctx,
                ['path' => $ctx->manifestPath(), 'line' => $script['line']],
                $script['body'],
                "script '{$script['name']}'",
                Shell::extractLocalPaths($script['body'], $ctx->installedDirs),
            );
            $room = max(0, Bounded::MAX_FINDINGS - count($findings));
            array_push($findings, ...array_slice($broken, 0, $room));
            $more += max(0, count($broken) - $room);
        }

        return $more > 0 ? [...$findings, Wiring::moreFindings($ctx->manifestPath(), $more)] : $findings;
    }

    /**
     * One budget kind's file surfaces and how its enforcing check is
     * recognized: `enforcedBy(body, budgetPath)` is true when a script/CI
     * command body names the budget file, or (duplication only) invokes the
     * tool that reads the config by convention.
     *
     * @return array<string, array{files: list<string>, enforcedBy: Closure(string, string): bool}>
     */
    private static function specs(): array
    {
        $namesFile = static fn(string $body, string $budgetPath): bool => str_contains($body, $budgetPath);

        return [
            'coverage-budget' => [
                'files' => ['scripts/coverage-budgets.json', 'coverage-budgets.json'],
                'enforcedBy' => $namesFile,
            ],
            'file-size-budget' => [
                'files' => ['scripts/file-size-budgets.json', 'file-size-budgets.json'],
                'enforcedBy' => $namesFile,
            ],
            'duplication-budget' => [
                'files' => ['.jscpd.json'],
                'enforcedBy' => static fn(string $body): bool => Shell::invokesJscpd($body),
            ],
        ];
    }

    /**
     * Why the budget counts as enforced (a CI step runs the check, or a
     * script that does is CI-reachable), or `null`.
     *
     * @param Closure(string, string): bool $enforcedBy
     */
    private static function budgetEnforced(SafeguardContext $ctx, Closure $enforcedBy, string $budgetPath): ?string
    {
        foreach ($ctx->workflows as $workflow) {
            foreach ($workflow['commands'] as $command) {
                if ($enforcedBy($command['text'], $budgetPath)) {
                    return 'a CI workflow invokes the enforcing check';
                }
            }
        }
        $direct = null;
        foreach ($ctx->scripts() as $script) {
            if (Wiring::scriptRuns($script, static fn(string $command): bool => $enforcedBy($command, $budgetPath))) {
                $direct = $script;
                break;
            }
        }
        if ($direct === null) {
            return null;
        }
        // ciReachableScripts computes the full reference closure, so a hit
        // here covers direct and transitive wiring alike.
        $reach = Wiring::ciReachableScripts($ctx);
        if (isset($reach[$direct['name']])) {
            return "script '{$direct['name']}' is reachable from {$reach[$direct['name']]['workflow']}";
        }

        return null;
    }

    /**
     * Inspect one budget kind's JSON file surfaces.
     *
     * @param array{files: list<string>, enforcedBy: Closure(string, string): bool} $spec
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    private static function inspectBudget(SafeguardContext $ctx, array $spec): array
    {
        foreach ($spec['files'] as $rel) {
            $text = $ctx->readText($rel);
            if ($text === null) {
                $refused = Types::refused($ctx, $rel, 'budget file');
                if ($refused !== null) {
                    return $refused;
                }
                continue;
            }
            if (!ConfigText::parseJson($text)['ok']) {
                return Types::surface('unknown', $rel, ["{$rel} is not parseable JSON; the budget is unverified"]);
            }
            $enforced = self::budgetEnforced($ctx, $spec['enforcedBy'], $rel);

            return Types::surface(
                $enforced !== null ? 'structurally-wired' : 'configured',
                $rel,
                [$enforced !== null ? "enforcing check referenced: {$enforced}" : 'no CI-reachable check references the budget'],
            );
        }

        return Types::absent();
    }

    /**
     * The declarative `jscpd` key of a companion package.json is a budget surface too.
     * Without either, a composer script or CI step running `phpcpd` is the duplication
     * surface: configured at the script, wired when CI reaches it or runs it directly.
     *
     * @param array{files: list<string>, enforcedBy: Closure(string, string): bool} $spec
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    private static function inspectDuplication(SafeguardContext $ctx, array $spec): array
    {
        $file = self::inspectBudget($ctx, $spec);
        if ($file['level'] !== 'absent') {
            return $file;
        }
        $refused = $ctx->companion === null ? Types::refused($ctx, Context::COMPANION_MANIFEST_PATH, 'package.json') : null;
        if ($refused !== null) {
            return $refused;
        }
        if (($ctx->companion['jscpdConfig'] ?? false) === true) {
            $enforced = self::budgetEnforced($ctx, $spec['enforcedBy'], Context::COMPANION_MANIFEST_PATH);

            return Types::surface(
                $enforced !== null ? 'structurally-wired' : 'configured',
                Context::COMPANION_MANIFEST_PATH,
                [$enforced !== null ? "enforcing check referenced: {$enforced}" : 'no CI-reachable check invokes jscpd'],
            );
        }

        return Hooks::mergeSurfaces(
            self::commandBudgetSurfaces($ctx, Shell::invokesPhpcpd(...), 'runs phpcpd', 'runs phpcpd'),
        );
    }

    /**
     * A JSON coverage budget file wins; otherwise the PHP surfaces (Infection
     * config minimums, inline command minimums) merge, highest evidence first.
     *
     * @param array{files: list<string>, enforcedBy: Closure(string, string): bool} $spec
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    private static function inspectCoverage(SafeguardContext $ctx, array $spec): array
    {
        $json = self::inspectBudget($ctx, $spec);
        if ($json['level'] !== 'absent') {
            return $json;
        }
        $surfaces = self::inlineCoverageMinimums($ctx);
        $infection = self::inspectInfectionConfig($ctx);
        if ($infection !== null) {
            array_unshift($surfaces, $infection);
        }

        return Hooks::mergeSurfaces($surfaces);
    }

    /**
     * Infection config with a declarative MSI minimum; `null` when there is
     * no config or it declares no minimum. JSON5-only syntax is `unknown`.
     *
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}|null
     */
    private static function inspectInfectionConfig(SafeguardContext $ctx): ?array
    {
        foreach (self::INFECTION_CONFIGS as $rel) {
            $text = $ctx->readText($rel);
            if ($text === null) {
                $refused = Types::refused($ctx, $rel, 'Infection config');
                if ($refused !== null) {
                    return $refused;
                }
                continue;
            }
            $parsed = ConfigText::parseJson($text);
            if (!$parsed['ok'] || !$parsed['object']) {
                return Types::surface('unknown', $rel, [
                    "{$rel} is not plain JSON (JSON5 syntax is unsupported); any MSI minimums in it are unverified",
                ]);
            }
            /** @var array<string, mixed> $config */
            $config = $parsed['value'];
            $keys = array_values(array_filter(
                self::INFECTION_MINIMUMS,
                static fn(string $key): bool => is_int($config[$key] ?? null) || is_float($config[$key] ?? null),
            ));
            if ($keys === []) {
                return null;
            }
            $enforced = self::budgetEnforced(
                $ctx,
                static fn(string $body): bool => Shell::invokesInfection($body),
                $rel,
            );
            $declares = implode('/', $keys);

            return Types::surface(
                $enforced !== null ? 'structurally-wired' : 'configured',
                $rel,
                [$enforced !== null
                    ? "{$declares} declared; enforcing check referenced: {$enforced}"
                    : "{$declares} declared; no CI-reachable check invokes infection"],
            );
        }

        return null;
    }

    /**
     * Inline coverage minimums on composer scripts (located at the script
     * line; wired when the script is CI-reachable) and on CI `run:` steps
     * (the enforcement point itself → wired).
     *
     * @return list<array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}>
     */
    private static function inlineCoverageMinimums(SafeguardContext $ctx): array
    {
        return self::commandBudgetSurfaces(
            $ctx,
            Shell::hasCoverageMinimum(...),
            'declares an inline coverage minimum',
            'enforces an inline coverage minimum',
        );
    }

    /**
     * A budget enforced by a command itself: a composer script running it (located at
     * the script line; wired when CI-reachable) or a CI step running it (wired).
     *
     * @param Closure(string): bool $matches
     * @return list<array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}>
     */
    private static function commandBudgetSurfaces(
        SafeguardContext $ctx,
        Closure $matches,
        string $scriptVerb,
        string $ciVerb,
    ): array {
        return CommandSurfaces::collect(
            $ctx,
            $matches,
            static fn(array $script, ?array $via): string => $via !== null
                ? "script '{$script['name']}' {$scriptVerb} and is reachable from {$via['workflow']}"
                : "script '{$script['name']}' {$scriptVerb}; " . Wiring::NO_REFERENCE,
            static fn(string $path, int $line): string => "{$path} line {$line} {$ciVerb}",
            'the budget check',
        );
    }
}
