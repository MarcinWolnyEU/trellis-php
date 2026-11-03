<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Port of src/safeguards/hooks.ts (SPEC §5.5, trellis-a97d): Git pre-commit
 * hook inspection.
 *
 * Supported surfaces, all **configuration only** — a hook is never executed
 * and its shell body is never interpreted:
 *
 * - `git config core.hooksPath <dir>` wiring in a composer script, verified
 *   against a committed `<dir>/pre-commit` file (missing target → located
 *   broken-reference finding; a non-literal or out-of-repo `<dir>` →
 *   `unknown`);
 * - `.husky/pre-commit` (husky v9+), wired when an install script invokes
 *   `husky` — the companion `package.json` `prepare` script, or a composer
 *   install-event script (`post-install-cmd`, …, the composer peer of
 *   npm's `prepare`); a declarative `husky` key in `package.json` (v4)
 *   counts as configuration;
 * - `lefthook.yml` (and spelling variants), wired when a script or CI step
 *   references `lefthook install|run`;
 * - `.pre-commit-config.yaml` (pre-commit framework), wired when CI uses
 *   `pre-commit/action` or any script/CI command references `pre-commit run`;
 * - CaptainHook `captainhook.json`, wired when a script or CI step references
 *   `captainhook install` / `captainhook hook:pre-commit`;
 * - GrumPHP `grumphp.yml` (and `.yaml` / `.dist` variants), wired when a
 *   script or CI step references `grumphp git:init|git:pre-commit`, or a CI step or a CI-reachable script runs
 *   `grumphp run` (a composer script that runs it by hand, and that CI never reaches, is not a git hook);
 * - composer-git-hooks `extra.hooks` in composer.json, wired when a script
 *   or CI step references `cghooks add|update`.
 *
 * Composer plugins that install hooks on `composer install` (GrumPHP,
 * CaptainHook's installer) are dependency presence, never wiring evidence:
 * their configs stay `configured` without an explicit reference.
 *
 * Executable hook configuration (`husky.config.js`, `.huskyrc*`) is
 * unsupported → `unknown`, never guessed. `.git/hooks/` (and `.git/config`)
 * is not committed configuration and is never inspected.
 */
final class Hooks
{
    /** `.husky/pre-commit` hook file (husky v9+ committed hook surface). */
    private const HUSKY_HOOK = '.husky/pre-commit';
    /** Declarative lefthook configs (all spellings). */
    private const LEFTHOOK_CONFIGS = ['lefthook.yml', 'lefthook.yaml', '.lefthook.yml', '.lefthook.yaml'];
    /** pre-commit framework configs. */
    private const PRE_COMMIT_CONFIGS = ['.pre-commit-config.yaml', '.pre-commit-config.yml'];
    /** CaptainHook's default declarative config. */
    private const CAPTAINHOOK_CONFIG = 'captainhook.json';
    /** GrumPHP declarative configs, in GrumPHP's own lookup order. */
    private const GRUMPHP_CONFIGS = ['grumphp.yml', 'grumphp.yaml', 'grumphp.yml.dist', 'grumphp.yaml.dist'];
    /** Executable hook configuration — unsupported, explicitly unverified. */
    private const EXECUTABLE_HOOK_CONFIGS = [
        'husky.config.js',
        'husky.config.cjs',
        '.huskyrc',
        '.huskyrc.js',
        '.huskyrc.json',
    ];
    /**
     * Composer events that run on `composer install` / `update` — the peer of
     * npm's `prepare` lifecycle script.
     */
    public const INSTALL_EVENT_SCRIPTS = [
        'pre-install-cmd',
        'post-install-cmd',
        'pre-update-cmd',
        'post-update-cmd',
        'pre-autoload-dump',
        'post-autoload-dump',
    ];

    private const HOOKS_PATH_RE = '~\bgit\s+config\s+core\.hooksPath\s+(\S+)~';
    private const HUSKY_INSTALL_RE = '~\bhusky\b~';
    private const LEFTHOOK_RE = '~\blefthook\s+(?:install|run)\b~';
    private const PRE_COMMIT_RUN_RE = '~\bpre-commit\s+run\b~';
    /** The pre-commit framework's GitHub Action (a recognized CI enforcement point). */
    public const PRE_COMMIT_ACTION_RE = '~^pre-commit/action@~';
    private const CAPTAINHOOK_RE = '~\bcaptainhook(?:\.phar)?\s+(?:install|hook:pre-commit)(?![\w:-])~';
    /** A hook runner at a candidate's start, running (not installing) the hooks. */
    private const HOOK_RUNNER_RE = '~^(?:[\w.@/\~-]*/)?(?:grumphp(?:\.phar)?|pre-commit|lefthook)(?:\s+-\S+)*\s+run(?![\w:-])~';
    private const GRUMPHP_RE = '~\bgrumphp(?:\.phar)?\s+(?:git:init|git:pre-commit|run)(?![\w:-])~';
    /** The commands that install or enter the git hook; `run` is only a check, a hook when CI runs it. */
    private const GRUMPHP_HOOK_RE = '~\bgrumphp(?:\.phar)?\s+(?:git:init|git:pre-commit)(?![\w:-])~';
    private const GRUMPHP_RUN_RE = '~\bgrumphp(?:\.phar)?\s+run(?![\w:-])~';
    /** A hook *installer* subcommand: it installs even when its failure is discarded. */
    private const INSTALLER_RE = '~\s(?:install|add|update|git:init)(?![\w:-])~';
    private const CGHOOKS_RE = '~\bcghooks\s+(?:add|update)\b~';

    /**
     * True when `$command` runs a hook runner as a check (`grumphp run`, `pre-commit run`,
     * `lefthook run`, also behind wrappers such as `npx`), at a command position; installing a
     * hook is not a run, and text that merely mentions one is not either.
     */
    public static function runsHooks(string $command): bool
    {
        foreach (Shell::candidates($command) as $candidate) {
            if (preg_match(self::HOOK_RUNNER_RE, $candidate) === 1) {
                return true;
            }
        }

        return false;
    }
    /**
     * Inspect every supported git pre-commit hook surface.
     *
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    public static function inspectGitHooks(SafeguardContext $ctx): array
    {
        $surfaces = [];
        foreach ([
            self::inspectHooksPath($ctx),
            self::inspectHusky($ctx),
            self::inspectYamlHookConfigs($ctx),
            self::inspectCaptainHook($ctx),
            self::inspectGrumPhp($ctx),
            self::inspectComposerGitHooks($ctx),
        ] as $surface) {
            if ($surface !== null) {
                $surfaces[] = $surface;
            }
        }
        foreach (self::EXECUTABLE_HOOK_CONFIGS as $rel) {
            if ($ctx->fileExists($rel)) {
                $surfaces[] = Types::surface('unknown', $rel, [
                    'executable hook configuration is unsupported and unverified',
                ]);
            }
        }

        return self::mergeSurfaces($surfaces);
    }

    /**
     * Merge surfaces: highest rank wins; locations/notes/findings concatenate.
     *
     * @param list<array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}> $surfaces
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    public static function mergeSurfaces(array $surfaces): array
    {
        $present = array_values(array_filter(
            $surfaces,
            static fn(array $s): bool => Types::EVIDENCE_RANK[$s['level']] > 0,
        ));
        if ($present === []) {
            return Types::absent();
        }
        $top = max(array_map(static fn(array $s): int => Types::EVIDENCE_RANK[$s['level']], $present));
        $merged = Types::absent();
        foreach ($present as $surface) {
            if (Types::EVIDENCE_RANK[$surface['level']] === $top) {
                $merged['level'] = $surface['level'];
            }
            array_push($merged['locations'], ...$surface['locations']);
            array_push($merged['notes'], ...$surface['notes']);
            array_push($merged['findings'], ...$surface['findings']);
            if (isset($surface['hidden'])) {
                $merged['hidden'] = Types::addHidden($merged['hidden'] ?? null, $surface['hidden']);
            }
        }

        return $merged;
    }

    /**
     * core.hooksPath wiring: script → committed `<dir>/pre-commit`.
     *
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}|null
     */
    private static function inspectHooksPath(SafeguardContext $ctx): ?array
    {
        $evidence = null;
        foreach ($ctx->scripts() as $script) {
            if (preg_match(self::HOOKS_PATH_RE, $script['body'], $match) === 1) {
                $evidence = self::withHooksPath($ctx, $script, trim($match[1], '"\''), $evidence);
            }
        }

        return $evidence;
    }

    /**
     * The evidence after one script that sets `core.hooksPath` to `$raw`: a value that is not a literal repo-local path
     * is `unknown` (unless something better is known); otherwise the hook file decides ({@see self::hookFileEvidence()}).
     *
     * @param array{name: string, body: string, line: int, commands: list<string>} $script
     * @param array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}|null $evidence
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}|null
     */
    private static function withHooksPath(SafeguardContext $ctx, array $script, string $raw, ?array $evidence): ?array
    {
        $scriptLocation = ['path' => $ctx->manifestPath(), 'range' => Types::lineRange($script['line'])];
        $dir = self::literalHooksDir($raw);
        if ($dir === null) {
            return $evidence ?? [
                'level' => 'unknown',
                'locations' => [$scriptLocation],
                'notes' => ["script '{$script['name']}' wires core.hooksPath to '{$raw}', which is not a literal repo-local path; unverified"],
                'findings' => [],
            ];
        }

        return $dir === '' ? $evidence : self::hookFileEvidence($ctx, $script, $dir, $scriptLocation, $evidence);
    }

    /**
     * The hook file `<dir>/pre-commit` decides: committed inside the repository is wired; a symlink to a place outside it is
     * unverified (not committed content, and never lowers a wired result); missing is configured, with a broken reference.
     *
     * @param array{name: string, body: string, line: int, commands: list<string>} $script
     * @param array<string, mixed> $scriptLocation
     * @param array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}|null $evidence
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    private static function hookFileEvidence(SafeguardContext $ctx, array $script, string $dir, array $scriptLocation, ?array $evidence): array
    {
        $hookRel = $dir === '.' ? 'pre-commit' : "{$dir}/pre-commit";
        $escaped = Types::escaped($ctx, $hookRel, "script '{$script['name']}' wires core.hooksPath to a hook");
        if ($escaped !== null) {
            return $evidence !== null && $evidence['level'] === 'structurally-wired'
                ? $evidence
                : ['level' => 'unknown', 'locations' => [$scriptLocation, ...$escaped['locations']], 'notes' => $escaped['notes'], 'findings' => []];
        }
        if ($ctx->fileExists($hookRel)) {
            return [
                'level' => 'structurally-wired',
                'locations' => [$scriptLocation, ['path' => $hookRel]],
                'notes' => ["script '{$script['name']}' wires core.hooksPath to committed '{$hookRel}'"],
                'findings' => [],
            ];
        }

        return $evidence === null || $evidence['level'] === 'unknown'
            ? [
                'level' => 'configured',
                'locations' => [$scriptLocation],
                'notes' => ["script '{$script['name']}' wires core.hooksPath to '{$dir}' but no hook is committed"],
                'findings' => Wiring::brokenPathFindings($ctx, ['path' => $ctx->manifestPath(), 'line' => $script['line']], $script['body'], "script '{$script['name']}'", [$hookRel]),
            ]
            : $evidence;
    }
    /**
     * The repo-relative hooks dir (`./x/` → `x`), `''` for an empty value, or
     * `null` when the value is not a literal repo-local path (variables,
     * home/absolute paths, `..` traversal).
     */
    private static function literalHooksDir(string $raw): ?string
    {
        if (preg_match('~[$`\\\\]~', $raw) === 1 || str_starts_with($raw, '~') || str_starts_with($raw, '/')
            || preg_match('~^[A-Za-z]:~', $raw) === 1) {
            return null;
        }
        $dir = (string) preg_replace('~^\./~', '', $raw);
        $dir = rtrim($dir, '/');
        if (in_array('..', explode('/', $dir), true)) {
            return null;
        }

        return $dir;
    }

    /**
     * husky: committed `.husky/pre-commit` + install wiring.
     *
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}|null
     */
    private static function inspectHusky(SafeguardContext $ctx): ?array
    {
        $escaped = Types::escaped($ctx, self::HUSKY_HOOK, 'husky hook');
        if ($escaped !== null) {
            return $escaped;
        }
        if ($ctx->fileExists(self::HUSKY_HOOK)) {
            $via = self::huskyInstallWiring($ctx);

            return $via !== null
                ? Types::surface('structurally-wired', self::HUSKY_HOOK, ["husky install wired via {$via}"])
                : Types::surface('configured', self::HUSKY_HOOK, [
                    "no husky install wiring (a 'prepare' script or composer install-event script invoking husky) found"
                    . self::unreadManifestNote($ctx),
                ]);
        }
        $refused = $ctx->companion === null ? Types::refused($ctx, Context::COMPANION_MANIFEST_PATH, 'package.json') : null;
        if ($refused !== null) {
            return $refused;
        }
        if (($ctx->companion['huskyConfig'] ?? false) === true) {
            return Types::surface('configured', Context::COMPANION_MANIFEST_PATH, [
                "declarative 'husky' key in package.json (husky v4 config)",
            ]);
        }

        return null;
    }

    /** What to add to "not found" when `package.json` exists but was not read (too large, or outside the root): that it was not. */
    private static function unreadManifestNote(SafeguardContext $ctx): string
    {
        $why = $ctx->companion === null ? $ctx->refusal(Context::COMPANION_MANIFEST_PATH) : null;

        return $why === null ? '' : '; ' . Context::COMPANION_MANIFEST_PATH . " {$why}, so its 'prepare' script was not checked";
    }

    /** Where husky's install is wired: package.json `prepare`, or a composer install-event script chain. */
    private static function huskyInstallWiring(SafeguardContext $ctx): ?string
    {
        $prepare = $ctx->companion['prepare'] ?? null;
        if ($prepare !== null && preg_match(self::HUSKY_INSTALL_RE, $prepare) === 1) {
            return "package.json script 'prepare'";
        }
        $byName = [];
        foreach ($ctx->scripts() as $script) {
            $byName[$script['name']] = $script;
        }
        foreach (Wiring::reachableFrom($ctx, self::INSTALL_EVENT_SCRIPTS) as $name) {
            if (preg_match(self::HUSKY_INSTALL_RE, $byName[$name]['body']) === 1) {
                return "{$ctx->manifestPath()} script '{$name}'";
            }
        }

        return null;
    }

    /**
     * lefthook / pre-commit-framework YAML configs (first surface found wins).
     *
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}|null
     */
    private static function inspectYamlHookConfigs(SafeguardContext $ctx): ?array
    {
        return self::inspectLefthook($ctx) ?? self::inspectPreCommitFramework($ctx);
    }

    /**
     * lefthook YAML config (declarative; wired via a `lefthook install|run` reference).
     *
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}|null
     */
    private static function inspectLefthook(SafeguardContext $ctx): ?array
    {
        [$rel, $stop] = self::yamlConfig($ctx, self::LEFTHOOK_CONFIGS, 'lefthook config');

        return $rel === null ? $stop : self::referencedSurface(
            $ctx,
            $rel,
            self::LEFTHOOK_RE,
            'lefthook install/run referenced from ',
            'no lefthook install/run reference found in scripts or CI',
        );
    }

    /**
     * The first of `$candidates` that exists, as `[path, null]` when it can be read and is a YAML collection, or
     * `[null, surface]` when the inspection must stop there (not read, or not parseable), or `[null, null]` when none exists.
     *
     * @param list<string> $candidates
     * @return array{0: string|null, 1: array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}|null}
     */
    private static function yamlConfig(SafeguardContext $ctx, array $candidates, string $what): array
    {
        foreach ($candidates as $rel) {
            $text = $ctx->readText($rel);
            if ($text === null) {
                $refused = Types::refused($ctx, $rel, $what);
                if ($refused !== null) {
                    return [null, $refused];
                }
                continue;
            }
            $error = ConfigText::yamlMapError($text);

            return $error === null ? [$rel, null] : [null, Types::surface('unknown', $rel, ["{$what} is not parseable YAML: {$error}"])];
        }

        return [null, null];
    }
    /**
     * pre-commit framework config (wired via `pre-commit/action` or `pre-commit run`).
     *
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}|null
     */
    private static function inspectPreCommitFramework(SafeguardContext $ctx): ?array
    {
        [$rel, $stop] = self::yamlConfig($ctx, self::PRE_COMMIT_CONFIGS, 'pre-commit config');
        if ($rel === null) {
            return $stop;
        }
        $wiredNote = self::preCommitWiredNote($ctx);

        return Types::surface(
            $wiredNote !== null ? 'structurally-wired' : 'configured',
            $rel,
            [$wiredNote ?? self::notGatingNote($ctx, self::PRE_COMMIT_RUN_RE, 'pre-commit run referenced from ') ?? "no pre-commit/action step or 'pre-commit run' reference found"],
        );
    }
    /**
     * CaptainHook JSON config (wired via `captainhook install` / `hook:pre-commit`).
     *
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}|null
     */
    private static function inspectCaptainHook(SafeguardContext $ctx): ?array
    {
        $text = $ctx->readText(self::CAPTAINHOOK_CONFIG);
        if ($text === null) {
            return Types::refused($ctx, self::CAPTAINHOOK_CONFIG, 'captainhook config');
        }
        $parsed = ConfigText::parseJson($text);
        if (!$parsed['ok'] || !$parsed['object']) {
            $why = $parsed['ok'] ? 'document is not an object' : $parsed['error'];

            return Types::surface('unknown', self::CAPTAINHOOK_CONFIG, [
                "captainhook config is not parseable JSON: {$why}",
            ]);
        }

        return self::referencedSurface(
            $ctx,
            self::CAPTAINHOOK_CONFIG,
            self::CAPTAINHOOK_RE,
            'captainhook install/hook referenced from ',
            'no captainhook install/hook reference found in scripts or CI (plugin auto-install is dependency presence)',
        );
    }

    /**
     * GrumPHP YAML config (wired via `grumphp git:init|git:pre-commit|run`).
     *
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}|null
     */
    private static function inspectGrumPhp(SafeguardContext $ctx): ?array
    {
        [$rel, $stop] = self::yamlConfig($ctx, self::GRUMPHP_CONFIGS, 'grumphp config');

        return $rel === null ? $stop : self::referencedSurface(
            $ctx,
            $rel,
            self::GRUMPHP_RE,
            'grumphp git:init/run referenced from ',
            'no grumphp git:init/run reference found in scripts or CI (plugin auto-install is dependency presence)',
            self::referencedAnywhere($ctx, self::GRUMPHP_HOOK_RE) ?? self::referencedFromCi($ctx, self::GRUMPHP_RUN_RE),
            true,
        );
    }
    /**
     * composer-git-hooks `extra.hooks` (declarative; wired via `cghooks add|update`).
     *
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}|null
     */
    private static function inspectComposerGitHooks(SafeguardContext $ctx): ?array
    {
        if (($ctx->manifest['gitHooksConfig'] ?? false) !== true) {
            return null;
        }
        $surface = self::referencedSurface(
            $ctx,
            $ctx->manifestPath(),
            self::CGHOOKS_RE,
            'cghooks add/update referenced from ',
            'no cghooks add/update reference found in scripts or CI',
        );
        array_unshift($surface['notes'], "declarative 'extra.hooks' in composer.json (composer-git-hooks config)");

        return $surface;
    }

    /**
     * A one-file config surface, wired when `$re` matches a script or CI command.
     *
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    private static function referencedSurface(
        SafeguardContext $ctx,
        string $path,
        string $re,
        string $wiredPrefix,
        string $unwiredNote,
        ?string $via = null,
        bool $decided = false,
    ): array {
        $via = $decided ? $via : self::referencedAnywhere($ctx, $re);

        return Types::surface(
            $via !== null ? 'structurally-wired' : 'configured',
            $path,
            [$via !== null ? $wiredPrefix . $via : (self::notGatingNote($ctx, $re, $wiredPrefix) ?? $unwiredNote)],
        );
    }

    /** Why the pre-commit config is wired (a gating `pre-commit/action` step or `pre-commit run`), or `null`. */
    private static function preCommitWiredNote(SafeguardContext $ctx): ?string
    {
        foreach ($ctx->workflows as $workflow) {
            foreach ($workflow['uses'] as $uses) {
                if (preg_match(self::PRE_COMMIT_ACTION_RE, $uses) === 1) {
                    return 'a CI workflow uses pre-commit/action';
                }
            }
        }
        $via = self::referencedAnywhere($ctx, self::PRE_COMMIT_RUN_RE);

        return $via !== null ? "pre-commit run referenced from {$via}" : null;
    }

    /**
     * The note for a hook that is referenced only where it does not gate (behind a masking `|| true`, in a
     * non-gating step, or as a non-gating `pre-commit/action`), or `null` when it is not referenced at all.
     */
    private static function notGatingNote(SafeguardContext $ctx, string $re, string $prefix): ?string
    {
        foreach ($ctx->scripts() as $script) {
            if (Wiring::scriptRuns($script, static fn(string $command): bool => self::runsMasked($re, $command))) {
                return "{$prefix}script '{$script['name']}', but " . MaskReason::phraseAll(array_values(array_filter($script['commands'], static fn(string $command): bool => self::runsMasked($re, $command)))) . ', so it does not gate';
            }
        }
        foreach ($ctx->workflows as $workflow) {
            $note = self::workflowNotGating($workflow, $re, $prefix);
            if ($note !== null) {
                return $note;
            }
        }

        return null;
    }

    /**
     * @param array{path: string, commands: list<array{text: string, line: int}>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>} $workflow
     */
    private static function workflowNotGating(array $workflow, string $re, string $prefix): ?string
    {
        foreach ($workflow['commands'] as $command) {
            if (self::runsMasked($re, $command['text'])) {
                return "{$prefix}{$workflow['path']} line {$command['line']}, but " . MaskReason::phrase($command['text']) . ', so it does not gate';
            }
        }
        foreach ($workflow['nonGating'] ?? [] as $command) {
            if (self::runsAt($re, $command['text']) || self::runsMasked($re, $command['text'])) {
                return "{$prefix}{$workflow['path']} line {$command['line']}, but it runs in a step that does not gate" . (isset($command['why']) ? " ({$command['why']})" : '');
            }
        }

        return self::usesNotGating($workflow, $re);
    }

    /**
     * A non-gating `pre-commit/action` use of the workflow, as a note.
     *
     * @param array{path: string, nonGatingUses?: list<string>} $workflow
     */
    private static function usesNotGating(array $workflow, string $re): ?string
    {
        foreach ($workflow['nonGatingUses'] ?? [] as $uses) {
            if ($re === self::PRE_COMMIT_RUN_RE && preg_match(self::PRE_COMMIT_ACTION_RE, $uses) === 1) {
                return "{$workflow['path']} uses pre-commit/action, but in a step that does not gate";
            }
        }

        return null;
    }

    /** True when `$re` matches a masked candidate of `$command` where the tool word is at the command position. */
    private static function runsMasked(string $re, string $command): bool
    {
        foreach (ShellSegments::maskedCandidates($command) as $candidate) {
            if (self::matchesAtStart($re, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /** Where a CI `run:` command, or a script that CI reaches, matches `$re`, or `null`. */
    private static function referencedFromCi(SafeguardContext $ctx, string $re): ?string
    {
        foreach ($ctx->workflows as $workflow) {
            foreach ($workflow['commands'] as $command) {
                if (self::runsAt($re, $command['text'])) {
                    return "{$workflow['path']} line {$command['line']}";
                }
            }
        }
        $reach = Wiring::ciReachableScripts($ctx);
        foreach ($ctx->scripts() as $script) {
            if (isset($reach[$script['name']]) && Wiring::scriptRuns($script, static fn(string $command): bool => self::runsAt($re, $command))) {
                return "script '{$script['name']}', reached from CI";
            }
        }

        return null;
    }

    /** Where any script body or CI `run:` command matches `$re`, or `null`. */
    private static function referencedAnywhere(SafeguardContext $ctx, string $re): ?string
    {
        foreach ($ctx->scripts() as $script) {
            if (Wiring::scriptRuns($script, static fn(string $command): bool => self::runsAt($re, $command))) {
                return "script '{$script['name']}'";
            }
        }
        foreach ($ctx->workflows as $workflow) {
            foreach ($workflow['commands'] as $command) {
                if (self::runsAt($re, $command['text'])) {
                    return "{$workflow['path']} line {$command['line']}";
                }
            }
        }

        return null;
    }

    /**
     * True when `$re` matches a candidate invocation of `$command` ({@see ShellSegments}) where the tool
     * word is at the command position (after an optional path): `echo lefthook install`,
     * `lefthook install || true` and `npm install -g captainhook` do not reference the hook runner,
     * `npx lefthook install` and `vendor/bin/lefthook install` do.
     */
    private static function runsAt(string $re, string $command): bool
    {
        foreach (ShellSegments::candidates($command) as $candidate) {
            if (self::matchesAtStart($re, $candidate)) {
                return true;
            }
        }
        // An installer behind a masking `|| true` still installs the hooks; a runner behind one checks nothing.
        foreach (ShellSegments::maskedCandidates($command) as $candidate) {
            if (preg_match(self::INSTALLER_RE, $candidate) === 1 && self::matchesAtStart($re, $candidate)) {
                return true;
            }
        }

        return false;
    }

    private static function matchesAtStart(string $re, string $candidate): bool
    {
        return preg_match($re, $candidate, $match, PREG_OFFSET_CAPTURE) === 1 && !preg_match('~\s~', substr($candidate, 0, $match[0][1]));
    }
}
