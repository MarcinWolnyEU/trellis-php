<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Port of src/safeguards/types.ts (SPEC §5.5, trellis-a97d): internal types
 * for safeguard configuration inspection.
 *
 * Safeguard inspection reads **configuration surfaces only**: it never runs a
 * hook, imports an executable config, or infers that a check passes. The
 * supported surface formats are a small documented set:
 *
 * - the **root `composer.json` manifest** (JSON) — `scripts` entries (string
 *   or array-of-strings commands) with 1-based line locations, plus the
 *   declarative composer-git-hooks `extra.hooks` map;
 * - **CI configurations** — GitHub Actions workflows
 *   (`.github/workflows/*.yml|yaml`), `.gitlab-ci.yml`, `.circleci/config.yml`,
 *   `.travis.yml`, `.semaphore/semaphore.yml` (and its literal
 *   `pipeline_file:` targets) and a Declarative `Jenkinsfile` ({@see CiConfigs}).
 *   The YAML is parsed and a per-provider walker reads the gating `run:` /
 *   `script:` / `commands:` values and `uses:` values; expressions
 *   (`${{ }}`), `rules:`, includes and shell semantics are never evaluated;
 * - **declarative hook configs** — `.pre-commit-config.yaml`, `lefthook.yml`
 *   (and spelling variants), `captainhook.json`, `grumphp.yml` (and variants),
 *   `.husky/` hook files, husky JSON config in a companion `package.json`,
 *   and `git config core.hooksPath <dir>` wiring in manifest scripts;
 * - **Claude Code agent hooks** — the `hooks` map of `.claude/settings.json`;
 * - **budgets** — coverage / file-size JSON budget files, the `.jscpd.json`
 *   duplication budget (or a `phpcpd` run), Infection MSI minimums
 *   (plain-JSON config), and inline coverage minimums on check commands
 *   (`pest --coverage --min=N`, `infection --min-msi=N`);
 * - the **tool catalog** ({@see ToolCatalog}) — config files, composer
 *   scripts, CI steps and CI actions of architecture, dependency, security,
 *   code-quality and performance tools.
 *
 * Anything outside this set (arbitrary shell programs, executable PHP/JS
 * config, runner scripts) is explicitly unverified: it can produce an
 * `unknown` evidence level or a note, never a verified claim.
 *
 * Shapes (plain arrays; internal unless noted):
 *
 * - ScriptEntry `{name: string, body: string, line: int, commands: list<string>}`
 *   — one `scripts` entry; `commands` holds the composer command list (a
 *   string script is a one-element list) and `body` is the commands joined
 *   with ` && `; `line` is the 1-based line of the `"name":` key.
 * - ManifestModel `{path, scripts, gitHooksConfig: bool, installedDirs: list<string>, requires: array<string, int>, parseError?: string}`
 *   — `requires` maps each `require` / `require-dev` package to the 1-based line of its key.
 * - CompanionManifest `{path: 'package.json', huskyConfig: bool, jscpdConfig: bool, prepare?: string}`.
 * - WorkflowCommand `{text: string, line: int}`; WorkflowModel `{path, commands, uses: list<string>}`
 *   (every CI provider is parsed into this model).
 * - CiConfig `{path, provider: string, issue?: string, externals: list<string>}` — one per CI file
 *   ({@see SafeguardContext::$ciConfigs}).
 * - SurfaceEvidence `{level: string, locations: list<SafeguardLocation>, notes: list<string>, findings: list<Finding>}`
 *   — evidence one inspector gathered for one safeguard id. `locations`
 *   and `findings` are already in the JSON-boundary shapes of upstream
 *   `src/contract/safeguard.ts` / `finding.ts`.
 */
final class Types
{
    /** Evidence ranks for merging: wired beats configured beats unknown beats absent. */
    public const EVIDENCE_RANK = [
        'absent' => 0,
        'unknown' => 1,
        'configured' => 2,
        'structurally-wired' => 3,
    ];

    /**
     * The empty `absent` surface.
     *
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    public static function absent(): array
    {
        return ['level' => 'absent', 'locations' => [], 'notes' => [], 'findings' => []];
    }

    /**
     * A one-location surface.
     *
     * @param list<string> $notes
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    public static function surface(string $level, string $path, array $notes): array
    {
        return ['level' => $level, 'locations' => [['path' => $path]], 'notes' => $notes, 'findings' => []];
    }

    /**
     * The `unknown` surface of a file that exists but resolves outside the root, where its existence would decide a level
     * (a hook script is committed content only when it is inside the repository), or `null`.
     *
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}|null
     */
    public static function escaped(SafeguardContext $ctx, string $rel, string $what): ?array
    {
        $reason = $ctx->escapeReason($rel);

        return $reason === null ? null : self::surface('unknown', $rel, ["{$what}: '{$rel}' {$reason}, so it is not committed content and is unverified"]);
    }

    /**
     * The `unknown` surface of a file that exists but is not read (outside the root, or too large), or `null` when it is read.
     *
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}|null
     */
    public static function refused(SafeguardContext $ctx, string $rel, string $what): ?array
    {
        $reason = $ctx->refusal($rel);

        return $reason === null ? null : self::surface('unknown', $rel, ["{$what} {$rel} {$reason}, so it is unverified"]);
    }

    /**
     * The `unknown` surface of a file that exists but is not read, or `absent` when there is no such file.
     *
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    public static function absentOrRefused(SafeguardContext $ctx, string $rel, string $what): array
    {
        return self::refused($ctx, $rel, $what) ?? self::absent();
    }

    /**
     * The sum of two `hidden` counts: what the surfaces of an inspector left out, exactly ({@see Bounded}).
     *
     * @param array{matches: int, locations: int, notes: int}|null $total
     * @param array{matches: int, locations: int, notes: int} $more
     * @return array{matches: int, locations: int, notes: int}
     */
    public static function addHidden(?array $total, array $more): array
    {
        return [
            'matches' => ($total['matches'] ?? 0) + $more['matches'],
            'locations' => ($total['locations'] ?? 0) + $more['locations'],
            'notes' => ($total['notes'] ?? 0) + $more['notes'],
        ];
    }
    /**
     * A located (single-line) safeguard location or finding range.
     *
     * @return array{start: array{line: int}, end: array{line: int}}
     */
    public static function lineRange(int $line): array
    {
        return ['start' => ['line' => $line], 'end' => ['line' => $line]];
    }
}
