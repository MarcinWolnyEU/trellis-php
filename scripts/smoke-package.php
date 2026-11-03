<?php

declare(strict_types=1);

namespace Trellis\Scripts;

use RuntimeException;
use Trellis\Contract\Version;

require_once __DIR__ . '/lib/ScriptSupport.php';
require_once __DIR__ . '/../src/Version.php';
require_once __DIR__ . '/../src/Contract/Version.php';

/**
 * Port of scripts/smoke-package.ts — the install/package smoke test
 * (trellis-7203, SPEC §14 release stage).
 *
 * Upstream packs the npm tarball (`bun pm pack`), unpacks it and runs the
 * packed CLI. The Composer peer installs the package the way a consumer
 * does:
 *
 *   1. **Stage** — copy the package's file set (what a commit holds:
 *      `git ls-files --cached --others --exclude-standard`, else the tree
 *      minus `vendor/`, `.git/` and build output) into a temp directory, so
 *      the checkout's own `vendor/` never rides along.
 *   2. **Install** — a temp consumer project requires
 *      `marcinwolnyeu/trellis-php` through a Composer `path` repository over
 *      the staged copy (`symlink: false` — mirrored like a dist install, with
 *      `.gitattributes` `export-ignore` honoured), then
 *      `composer install --prefer-dist`: first with
 *      `COMPOSER_DISABLE_NETWORK=1` (the warm local cache), and — unless
 *      `--offline` — once more with the network when the cache cannot satisfy
 *      the dependencies.
 *   3. **Metadata and assets** — the installed `composer.json` keeps the
 *      `bin/trellis` entry and the runtime requirements, and leaks no dev
 *      tool; every analyzer source the audit path touches is installed, and
 *      `src/Standards/canonical/**` + `src/Standards/manifest.yaml` match the
 *      checkout byte for byte.
 *   4. **Execution** — the consumer's `vendor/bin/trellis` prints this
 *      checkout's version, reads the bundled `guide cleanup`, lists the
 *      bundled `standards` (each canonical file reachable in the installed
 *      package with the manifest's sha256), and audits a corpus fixture into
 *      a valid §6.4 report (schema and analyzer versions of this checkout,
 *      the corpus manifest's expected index).
 *
 * The temp directory is always removed. Composer is the binary that launched
 * the script (`COMPOSER_BINARY`), else `composer` on PATH.
 *
 * CLI:
 *   php scripts/smoke-package.php [--offline]   # exit 0 on success, 1 on failure
 *
 * @phpstan-type SmokeResult array{package: string, version: string, installedFiles: int, network: bool, canonicalFiles: int, fixture: string, analyzerVersion: string, scoreIndex: int|float}
 * @phpstan-type Completed array{code: int, stdout: string, stderr: string}
 */
final class SmokePackage
{
    public const DEFAULT_REPO_ROOT = __DIR__ . '/..';

    /** The Composer package a consumer requires. */
    public const PACKAGE_NAME = 'marcinwolnyeu/trellis-php';

    /** Runtime requirements the analyzer cannot boot without. */
    public const REQUIRED_DEPENDENCIES = ['php', 'ext-mbstring', 'ext-tokenizer', 'nikic/php-parser', 'symfony/console', 'symfony/yaml'];

    /** Development tools that must stay out of the runtime requirements. */
    public const EXCLUDED_DEV_TOOLS = ['friendsofphp/php-cs-fixer', 'icanhazstring/composer-unused', 'pestphp/pest', 'phpstan/phpstan'];

    /** Files the installed package must ship for an audit to run end to end. */
    public const REQUIRED_PATHS = [
        'composer.json',
        'bin/trellis',
        'src/Version.php',
        'src/Cli/Main.php',
        'src/Client/Client.php',
        'src/Audit/Audit.php',
        'src/Audit/Run.php',
        'src/Config/Load.php',
        'src/Contract/Report.php',
        'src/Discovery/Inventory.php',
        'src/Syntax/Inventory.php',
        'src/Metrics/Complexity.php',
        'src/Metrics/Erosion.php',
        'src/Metrics/Duplication.php',
        'src/Metrics/Cycles.php',
        'src/Safeguards/Inspect.php',
        'src/Scoring/Formula.php',
        'src/Report/AuditJson.php',
        'src/Compare/Compare.php',
        'src/Compare/Policy.php',
        'src/Store/Store.php',
        'src/Store/migrations/0002-audit-runs.sql',
        'src/Fleet/Targets.php',
        'src/Guides/Cleanup.php',
        'src/Standards/manifest.yaml',
    ];

    /** The bundled canonical set, relative to a package root. */
    public const CANONICAL_DIR = 'src/Standards/canonical';

    /** The corpus fixture the installed CLI audits (corpus/manifest.json id). */
    public const FIXTURE_ID = 'clean-small';

    /** Directories never staged when Git cannot list the package's file set. */
    public const UNSTAGED_DIRS = ['.git', 'vendor', 'node_modules', 'build', 'coverage', 'test-results', '.phpunit.cache'];

    /**
     * Asserts the installed composer.json keeps the bin entry and the runtime
     * requirements, and leaks no development tool into them.
     */
    public static function verifyInstalledMetadata(string $packageDir): void
    {
        $manifest = ScriptSupport::readJson("{$packageDir}/composer.json");
        $bins = is_array($manifest['bin'] ?? null) ? $manifest['bin'] : [];
        if (!in_array('bin/trellis', $bins, true) || !is_file("{$packageDir}/bin/trellis")) {
            throw new RuntimeException('installed package has no usable bin/trellis entry (got ' . json_encode($bins) . ')');
        }
        $require = is_array($manifest['require'] ?? null) ? $manifest['require'] : [];
        $missing = array_values(array_filter(self::REQUIRED_DEPENDENCIES, static fn(string $dep): bool => !isset($require[$dep])));
        if ($missing !== []) {
            throw new RuntimeException('installed package is missing runtime requirements: ' . implode(', ', $missing));
        }
        $leaked = array_values(array_filter(self::EXCLUDED_DEV_TOOLS, static fn(string $tool): bool => isset($require[$tool])));
        if ($leaked !== []) {
            throw new RuntimeException(
                'installed package leaked development tools into its runtime requirements: ' . implode(', ', $leaked),
            );
        }
    }

    /**
     * Asserts the package ships every analyzer asset the audit path touches,
     * and — given the checkout's canonical directory — every bundled canonical
     * file with identical bytes.
     */
    public static function verifyInstalledAssets(string $packageDir, ?string $canonicalSource = null): void
    {
        $missing = array_values(array_filter(self::REQUIRED_PATHS, static fn(string $path): bool => !is_file("{$packageDir}/{$path}")));
        if ($canonicalSource !== null) {
            foreach (ScriptSupport::walk($canonicalSource, []) as $file) {
                $relative = self::CANONICAL_DIR . '/' . ScriptSupport::relative($canonicalSource, $file);
                $installed = ScriptSupport::readIfExists("{$packageDir}/{$relative}");
                if ($installed !== file_get_contents($file)) {
                    $missing[] = $installed === null ? $relative : "{$relative} (bytes differ)";
                }
            }
        }
        if ($missing !== []) {
            throw new RuntimeException("installed package is missing analyzer assets:\n  " . implode("\n  ", $missing));
        }
    }

    /**
     * Asserts every file `trellis standards --json` lists is reachable in the
     * installed package (`<path>.canon` under the canonical directory) with
     * the manifest's sha256 digest; returns the number of files.
     *
     * @param array<mixed> $standards the decoded `standards --json` document
     */
    public static function verifyBundledStandards(string $packageDir, array $standards): int
    {
        $files = $standards['files'] ?? null;
        if (!is_array($files) || $files === [] || !is_string($standards['version'] ?? null)) {
            throw new RuntimeException('standards --json listed no canonical set');
        }
        $problems = array_values(array_filter(array_map(
            static fn(mixed $entry): ?string => self::standardsProblem($packageDir, is_array($entry) ? $entry : []),
            $files,
        )));
        if ($problems !== []) {
            throw new RuntimeException("bundled canonical set is not reachable from the installed package:\n  " . implode("\n  ", $problems));
        }

        return count($files);
    }

    /**
     * Why one listed canonical file is not reachable with its manifest hash,
     * or null when it is.
     *
     * @param array<mixed> $entry one `files` entry of `standards --json`
     */
    private static function standardsProblem(string $packageDir, array $entry): ?string
    {
        $path = is_string($entry['path'] ?? null) ? $entry['path'] : '?';
        $bytes = ScriptSupport::readIfExists("{$packageDir}/" . self::CANONICAL_DIR . "/{$path}.canon");
        if ($bytes === null) {
            return "{$path}: not installed";
        }
        $hash = 'sha256:' . hash('sha256', $bytes);

        return $hash === ($entry['hash'] ?? null) ? null : "{$path}: hash {$hash} does not match the manifest";
    }

    /**
     * The package's file set relative to `$repoRoot`: what a commit holds
     * (Git's tracked + untracked-but-not-ignored files) when `$repoRoot` is a
     * Git work tree, else every file outside {@see self::UNSTAGED_DIRS}.
     *
     * @return list<string>
     */
    public static function packageFiles(string $repoRoot): array
    {
        $listed = self::run(['git', '-C', $repoRoot, 'ls-files', '-z', '--cached', '--others', '--exclude-standard'], $repoRoot);
        if ($listed !== null && $listed['code'] === 0 && $listed['stdout'] !== '') {
            $files = array_values(array_filter(
                explode("\0", $listed['stdout']),
                static fn(string $path): bool => $path !== '' && is_file("{$repoRoot}/{$path}"),
            ));
        } else {
            $files = [];
            foreach (ScriptSupport::walk($repoRoot, self::UNSTAGED_DIRS) as $file) {
                $files[] = ScriptSupport::relative($repoRoot, $file);
            }
        }
        sort($files, SORT_STRING);

        return $files;
    }

    /** Copy the package's file set into `$stageDir`; returns the file count. */
    public static function stagePackage(string $repoRoot, string $stageDir): int
    {
        $files = self::packageFiles($repoRoot);
        foreach ($files as $relative) {
            $target = "{$stageDir}/{$relative}";
            if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0777, true) && !is_dir(dirname($target))) {
                throw new RuntimeException("cannot create " . dirname($target));
            }
            if (!copy("{$repoRoot}/{$relative}", $target)) {
                throw new RuntimeException("cannot stage {$relative}");
            }
        }

        return count($files);
    }

    /**
     * The consumer project's composer.json: one path repository over the
     * staged package (mirrored, pinned to this checkout's version) and the
     * requirement on it.
     */
    public static function consumerManifest(string $packageSource, string $version): string
    {
        return json_encode([
            'name' => 'trellis-smoke/consumer',
            'description' => 'Temporary consumer project of the trellis-php install smoke test',
            'type' => 'project',
            'license' => 'MIT',
            'repositories' => [[
                'type' => 'path',
                'url' => str_replace('\\', '/', $packageSource),
                'options' => ['symlink' => false, 'versions' => [self::PACKAGE_NAME => $version]],
            ]],
            'require' => [self::PACKAGE_NAME => $version],
            'minimum-stability' => 'stable',
            'prefer-stable' => true,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * The Composer invocation: the binary that launched this script
     * (`COMPOSER_BINARY`, a phar run by this PHP), else `composer` on PATH
     * through the shell.
     *
     * @param list<string> $args
     * @return list<string>|string
     */
    public static function composerCommand(array $args): array|string
    {
        $binary = getenv('COMPOSER_BINARY');
        if (is_string($binary) && $binary !== '' && is_file($binary)) {
            return [PHP_BINARY, $binary, ...$args];
        }

        return 'composer ' . implode(' ', array_map(escapeshellarg(...), $args));
    }

    /**
     * Install the consumer project: offline from the warm cache first, then —
     * when allowed — with the network. Returns whether the network was needed.
     */
    public static function installConsumer(string $consumerDir, bool $allowNetwork): bool
    {
        $args = ['install', '--prefer-dist', '--no-interaction', '--no-progress', '--no-ansi', '--no-plugins', '--no-scripts'];
        $offline = self::run(self::composerCommand($args), $consumerDir, ['COMPOSER_DISABLE_NETWORK' => '1']);
        if ($offline !== null && $offline['code'] === 0) {
            return false;
        }
        if (!$allowNetwork) {
            throw new RuntimeException('composer install failed offline (warm cache insufficient): ' . self::tail($offline));
        }
        $online = self::run(self::composerCommand($args), $consumerDir);
        if ($online === null || $online['code'] !== 0) {
            throw new RuntimeException('composer install failed: ' . self::tail($online));
        }

        return true;
    }

    /**
     * Stage, install, verify and execute the installed CLI (see the class
     * docblock).
     *
     * @param array{allowNetwork?: bool} $options
     * @return SmokeResult
     */
    public static function smokePackage(string $repoRoot = self::DEFAULT_REPO_ROOT, array $options = []): array
    {
        $repoRoot = str_replace('\\', '/', realpath($repoRoot) ?: $repoRoot);
        $work = self::tempDir();
        try {
            $stage = "{$work}/package";
            $consumer = "{$work}/consumer";
            mkdir($stage);
            mkdir($consumer);
            $staged = self::stagePackage($repoRoot, $stage);
            file_put_contents("{$consumer}/composer.json", self::consumerManifest($stage, Version::ANALYZER_VERSION));
            $network = self::installConsumer($consumer, $options['allowNetwork'] ?? true);

            $installed = "{$consumer}/vendor/" . self::PACKAGE_NAME;
            self::verifyInstalledMetadata($installed);
            self::verifyInstalledAssets($installed, "{$repoRoot}/" . self::CANONICAL_DIR);
            if (ScriptSupport::readIfExists("{$installed}/src/Standards/manifest.yaml") !== file_get_contents("{$repoRoot}/src/Standards/manifest.yaml")) {
                throw new RuntimeException('installed src/Standards/manifest.yaml differs from the checkout');
            }

            $trellis = static fn(string ...$args): string => self::runInstalled($consumer, array_values($args));
            $version = trim($trellis('--version'));
            if ($version !== Version::ANALYZER_VERSION) {
                throw new RuntimeException("installed CLI reported version {$version}, want " . Version::ANALYZER_VERSION);
            }
            if (!str_contains($trellis('guide', 'cleanup'), 'cleanup guide')) {
                throw new RuntimeException('installed CLI did not print the bundled cleanup guide');
            }
            $canonical = self::verifyBundledStandards($installed, ScriptSupport::decodeObject($trellis('standards', '--json'), 'standards --json'));
            if (!str_contains($trellis('standards'), "{$canonical} files")) {
                throw new RuntimeException("installed CLI's standards summary does not list {$canonical} files");
            }

            [$fixture, $expectedIndex] = self::corpusFixture($repoRoot);
            $report = ScriptSupport::decodeObject($trellis('audit', $fixture, '--json'), 'audit --json');
            $index = self::verifyReport($report, $expectedIndex);

            return [
                'package' => self::PACKAGE_NAME,
                'version' => $version,
                'installedFiles' => $staged,
                'network' => $network,
                'canonicalFiles' => $canonical,
                'fixture' => self::FIXTURE_ID,
                'analyzerVersion' => Version::ANALYZER_VERSION,
                'scoreIndex' => $index,
            ];
        } finally {
            self::removeTree($work);
        }
    }

    /**
     * Asserts the installed CLI's report carries this checkout's schema and
     * analyzer versions and an in-range index (equal to `$expectedIndex` when
     * the corpus pins one); returns the index.
     *
     * @param array<mixed> $report
     */
    public static function verifyReport(array $report, int|float|null $expectedIndex): int|float
    {
        foreach (['schemaVersion' => Version::SCHEMA_VERSION, 'analyzerVersion' => Version::ANALYZER_VERSION] as $key => $want) {
            $got = $report[$key] ?? null;
            if ($got !== $want) {
                throw new RuntimeException("installed CLI reported {$key} " . json_encode($got) . ", want {$want}");
            }
        }
        return self::verifyIndex($report, $expectedIndex);
    }

    /**
     * The report's index: a number in 0–100, equal to `$expectedIndex` when given.
     *
     * @param array<mixed> $report
     */
    private static function verifyIndex(array $report, int|float|null $expectedIndex): int|float
    {
        $score = $report['score'] ?? null;
        $index = is_array($score) ? self::number($score['index'] ?? null) : null;
        if ($index === null || $index < 0 || $index > 100) {
            throw new RuntimeException('installed CLI reported an out-of-range sloppiness index: ' . json_encode($index));
        }
        if ($expectedIndex !== null && (float) $index !== (float) $expectedIndex) {
            throw new RuntimeException("installed CLI audited the fixture at index {$index}, the corpus expects {$expectedIndex}");
        }

        return $index;
    }

    /**
     * The corpus fixture's absolute path and its pinned index (null if none).
     *
     * @return array{0: string, 1: int|float|null}
     */
    public static function corpusFixture(string $repoRoot): array
    {
        $manifest = ScriptSupport::readJson("{$repoRoot}/corpus/manifest.json");
        $entries = is_array($manifest['entries'] ?? null) ? $manifest['entries'] : [];
        $matches = array_values(array_filter(
            $entries,
            static fn(mixed $entry): bool => is_array($entry) && ($entry['id'] ?? null) === self::FIXTURE_ID && is_string($entry['path'] ?? null),
        ));
        if ($matches === []) {
            throw new RuntimeException('corpus/manifest.json has no ' . self::FIXTURE_ID . ' entry');
        }

        return ["{$repoRoot}/corpus/{$matches[0]['path']}", self::number($matches[0]['checks']['index']['eq'] ?? null)];
    }

    /** `$value` when it is a JSON number, else null. */
    private static function number(mixed $value): int|float|null
    {
        return is_int($value) || is_float($value) ? $value : null;
    }

    /** @param list<string> $argv */
    public static function main(array $argv): int
    {
        $args = ScriptSupport::parseArgs($argv, ['--offline' => 'bool']);
        try {
            $result = self::smokePackage(self::DEFAULT_REPO_ROOT, ['allowNetwork' => ($args['--offline'] ?? false) !== true]);
        } catch (RuntimeException $error) {
            fwrite(STDERR, "smoke-package: {$error->getMessage()}\n");

            return 1;
        }
        echo sprintf(
            "smoke-package: installed %s %s into a consumer project (%d staged files, %s); vendor/bin/trellis "
                . "--version, guide cleanup and standards (%d canonical files) ok; audited corpus %s at index %s\n",
            $result['package'],
            $result['version'],
            $result['installedFiles'],
            $result['network'] ? 'dependencies fetched from the network' : 'offline from the Composer cache',
            $result['canonicalFiles'],
            $result['fixture'],
            json_encode($result['scoreIndex']),
        );

        return 0;
    }

    /**
     * Run the consumer's `vendor/bin/trellis` (Composer's bin proxy) with this
     * PHP; returns stdout, throwing on a non-zero exit.
     *
     * @param list<string> $args
     */
    private static function runInstalled(string $consumerDir, array $args): string
    {
        $result = self::run([PHP_BINARY, "{$consumerDir}/vendor/bin/trellis", ...$args], $consumerDir);
        if ($result === null || $result['code'] !== 0) {
            throw new RuntimeException('vendor/bin/trellis ' . implode(' ', $args) . ' failed: ' . self::tail($result));
        }

        return $result['stdout'];
    }

    /**
     * Run `$command` (an argument vector, or a shell string) in `$cwd` with
     * `$env` added to the inherited environment; output is captured through
     * temp files (no pipe deadlock). Null when the process cannot start.
     *
     * @param list<string>|string $command
     * @param array<string, string> $env
     * @return Completed|null
     */
    private static function run(array|string $command, string $cwd, array $env = []): ?array
    {
        $out = (string) tempnam(sys_get_temp_dir(), 'smoke-out-');
        $err = (string) tempnam(sys_get_temp_dir(), 'smoke-err-');
        try {
            $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            $process = @proc_open(
                $command,
                [0 => ['file', $null, 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']],
                $pipes,
                $cwd,
                $env === [] ? null : [...getenv(), ...$env],
            );
            if (!is_resource($process)) {
                return null;
            }
            $code = proc_close($process);

            return ['code' => $code, 'stdout' => ScriptSupport::readIfExists($out) ?? '', 'stderr' => ScriptSupport::readIfExists($err) ?? ''];
        } finally {
            @unlink($out);
            @unlink($err);
        }
    }

    /**
     * The last lines of a failed process's output, for an actionable error.
     *
     * @param Completed|null $result
     */
    private static function tail(?array $result): string
    {
        if ($result === null) {
            return 'the process could not be started';
        }
        $text = trim($result['stderr'] !== '' ? $result['stderr'] : $result['stdout']);
        $lines = array_slice(explode("\n", str_replace("\r\n", "\n", $text)), -12);

        return "exit {$result['code']}\n  " . implode("\n  ", $lines);
    }

    private static function tempDir(): string
    {
        $dir = str_replace('\\', '/', realpath(sys_get_temp_dir()) ?: sys_get_temp_dir())
            . '/trellis-smoke-package-' . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0777, true)) {
            throw new RuntimeException("cannot create {$dir}");
        }

        return $dir;
    }

    /** Remove `$path` recursively (read-only files included; best effort on Windows). */
    public static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @chmod($path, 0666);
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree("{$path}/{$entry}");
            }
        }
        @rmdir($path);
    }
}

if (ScriptSupport::isMain(__FILE__)) {
    exit(SmokePackage::main(ScriptSupport::argv()));
}
