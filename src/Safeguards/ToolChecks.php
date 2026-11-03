<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;

/**
 * Evidence for the tool-catalog safeguards (`architecture-check`,
 * `dependency-check`, `security-check`, `code-quality-check`,
 * `performance-check`; no upstream file; SPEC §5.5).
 *
 * Each catalog tool ({@see ToolCatalog}) contributes surfaces, merged per id
 * with {@see Hooks::mergeSurfaces()} (highest evidence wins):
 *
 * - a parseable **config file** → `configured`, located at the file, and
 *   `structurally-wired` when the tool's command (or the recognizer it is
 *   `wiredBy`) is CI-reached; an unparseable `yaml`/`json` config and an
 *   `executable` PHP config → `unknown` (never evaluated); a `marker` config
 *   without its marker → no surface; a hosted service with no command stays
 *   `configured`;
 * - a **Pest arch test file** ({@see PestArch}) with a live `arch()` call →
 *   `configured`, and `structurally-wired` when a CI-reachable Pest run runs
 *   it ({@see PestRuns}) and one of its calls is credited as a test that runs;
 *   a script's run counts only when nothing hands a composer script arguments;
 * - a **composer script** running the tool → `configured` at its script
 *   line, `structurally-wired` when CI reaches the script (the note names the
 *   chain);
 * - a **CI step** running the tool → `structurally-wired`, located at the CI
 *   file and line; a CI `uses:` matching one of the tool's actions likewise;
 * - a **package** whose declaration is the mechanism (`roave/security-advisories`)
 *   → `configured` at its `composer.json` line, never wired;
 * - an unparseable `composer.json` with no other surface → `unknown`.
 *
 * Dependency presence is otherwise never evidence. The recognizers are
 * independent of {@see Shell::recognizeCheck()}'s one-kind-per-body
 * precedence: `phpunit && deptrac analyse` is both a test and an
 * architecture check.
 */
final class ToolChecks
{
    /** @var array<string, string|null> tool key => where CI reaches the tool (memo) */
    private array $reached = [];
    /** @var array<string, array{workflow: string, chain: list<string>}>|null */
    private ?array $reach = null;

    private function __construct(private readonly SafeguardContext $ctx) {}

    /**
     * Evidence for every catalog safeguard id.
     *
     * @return array<string, array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}>
     */
    public static function inspect(SafeguardContext $ctx): array
    {
        $checks = new self($ctx);
        $surfaces = array_fill_keys(ToolCatalog::IDS, []);
        foreach (ToolCatalog::tools() as $tool) {
            array_push($surfaces[$tool['id']], ...$checks->toolSurfaces($tool));
        }
        $evidence = [];
        foreach ($surfaces as $id => $list) {
            $merged = Hooks::mergeSurfaces($list);
            $evidence[$id] = $merged['level'] === 'absent' ? $checks->manifestIssue() : $merged;
        }

        return $evidence;
    }

    /** True when `$command` invokes any catalog tool that has a command. */
    public static function matchesAnyTool(string $command): bool
    {
        foreach (ToolCatalog::tools() as $tool) {
            if ($tool['command'] !== null && $tool['gates'] && Shell::anyCandidateMatches($tool['command'], $command)) {
                return true;
            }
        }

        return false;
    }

    /** True when a CI `uses:` value is a catalog tool's action. */
    public static function matchesAnyAction(string $uses): bool
    {
        foreach (ToolCatalog::tools() as $tool) {
            foreach ($tool['actions'] as $action) {
                if (preg_match($action, $uses) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * `unknown` at composer.json when the manifest is unparseable (the script and
     * package surfaces could not be read), else `absent`.
     *
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    private function manifestIssue(): array
    {
        $manifest = $this->ctx->manifest;
        if ($manifest === null || !isset($manifest['parseError'])) {
            return Types::absent();
        }

        return Types::surface('unknown', $manifest['path'], ["{$manifest['path']} is unparseable ({$manifest['parseError']})"]);
    }

    /**
     * @param array{id: string, tool: string, command: string|null, wiredBy: string|null, configs: list<array{path: string, format: string, marker?: string}>, packages: list<string>, actions: list<string>, gates: bool} $tool
     * @return list<array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}>
     */
    private function toolSurfaces(array $tool): array
    {
        $surfaces = [];
        foreach ($tool['configs'] as $config) {
            $surface = $this->configSurface($tool, $config);
            if ($surface !== null) {
                $surfaces[] = $surface;
            }
        }
        array_push($surfaces, ...$this->packageSurfaces($tool));
        $matcher = $this->matcher($tool);
        if ($tool['command'] !== null && $matcher !== null) {
            array_push($surfaces, ...$this->commandSurfaces($tool, $matcher));
        }

        return [...$surfaces, ...$this->actionSurfaces($tool)];
    }

    /**
     * @param array{id: string, tool: string, command: string|null, wiredBy: string|null, configs: list<array{path: string, format: string, marker?: string}>, packages: list<string>, actions: list<string>, gates: bool} $tool
     * @param array{path: string, format: string, marker?: string} $config
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}|null
     */
    private function configSurface(array $tool, array $config): ?array
    {
        if ($config['format'] === 'pest-arch') {
            return $this->pestArchSurface($tool, $config['path']);
        }
        $text = $this->ctx->readText($config['path']);
        if ($text === null) {
            return Types::refused($this->ctx, $config['path'], "{$tool['tool']} config");
        }
        $problem = $this->configProblem($text, $config);
        if ($problem === false) {
            return null;
        }
        $name = "{$tool['tool']} config {$config['path']}";
        if ($problem !== null) {
            return Types::surface('unknown', $config['path'], ["{$name} {$problem}; unverified"]);
        }
        $via = $this->reachedVia($tool, $config['path']);
        if ($via !== null && !$tool['gates']) {
            return Types::surface('configured', $config['path'], ["{$name} is reached from CI ({$via}), but {$tool['tool']} has no gate mode, so it does not gate"]);
        }

        return Types::surface(
            $via !== null ? 'structurally-wired' : 'configured',
            $config['path'],
            [$via !== null ? "{$name} is reached from CI ({$via})" : "{$name} exists; no CI-reachable invocation found"],
        );
    }

    /**
     * A Pest arch test file ({@see PestArch}), found by its exact name ({@see ExactPaths}: `tests/archtest.php` is no
     * `tests/ArchTest.php` on a CI runner): no surface without a live `arch()` call; `configured` when no call is credited as
     * one that runs, or no CI-reachable Pest run runs the file ({@see PestRuns}); `structurally-wired` when one does.
     *
     * @param array{id: string, tool: string, command: string|null, wiredBy: string|null, configs: list<array{path: string, format: string, marker?: string}>, packages: list<string>, actions: list<string>, gates: bool} $tool
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}|null
     */
    private function pestArchSurface(array $tool, string $path): ?array
    {
        if (!ExactPaths::listed($this->ctx, $path)) {
            return null;
        }
        $text = $this->ctx->readText($path);

        return $text === null ? Types::refused($this->ctx, $path, "{$tool['tool']} file") : $this->pestArchCalls($tool, $path, $text);
    }

    /**
     * The surface of the Pest arch file `$path` that holds `$text` ({@see self::pestArchSurface()}).
     *
     * @param array{id: string, tool: string, command: string|null, wiredBy: string|null, configs: list<array{path: string, format: string, marker?: string}>, packages: list<string>, actions: list<string>, gates: bool} $tool
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}|null
     */
    private function pestArchCalls(array $tool, string $path, string $text): ?array
    {
        if (preg_match(PestArch::CALL_RE, $text) !== 1) {
            return null;
        }
        $name = "{$tool['tool']} file {$path}";
        if (strlen($text) > PestArch::MAX_BYTES) {
            return Types::surface('unknown', $path, ["{$name} is over " . PestArch::MAX_BYTES . ' bytes, so its arch() calls are not read; unverified']);
        }
        $read = PestArch::read($text);
        if ($read['calls'] === 0) {
            return null;
        }
        $why = $read['why'] ?? PestBoot::problem($this->ctx);
        if ($why !== null) {
            return Types::surface('configured', $path, ["{$name} has arch() calls, but {$why}, so no run of it is credited"]);
        }
        $via = $this->reachedVia($tool, $path);
        if ($via !== null) {
            return Types::surface('structurally-wired', $path, ["{$name} is run by a Pest run that CI reaches ({$via})"]);
        }
        $arguments = PestRuns::scriptArguments($this->ctx);

        return Types::surface('configured', $path, ["{$name} exists; no CI-reachable Pest run of it found"
            . ($arguments === null ? '' : "; {$arguments} hands arguments to a composer script, so no Pest run of a script is credited")]);
    }

    /**
     * Why a config cannot be read declaratively (`string`), `null` when it is a usable
     * config, or `false` when the file is not this tool's config at all (no marker).
     *
     * @param array{path: string, format: string, marker?: string} $config
     */
    private function configProblem(string $text, array $config): string|false|null
    {
        return match ($config['format']) {
            'yaml' => self::yamlProblem($text),
            'json' => self::jsonProblem($text),
            'executable' => 'is executable PHP and is never evaluated',
            default => preg_match($config['marker'] ?? '~(*FAIL)~', $text) === 1 ? null : false,
        };
    }

    private static function yamlProblem(string $text): ?string
    {
        $error = ConfigText::yamlMapError($text);

        return $error === null ? null : "is not parseable YAML: {$error}";
    }

    private static function jsonProblem(string $text): ?string
    {
        $parsed = ConfigText::parseJson($text);

        return $parsed['ok'] && $parsed['object']
            ? null
            : 'is not parseable JSON: ' . ($parsed['ok'] ? 'document is not an object' : $parsed['error']);
    }

    /**
     * Declared packages whose presence is the mechanism.
     *
     * @param array{id: string, tool: string, command: string|null, wiredBy: string|null, configs: list<array{path: string, format: string, marker?: string}>, packages: list<string>, actions: list<string>, gates: bool} $tool
     * @return list<array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}>
     */
    private function packageSurfaces(array $tool): array
    {
        $surfaces = [];
        $requires = $this->ctx->manifest['requires'] ?? [];
        foreach ($tool['packages'] as $package) {
            if (isset($requires[$package])) {
                $surfaces[] = [
                    'level' => 'configured',
                    'locations' => [['path' => $this->ctx->manifestPath(), 'range' => Types::lineRange($requires[$package])]],
                    'notes' => ["{$package} is declared in {$this->ctx->manifestPath()}; its conflict rules apply at dependency resolution and nothing is wired"],
                    'findings' => [],
                ];
            }
        }

        return $surfaces;
    }

    /**
     * Composer scripts and CI steps running the tool.
     *
     * @param array{tool: string, gates: bool} $tool
     * @param Closure(string): bool $matcher
     * @return list<array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}>
     */
    private function commandSurfaces(array $tool, Closure $matcher): array
    {
        $surfaces = $this->commandSurfacesOf($tool['tool'], $matcher);

        return $tool['gates'] ? $surfaces : array_map(static fn(array $surface): array => self::reportOnly($surface, $tool['tool']), $surfaces);
    }

    /**
     * A surface of a tool that has no gate mode: it runs in CI but is only `configured`.
     *
     * @param array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>} $surface
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    private static function reportOnly(array $surface, string $name): array
    {
        $surface['level'] = 'configured';
        $surface['notes'][] = "{$name}: it runs here but has no gate mode, so it does not gate";

        return $surface;
    }

    /**
     * @param Closure(string): bool $matcher
     * @return list<array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}>
     */
    private function commandSurfacesOf(string $name, Closure $matcher): array
    {
        return CommandSurfaces::collect(
            $this->ctx,
            $matcher,
            static fn(array $script, ?array $via): string => $via !== null
                ? "{$name}: script '{$script['name']}' runs it and is reached from CI (" . Wiring::describeReach($script['name'], $via) . ')'
                : "{$name}: script '{$script['name']}' runs it; " . Wiring::NO_REFERENCE,
            static fn(string $path, int $line): string => "{$name}: {$path} line {$line} runs it",
            $name,
        );
    }

    /**
     * CI `uses:` values that are one of the tool's actions.
     *
     * @param array{id: string, tool: string, command: string|null, wiredBy: string|null, configs: list<array{path: string, format: string, marker?: string}>, packages: list<string>, actions: list<string>, gates: bool} $tool
     * @return list<array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}>
     */
    private function actionSurfaces(array $tool): array
    {
        $surfaces = new Bounded();
        foreach ($tool['actions'] as $action) {
            foreach ($this->ctx->workflows as $workflow) {
                foreach ($workflow['uses'] as $uses) {
                    if (preg_match($action, $uses) === 1) {
                        $surfaces->add(Types::surface('structurally-wired', $workflow['path'], ["{$tool['tool']}: {$workflow['path']} uses {$uses}"]));
                    }
                }
                foreach ($workflow['nonGatingUses'] ?? [] as $uses) {
                    if (preg_match($action, $uses) === 1) {
                        $surfaces->add(Types::surface('configured', $workflow['path'], [
                            "{$tool['tool']}: {$workflow['path']} uses {$uses}, which runs in CI but does not gate",
                        ]));
                    }
                }
            }
        }

        return $surfaces->all();
    }

    /**
     * The command recognizer of a tool: its own regex, or the recognizer it is wired by.
     *
     * @param array{id: string, tool: string, command: string|null, wiredBy: string|null, configs: list<array{path: string, format: string, marker?: string}>, packages: list<string>, actions: list<string>, gates: bool} $tool
     * @return Closure(string): bool|null
     */
    private function matcher(array $tool, ?string $configPath = null): ?Closure
    {
        if ($tool['wiredBy'] === 'pest-run') {
            $ctx = $this->ctx;

            return $configPath === null ? null : static fn(string $text): bool => PestRuns::runs($ctx, $text, $configPath);
        }
        if ($tool['wiredBy'] === 'phpstan-analyse') {
            $ctx = $this->ctx;

            return $configPath === null
                ? static fn(string $text): bool => Shell::invokesPhpstanAnalyse($text)
                : static fn(string $text): bool => Shell::invokesPhpstanAnalyse($text, $configPath, static fn(?string $named): bool => PhpstanIncludes::loads($ctx, $named, $configPath));
        }
        $command = $tool['command'];

        return $command === null
            ? null
            : static fn(string $text): bool => Shell::anyCandidateMatches($command, $text);
    }

    /**
     * Where CI reaches the tool (a CI step, or a CI-reachable script), or `null`.
     *
     * @param array{id: string, tool: string, command: string|null, wiredBy: string|null, configs: list<array{path: string, format: string, marker?: string}>, packages: list<string>, actions: list<string>, gates: bool} $tool
     */
    private function reachedVia(array $tool, ?string $configPath = null): ?string
    {
        $key = $tool['tool'] . "\0" . $configPath;
        if (!array_key_exists($key, $this->reached)) {
            $matcher = $this->matcher($tool, $configPath);
            $this->reached[$key] = $matcher === null ? null : $this->findReach($matcher, $tool['wiredBy'] === 'pest-run');
        }

        return $this->reached[$key];
    }

    /**
     * @param Closure(string): bool $matcher
     * @param bool $plainScripts whether a script counts only when nothing hands arguments to a composer script (they may
     *        filter the tests of a Pest run)
     */
    private function findReach(Closure $matcher, bool $plainScripts = false): ?string
    {
        foreach ($this->ctx->workflows as $workflow) {
            foreach ($workflow['commands'] as $command) {
                if ($matcher($command['text'])) {
                    return "{$workflow['path']} line {$command['line']}";
                }
            }
        }
        if ($plainScripts && PestRuns::scriptArguments($this->ctx) !== null) {
            return null;
        }
        $this->reach ??= Wiring::ciReachableScripts($this->ctx);
        foreach ($this->ctx->scripts() as $script) {
            if (Wiring::scriptRuns($script, $matcher) && isset($this->reach[$script['name']])) {
                return Wiring::describeReach($script['name'], $this->reach[$script['name']]);
            }
        }

        return null;
    }
}
