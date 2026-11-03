<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Trellis\Support\Path;

/**
 * Port of src/safeguards/context.ts (SPEC §5.5, trellis-a97d): safeguard
 * context loading.
 *
 * Reads the configuration surfaces every inspector shares — the root
 * `composer.json` manifest (peer of upstream's `package.json`), the
 * declarative keys of a companion root `package.json`, and the CI
 * configurations (GitHub Actions workflows, then the other providers of
 * {@see CiConfigs}) — under the documented subset of
 * {@see SafeguardContext}. Parsing is deliberately shallow and total: a
 * malformed manifest or an unusual workflow never throws, it degrades to
 * `parseError` / fewer commands.
 */
final class Context
{
    /** The root composer manifest; owned by the value object this loader builds ({@see SafeguardContext::MANIFEST_PATH}). */
    public const MANIFEST_PATH = SafeguardContext::MANIFEST_PATH;
    /** Companion npm manifest: read only for the declarative `husky` / `jscpd` keys and husky's `prepare` wiring. */
    public const COMPANION_MANIFEST_PATH = 'package.json';
    public const WORKFLOWS_DIR = '.github/workflows';
    /** phive's manifest; its default `tools/` target is dependency-installed. */
    private const PHIVE_MANIFEST = '.phive/phars.xml';

    private const KEY_RE = '~^(\s*)"((?:[^"\\\\]++|\\\\.)*+)"\s*:\s*(.*)$~D';
    /** Possessive, so a string of any length is matched without the backtracking stack that a 10 KB string exhausts. */
    private const STRING_VALUE_RE = '~^"((?:[^"\\\\]++|\\\\.)*+)"$~D';


    /**
     * Parse the root manifest; `null` when absent, `parseError` when malformed.
     *
     * @return array{path: string, scripts: list<array{name: string, body: string, line: int, commands: list<string>}>, gitHooksConfig: bool, installedDirs: list<string>, requires: array<string, int>, parseError?: string}|null
     */
    public static function loadManifest(string $root, ?CiFiles $files = null): ?array
    {
        $raw = ConfigText::readExact($root, self::MANIFEST_PATH);
        if ($raw === null) {
            $reason = ConfigText::refusal($root, self::MANIFEST_PATH);

            return $reason === null ? null : self::unparseableManifest(self::MANIFEST_PATH . ' ' . $reason);
        }
        if (!mb_check_encoding($raw, 'UTF-8')) {
            return self::unparseableManifest(self::MANIFEST_PATH . ' is not valid UTF-8 (composer refuses it too)');
        }
        $parsed = ConfigText::parseJson($raw);
        if (!$parsed['ok']) {
            return self::unparseableManifest($parsed['error']);
        }
        if (!$parsed['object']) {
            return self::unparseableManifest(self::MANIFEST_PATH . ' is not a JSON object');
        }
        /** @var array<string, mixed> $value */
        $value = $parsed['value'];
        $scripts = self::locateScripts($raw, $files); // a script that is over a limit is unread, never a failure of the manifest
        $extra = $value['extra'] ?? null;

        return [
            'path' => self::MANIFEST_PATH,
            'scripts' => $scripts,
            'gitHooksConfig' => is_array($extra) && is_array($extra['hooks'] ?? null),
            'installedDirs' => self::installedDirs($value['config'] ?? null),
            'requires' => self::requires($raw, $value),
        ];
    }

    /**
     * The declarative keys of a parseable root `package.json` (husky v4
     * config, jscpd config, husky's `prepare` install script); `null` when
     * absent, unparseable, or not an object — the companion manifest is a
     * secondary surface and never makes anything `unknown`.
     *
     * @return array{path: string, huskyConfig: bool, jscpdConfig: bool, prepare?: string}|null
     */
    public static function loadCompanionManifest(string $root): ?array
    {
        $raw = ConfigText::readLossy($root, self::COMPANION_MANIFEST_PATH); // npm decodes package.json like Node: a bad byte becomes U+FFFD
        if ($raw === null) {
            return null;
        }
        $parsed = ConfigText::parseJson($raw);
        if (!$parsed['ok'] || !$parsed['object']) {
            return null;
        }
        /** @var array<string, mixed> $value */
        $value = $parsed['value'];
        $companion = [
            'path' => self::COMPANION_MANIFEST_PATH,
            'huskyConfig' => is_array($value['husky'] ?? null),
            'jscpdConfig' => is_array($value['jscpd'] ?? null),
        ];
        $scripts = $value['scripts'] ?? null;
        if (is_array($scripts) && is_string($scripts['prepare'] ?? null)) {
            $companion['prepare'] = $scripts['prepare'];
        }

        return $companion;
    }

    /**
     * Reduce one GitHub Actions workflow to its commands and `uses:` values
     * ({@see GithubWalker}): the parsed YAML is walked, not scanned, and each
     * command gets its line ({@see CiCommands}). Expressions (`${{ }}`) and
     * conditionals are not evaluated. A workflow that is unparseable, not a
     * mapping or over the size limit has no commands and an `issue`.
     *
     * @return array{path: string, issue?: string, commands: list<array{text: string, line: int}>, uses: list<string>, externals: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>}
     */
    public static function extractWorkflowCommands(string $path, string $text, ?CiFiles $files = null, bool $refuse = false): array
    {
        $entry = CiConfigs::parseYamlFile($path, CiConfigs::GITHUB, $text, $files, null, $refuse)['entry'];
        $model = ['path' => $path];
        if (isset($entry['issue'])) {
            $model['issue'] = $entry['issue'];
        }

        $model += ['commands' => $entry['commands'], 'uses' => $entry['uses'], 'externals' => $entry['externals']];

        return $model + CiConfigs::nonGatingOf($entry);
    }

    /**
     * The entry of a workflow file whose name is not a path segment the report can show (a backslash is a directory separator to the
     * code that joins paths, and the contract rejects it): the file is not read, the entry stands at the workflows directory, and its
     * issue says why, so the outcome is `unknown` and the report stays valid. `null` for a name that can be shown.
     *
     * @return array{path: string, issue: string, commands: list<never>, uses: list<never>, externals: list<never>}|null
     */
    public static function unshowableName(string $name): ?array
    {
        if (RepoPaths::valid(self::WORKFLOWS_DIR . '/' . $name)) {
            return null;
        }

        return ['path' => self::WORKFLOWS_DIR, 'issue' => 'not read: the file name cannot be shown as a repository path: ' . RepoPaths::quoted($name), 'commands' => [], 'uses' => [], 'externals' => []];
    }

    /**
     * One workflow file: its model, an issue when it is not read, or `null` when there is no such file.
     *
     * @return array{path: string, issue?: string, commands: list<array{text: string, line: int}>, uses: list<string>, externals: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>}|null
     */
    private static function readWorkflow(string $root, string $rel, CiFiles $files): ?array
    {
        $unshowable = self::unshowableName(substr($rel, strlen(self::WORKFLOWS_DIR) + 1));
        if ($unshowable !== null) {
            return $unshowable;
        }
        $read = $files->read($root, $rel);
        if ($read === null) {
            return null;
        }

        return isset($read['issue'])
            ? ['path' => $rel, 'issue' => $read['issue'], 'commands' => [], 'uses' => [], 'externals' => []]
            : self::extractWorkflowCommands($rel, $read['text'], $files, true);
    }

    /** Why the directory `$dir` must not be read (it is a link to no directory, or resolves outside `$root`), or `null`. */
    private static function unreadDirectory(string $root, string $dir): ?string
    {
        if (is_link($dir) && !file_exists($dir)) {
            return ConfigText::DANGLING;
        }

        return is_dir($dir) && !ConfigText::inside($root, $dir) ? ConfigText::OUTSIDE : null;
    }

    /**
     * Load every workflow under `.github/workflows/` (sorted for determinism).
     *
     * @return list<array{path: string, issue?: string, commands: list<array{text: string, line: int}>, uses: list<string>, externals: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>}>
     */
    public static function loadWorkflows(string $root, ?CiFiles $files = null): array
    {
        $files ??= new CiFiles();
        $dir = Path::join($root, self::WORKFLOWS_DIR);
        $clause = self::unreadDirectory($root, $dir);
        if ($clause !== null) {
            return [['path' => self::WORKFLOWS_DIR, 'issue' => "not read: the directory {$clause}", 'commands' => [], 'uses' => [], 'externals' => []]];
        }
        $names = is_dir($dir) ? @scandir($dir) : false;
        if ($names === false) {
            return [];
        }
        $names = array_values(array_filter(
            $names,
            static fn(string $n): bool => str_ends_with($n, '.yml') || str_ends_with($n, '.yaml'),
        ));
        usort($names, strcmp(...));
        $workflows = [];
        foreach ($names as $name) {
            if (!mb_check_encoding($name, 'UTF-8')) {
                $workflows[] = ['path' => self::WORKFLOWS_DIR . '/' . Bounded::scrubbed($name), 'issue' => 'not read: the file name is not valid UTF-8', 'commands' => [], 'uses' => [], 'externals' => []];
                continue;
            }
            $workflow = self::readWorkflow($root, self::WORKFLOWS_DIR . '/' . $name, $files);
            if ($workflow !== null) {
                $workflows[] = $workflow;
            }
        }

        return ReusableWorkflows::resolve($workflows);
    }

    /** Build the shared context: manifest + companion + workflows + file probes. Never throws. */
    public static function loadSafeguardContext(string $root): SafeguardContext
    {
        $files = new CiFiles();
        $manifest = self::loadManifest($root, $files);
        $installed = $manifest['installedDirs'] ?? self::installedDirs(null);
        if (is_file(Path::join($root, self::PHIVE_MANIFEST)) && !in_array('tools', $installed, true)) {
            $installed[] = 'tools';
        }

        $ci = CiConfigs::load($root, self::loadWorkflows($root, $files), $files);
        // (round 29: after a limit of the work meter, and round 30: after a limit of any kind, every later CI file is a limit (CiFiles::read()), and the
        // YAML budget, which the hook and tool configurations read next share with the CI files, is spent too)
        if ($files->regex->spent()) {
            ConfigText::spendBudget();
        }

        return new SafeguardContext(
            $root,
            $manifest,
            CiConfigs::workflows($ci),
            self::loadCompanionManifest($root),
            $installed,
            CiConfigs::summaries($ci),
        );
    }


    /**
     * Locate the `"scripts"` entries with 1-based lines via a brace-depth scan
     * of the raw text. This is location-preserving on purpose: decoding JSON
     * alone cannot say where a script lives, and broken-reference findings
     * must point at a line. Documented subset: one entry per key line (an
     * array value may span the following lines); a single-line scripts
     * object is unsupported formatting, and the first `"scripts": {` line
     * wins wherever it appears. Braces inside JSON strings do not count.
     *
     * @return list<array{name: string, body: string, line: int, commands: list<string>}>
     */
    public static function locateScripts(string $raw, ?CiFiles $files = null): array
    {
        $lines = ConfigText::lines($raw);
        $start = self::scriptsStart($lines);
        if ($start === null) {
            return [];
        }
        $depth = self::scriptsStartDepth($lines[$start]) ?? 0;
        $entries = [];
        $count = count($lines);
        for ($i = $start + 1; $i < $count; $i++) {
            $last = $i;
            $parsed = $depth === 1 ? self::parseScriptEntry($lines, $i) : null;
            if ($parsed !== null) {
                [$entry, $last] = $parsed;
                if ($entry !== null) {
                    $entries[] = ScriptEntries::readable($entry, $files);
                }
            }
            for ($j = $i; $j <= $last; $j++) {
                $depth += self::braceDelta($lines[$j]);
            }
            $i = $last;
            if ($depth <= 0) {
                break;
            }
        }

        return ScriptEntries::lastKeyWins($entries);
    }

    /**
     * The index of the line that opens the `scripts` object, or `null` when there is none or it is on one line
     * (`{}` — unsupported formatting).
     *
     * @param list<string> $lines
     */
    private static function scriptsStart(array $lines): ?int
    {
        foreach ($lines as $index => $line) {
            $depth = self::scriptsStartDepth($line);
            if ($depth !== null) {
                return $depth > 0 ? $index : null;
            }
        }

        return null;
    }

    /**
     * One `"name": "body"` or `"name": ["cmd", …]` entry starting at line
     * `$index`, with the index of its last line; `null` when the line is not
     * a key line. The entry itself is `null` for non-string values.
     *
     * @param list<string> $lines
     * @return array{0: array{name: string, body: string, line: int, commands: list<string>}|null, 1: int}|null
     */
    private static function parseScriptEntry(array $lines, int $index): ?array
    {
        if (preg_match(self::KEY_RE, $lines[$index], $match) !== 1) {
            return null;
        }
        $name = $match[2];
        $value = $match[3];
        if (str_starts_with($value, '[')) {
            return self::parseArrayEntry($lines, $index, $name, $value);
        }
        $value = rtrim($value, " \t\n\x0B\f\r");
        if (str_ends_with($value, ',')) {
            $value = substr($value, 0, -1);
        }
        $body = preg_match(self::STRING_VALUE_RE, $value, $string) === 1 ? json_decode('"' . $string[1] . '"') : null;
        if (!is_string($body)) {
            return [ScriptEntries::notText($name, $value, $index), $index];
        }

        return [self::entry($name, [$body], $index + 1), $index];
    }

    /**
     * A composer command list, possibly spanning lines until its closing `]`. The bracket scan keeps its state
     * across lines, so an array of n lines costs n, not n squared.
     *
     * @param list<string> $lines
     * @return array{0: array{name: string, body: string, line: int, commands: list<string>}|null, 1: int}
     */
    private static function parseArrayEntry(array $lines, int $index, string $name, string $value): array
    {
        $buffer = $value;
        $last = $index;
        $count = count($lines);
        $state = ['depth' => 0, 'inString' => false, 'skip' => false];
        $end = self::arrayEnd($buffer, 0, $state);
        while ($end === null && $last + 1 < $count) {
            $last++;
            $from = strlen($buffer);
            $buffer .= "\n" . $lines[$last];
            $end = self::arrayEnd($buffer, $from, $state);
        }
        if ($end === null) {
            return [null, $last];
        }
        $commands = json_decode(substr($buffer, 0, $end), true);
        if (!is_array($commands) || !array_is_list($commands) || array_filter($commands, static fn(mixed $c): bool => !is_string($c)) !== []) {
            return [ScriptEntries::notTextEntry($name, $index + 1), $last];
        }

        /** @var list<string> $commands */
        return [self::entry($name, $commands, $index + 1), $last];
    }

    /**
     * @param list<string> $commands
     * @return array{name: string, body: string, line: int, commands: list<string>}
     */
    private static function entry(string $name, array $commands, int $line): array
    {
        return ['name' => $name, 'body' => implode(' && ', $commands), 'line' => $line, 'commands' => $commands];
    }

    /**
     * Offset just past the `]` closing the array that `$text` opens with, scanning from `$from` with the state of the
     * scan so far, or `null` while unclosed.
     *
     * @param array{depth: int, inString: bool, skip: bool} $state
     */
    private static function arrayEnd(string $text, int $from, array &$state): ?int
    {
        $length = strlen($text);
        for ($i = $from; $i < $length; $i++) {
            if ($state['skip']) {
                $state['skip'] = false;
            } elseif ($state['inString']) {
                $state['skip'] = $text[$i] === '\\';
                $state['inString'] = $text[$i] !== '"' || $state['skip'];
            } elseif (self::bracketDepth($text[$i], $state) === 0) {
                return $i + 1;
            }
        }

        return null;
    }

    /**
     * Apply one character outside a string to the scan state; the depth after it (`-1` while the array is still open).
     *
     * @param array{depth: int, inString: bool, skip: bool} $state
     */
    private static function bracketDepth(string $ch, array &$state): int
    {
        if ($ch === '"') {
            $state['inString'] = true;
        } elseif ($ch === '[' || $ch === '{') {
            $state['depth']++;
        } elseif ($ch === ']' || $ch === '}') {
            return --$state['depth'];
        }

        return -1;
    }

    /** Net brace delta of `$text` (`{` minus `}`) outside JSON strings, for the scripts-object scan. */
    private static function braceDelta(string $text): int
    {
        $delta = 0;
        $inString = false;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $ch = $text[$i];
            if ($inString) {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === '"') {
                    $inString = false;
                }
                continue;
            }
            if ($ch === '"') {
                $inString = true;
            } elseif ($ch === '{') {
                $delta++;
            } elseif ($ch === '}') {
                $delta--;
            }
        }

        return $delta;
    }

    /**
     * The packages of the root `require` / `require-dev`: located by the line scan, and for a section the scan could
     * not read (one line, unusual layout) taken from the decoded JSON and located at the line of the section key
     * (line 1 when that is not found either), looked up once per section.
     *
     * @param array<string, mixed> $value the decoded manifest
     * @return array<string, int>
     */
    private static function requires(string $raw, array $value): array
    {
        $requires = self::locateRequires($raw);
        $sectionLines = [];
        foreach (['require', 'require-dev'] as $section) {
            $packages = $value[$section] ?? null;
            foreach (is_array($packages) ? array_keys($packages) : [] as $name) {
                if (is_string($name) && !isset($requires[$name])) {
                    $requires[$name] = $sectionLines[$section] ??= self::sectionLine($raw, $section);
                }
            }
        }

        return $requires;
    }

    /** The 1-based line of the `"$section":` key, or 1. */
    private static function sectionLine(string $raw, string $section): int
    {
        foreach (ConfigText::lines($raw) as $index => $line) {
            if (preg_match(self::KEY_RE, $line, $match) === 1 && $match[2] === $section) {
                return $index + 1;
            }
        }

        return 1;
    }

    /**
     * The 1-based line of every package key inside the root `require` /
     * `require-dev` objects (the first line wins for a package listed in both).
     * Line-based and total, like {@see self::locateScripts()}: a section that is not
     * laid out one key per line is not located, and nothing throws.
     *
     * @return array<string, int>
     */
    public static function locateRequires(string $raw): array
    {
        $requires = [];
        $depth = 0;
        $inSection = false;
        foreach (ConfigText::lines($raw) as $index => $line) {
            $key = preg_match(self::KEY_RE, $line, $match) === 1 ? $match : null;
            $before = $depth;
            $depth += self::braceDelta($line);
            if ($inSection) {
                $inSection = $depth >= 2;
                if ($key !== null && $before === 2 && !isset($requires[$key[2]])) {
                    $requires[$key[2]] = $index + 1;
                }
            } else {
                $inSection = $before === 1 && $depth === 2 && $key !== null && self::isRequireSection($key);
            }
        }

        return $requires;
    }

    /** @param array<int, string> $key a KEY_RE match */
    private static function isRequireSection(array $key): bool
    {
        return in_array($key[2], ['require', 'require-dev'], true) && str_starts_with($key[3], '{');
    }

    /** The brace depth after a `"scripts": {` opening line, or `null` when `$line` isn't one. */
    private static function scriptsStartDepth(string $line): ?int
    {
        if (preg_match(self::KEY_RE, $line, $match) !== 1 || $match[2] !== 'scripts'
            || !str_starts_with($match[3], '{')) {
            return null;
        }

        return self::braceDelta(substr($line, (int) strpos($line, '{')));
    }

    /**
     * Repo-relative directories composer populates (`config.vendor-dir`,
     * `config.bin-dir`, defaults `vendor` / `vendor/bin`) plus `node_modules`.
     * Paths below them are dependency-installed, never committed, and are
     * therefore never verified as local references (SPEC §8: no installed
     * project dependencies).
     *
     * @return list<string>
     */
    private static function installedDirs(mixed $config): array
    {
        $config = is_array($config) ? $config : [];
        $vendor = self::localDir($config['vendor-dir'] ?? null) ?? 'vendor';
        $binSetting = is_string($config['bin-dir'] ?? null)
            ? str_replace('{$vendor-dir}', $vendor, $config['bin-dir'])
            : null;
        $bin = self::localDir($binSetting);
        $dirs = [$vendor];
        if ($bin !== null && $bin !== $vendor && !str_starts_with($bin, $vendor . '/')) {
            $dirs[] = $bin;
        }
        if (!in_array('node_modules', $dirs, true)) {
            $dirs[] = 'node_modules';
        }

        return $dirs;
    }

    /** A literal repo-relative directory setting, normalized; `null` when absent or outside the repo. */
    private static function localDir(mixed $value): ?string
    {
        if (!is_string($value) || $value === '' || str_contains($value, '$') || Path::isAbsolute($value)) {
            return null;
        }
        $dir = Path::normalize($value);

        return $dir === '.' || $dir === '..' || str_starts_with($dir, '../') ? null : $dir;
    }

    /** @return array{path: string, scripts: list<never>, gitHooksConfig: false, installedDirs: list<string>, requires: array<never, never>, parseError: string} */
    private static function unparseableManifest(string $error): array
    {
        return [
            'path' => self::MANIFEST_PATH,
            'scripts' => [],
            'gitHooksConfig' => false,
            'installedDirs' => self::installedDirs(null),
            'requires' => [],
            'parseError' => $error,
        ];
    }
}
