<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The catalog of tools that act as a hook, check or CI enforcement point and
 * are not one of the three check kinds of {@see Shell::recognizeCheck()} (no
 * upstream file; the PHP tools of the awesome-php list, see
 * `docs/parity/safeguards.md`). Data only — {@see ToolChecks} turns it into
 * evidence.
 *
 * Entry: `{id, tool, command, wiredBy, configs, packages, actions}`:
 *
 * - `id` — the safeguard the tool belongs to ({@see self::IDS});
 * - `command` — a regex anchored at the start of a candidate invocation (see {@see ShellSegments}), or
 *   `null` for a tool with no command surface of its own (a hosted service, a
 *   package-only mechanism, a PHPStan extension);
 * - `wiredBy` — a named recognizer whose CI reach wires a config that has no
 *   command of its own: `phpstan-analyse` (PHPat is registered in PHPStan) or
 *   `pest-run` (a Pest arch file runs in a Pest run, {@see PestRuns});
 * - `configs` — `{path, format}` with `format` one of `yaml`, `json`,
 *   `executable` (PHP: never evaluated, `unknown`), `marker` (text that
 *   must contain `marker`, a regex, to count as the tool's config) or
 *   `pest-arch` (a test file with `arch()` calls, read by {@see PestArch});
 * - `packages` — a Composer package whose declaration in `require` or
 *   `require-dev` is itself the mechanism (`roave/security-advisories`);
 * - `actions` — regexes on a CI `uses:` value;
 * - `gates` — `false` for a tool with no gate mode (PhpMetrics reports; `php-semver-checker compare` always exits 0;
 *   PHPQA's non-zero exit is off by default): running it in CI is only `configured`.
 *
 * A ZAP GitHub action is report-only unless its step sets `with.fail_action: true`
 * (the walker lists it in `nonGatingUses`).
 *
 * Command regexes accept the documented invocation shapes only: a subcommand
 * that is not the check (`rector init`, `deptrac debug:layer`, `phpbench
 * report`), a package name (`deptrac/deptrac`) and a bare name that is too
 * generic (`sqlmap`) never match.
 */
final class ToolCatalog
{
    /** The safeguard ids the catalog feeds, in panel order. */
    public const IDS = ['architecture-check', 'dependency-check', 'security-check', 'code-quality-check', 'performance-check'];

    /** @var list<array{id: string, tool: string, command: string|null, wiredBy: string|null, configs: list<array{path: string, format: string, marker?: string}>, packages: list<string>, actions: list<string>, gates: bool}>|null */
    private static ?array $tools = null;

    /**
     * @return list<array{id: string, tool: string, command: string|null, wiredBy: string|null, configs: list<array{path: string, format: string, marker?: string}>, packages: list<string>, actions: list<string>, gates: bool}>
     */
    public static function tools(): array
    {
        return self::$tools ??= [
            ...self::architecture(),
            ...self::dependency(),
            ...self::security(),
            ...self::codeQuality(),
            ...self::performance(),
        ];
    }

    /** @return list<array{id: string, tool: string, command: string|null, wiredBy: string|null, configs: list<array{path: string, format: string, marker?: string}>, packages: list<string>, actions: list<string>, gates: bool}> */
    private static function architecture(): array
    {
        $neon = ['phpstan.neon', 'phpstan.neon.dist', 'phpstan.dist.neon'];

        return [
            self::tool('architecture-check', 'deptrac', self::except('deptrac', 'init|debug:\S+|changed-files|list|help|completion'), [
                ['path' => 'deptrac.yaml', 'format' => 'yaml'],
                ['path' => 'deptrac.php', 'format' => 'executable'],
                ['path' => 'depfile.yaml', 'format' => 'yaml'],
                ['path' => 'depfile.yml', 'format' => 'yaml'],
            ]),
            self::tool('architecture-check', 'mago guard', '~' . Shell::MAGO . 'guard' . Shell::WORD_END . '~', [
                ['path' => 'mago.toml', 'format' => 'marker', 'marker' => '~^\s*\[\[?guard[.\]]~m'],
            ]),
            self::tool('architecture-check', 'phpat', null, array_map(
                static fn(string $path): array => ['path' => $path, 'format' => 'marker', 'marker' => '~^[^#\r\n]*(?:phpat\.test|phpat/extension\.neon)|^\s*phpat\s*:~m'],
                $neon,
            ), wiredBy: 'phpstan-analyse'),
            self::tool('architecture-check', 'Pest arch', null, array_map(
                static fn(string $path): array => ['path' => $path, 'format' => 'pest-arch'],
                PestArch::PATHS,
            ), wiredBy: 'pest-run'),
        ];
    }

    /** @return list<array{id: string, tool: string, command: string|null, wiredBy: string|null, configs: list<array{path: string, format: string, marker?: string}>, packages: list<string>, actions: list<string>, gates: bool}> */
    private static function dependency(): array
    {
        $composer = '^(?:[\w.-]*/)*composer' . Shell::PHAR . '(?:\s+' . Shell::OPTION . ')*\s+';
        $end = '(?![\w:-])';

        return [
            self::tool('dependency-check', 'composer validate', '~' . $composer . '(?:validate|check-platform-reqs)' . $end . '~'),
            self::tool(
                'dependency-check',
                'composer-normalize',
                '~' . $composer . 'normalize' . $end . '|' . self::word('composer-normalize') . '~',
            ),
            self::tool('dependency-check', 'composer-require-checker', self::except('composer-require-checker', 'list|help|completion'), [
                ['path' => 'composer-require-checker.json', 'format' => 'json'],
            ]),
            self::tool('dependency-check', 'composer-unused', self::except('composer-unused', 'debug:\S+|list|help'), [
                ['path' => 'composer-unused.php', 'format' => 'executable'],
            ]),
            self::tool('dependency-check', 'validate-prefer-lowest', '~' . self::word('validate-prefer-lowest') . '~'),
        ];
    }

    /** @return list<array{id: string, tool: string, command: string|null, wiredBy: string|null, configs: list<array{path: string, format: string, marker?: string}>, packages: list<string>, actions: list<string>, gates: bool}> */
    private static function security(): array
    {
        $composer = '^(?:[\w.-]*/)*composer' . Shell::PHAR . '(?:\s+' . Shell::OPTION . ')*\s+';
        $start = '^(?:[\w.-]*/)*';
        $end = '(?![^\s;&|()"\'`])';

        return [
            self::tool('security-check', 'composer audit', '~' . $composer . 'audit(?![\w:-])~'),
            self::tool('security-check', 'roave/security-advisories', null, packages: ['roave/security-advisories']),
            self::tool('security-check', 'symfony security-checker', null, actions: ['~^symfonycorp/security-checker-action@~']),
            self::tool(
                'security-check',
                'ZAP',
                '~' . $start . '(?:zap-(?:baseline|full-scan|api-scan)\.py|zap\.sh(?=.*\s-(?:cmd|autorun)(?![\w-])))' . $end . '~',
                actions: ['~^zaproxy/action-(?:baseline|full-scan|api-scan|af)@~'],
            ),
            self::tool('security-check', 'sqlmap', '~' . $start . 'sqlmap(?:\.py)?\s+-[A-Za-z-]~'),
        ];
    }

    /** @return list<array{id: string, tool: string, command: string|null, wiredBy: string|null, configs: list<array{path: string, format: string, marker?: string}>, packages: list<string>, actions: list<string>, gates: bool}> */
    private static function codeQuality(): array
    {
        return [
            self::tool('code-quality-check', 'rector', self::except('rector', 'list-rules|init|setup-ci|custom-rule|detect-node|list|help|completion'), [
                ['path' => 'rector.php', 'format' => 'executable'],
                ['path' => 'rector.dist.php', 'format' => 'executable'],
            ]),
            self::tool('code-quality-check', 'phpmetrics', '~' . self::word('phpmetrics') . '~', gates: false),
            self::tool('code-quality-check', 'phpqa', '~' . self::word('phpqa') . '~', [
                ['path' => '.phpqa.yml', 'format' => 'yaml'],
            ], gates: false),
            self::tool('code-quality-check', 'php-semver-checker', self::withSub('php-semver-checker', 'compare'), gates: false),
            self::tool('code-quality-check', 'code climate', self::withSub('codeclimate', 'analy[sz]e'), [
                ['path' => '.codeclimate.yml', 'format' => 'yaml'],
            ]),
            self::tool('code-quality-check', 'scrutinizer', null, [
                ['path' => '.scrutinizer.yml', 'format' => 'yaml'],
            ]),
        ];
    }

    /** @return list<array{id: string, tool: string, command: string|null, wiredBy: string|null, configs: list<array{path: string, format: string, marker?: string}>, packages: list<string>, actions: list<string>, gates: bool}> */
    private static function performance(): array
    {
        return [
            self::tool('performance-check', 'phpbench', self::withSub('phpbench', 'run'), [
                ['path' => 'phpbench.json', 'format' => 'json'],
                ['path' => 'phpbench.json.dist', 'format' => 'json'],
            ]),
            self::tool('performance-check', 'blackfire', self::withSub('blackfire', 'run|curl'), [
                ['path' => '.blackfire.yaml', 'format' => 'yaml'],
            ]),
        ];
    }

    /**
     * @param list<array{path: string, format: string, marker?: string}> $configs
     * @param list<string> $packages
     * @param list<string> $actions
     * @return array{id: string, tool: string, command: string|null, wiredBy: string|null, configs: list<array{path: string, format: string, marker?: string}>, packages: list<string>, actions: list<string>, gates: bool}
     */
    private static function tool(
        string $id,
        string $tool,
        ?string $command,
        array $configs = [],
        ?string $wiredBy = null,
        array $packages = [],
        array $actions = [],
        bool $gates = true,
    ): array {
        return [
            'id' => $id,
            'tool' => $tool,
            'command' => $command,
            'wiredBy' => $wiredBy,
            'configs' => $configs,
            'packages' => $packages,
            'actions' => $actions,
            'gates' => $gates,
        ];
    }

    /** A tool invoked by its bare command word: `vendor/bin/phpmetrics src`. */
    private static function word(string $tool): string
    {
        return Shell::TOOL . $tool . Shell::PHAR . Shell::WORD_END;
    }

    /**
     * A tool whose default command is the check: it matches unless one of the listed
     * subcommands (as a whole token) follows, whatever options, redirects or variables
     * come with it (`vendor/bin/rector src --dry-run 2>&1`).
     */
    private static function except(string $tool, string $subcommands): string
    {
        return '~' . Shell::TOOL . $tool . Shell::PHAR . Shell::WORD_END . '(?!.*(?<=\s)(?:' . $subcommands . ')(?!\S))~';
    }
    /** A tool that checks only through the named subcommand. */
    private static function withSub(string $tool, string $subcommands): string
    {
        return '~' . Shell::TOOL . $tool . Shell::PHAR . Shell::CONSOLE_OPTIONS . '\s+(?:' . $subcommands . ')' . Shell::WORD_END . '~';
    }
}
