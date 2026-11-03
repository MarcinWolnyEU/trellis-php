<?php

declare(strict_types=1);

namespace Trellis\Scripts;

use Trellis\Safeguards\Shell;

require_once __DIR__ . '/lib/ScriptSupport.php';

/**
 * Port of scripts/validate-agents-md.ts — the AGENTS.md validator (L5
 * toolkit).
 *
 * Static-checks an AGENTS.md (or any markdown doc) against the composer.json
 * + working tree of the repo it lives in:
 *
 *   - Every composer script invocation inside a fenced bash/sh/shell block
 *     (`composer <name>`, `composer run <name>`, `composer run-script <name>`;
 *     Composer's built-in commands such as `composer install` are not
 *     scripts) must reference a script defined in composer.json's `scripts`.
 *   - Every backtick-wrapped token that looks like a repo path must resolve on
 *     disk relative to the repo root.
 *
 * A `known-missing` allowlist lets a repo whitelist paths that are
 * intentionally not vendored (build artifacts, sibling-repo paths, per-project
 * files written at runtime, etc.).
 *
 * CLI:
 *   php scripts/validate-agents-md.php                 # validate AGENTS.md
 *   php scripts/validate-agents-md.php --repo-root R --target AGENTS.md \
 *       --target CLAUDE.md --known-missing path/to/file.md
 *
 * @phpstan-type Failure array{file: string, kind: 'missing-doc'|'missing-script'|'missing-path', detail: string}
 * @phpstan-type ValidateOptions array{repoRoot?: string, targets?: list<string>, knownMissingPaths?: list<string>}
 * @phpstan-type ValidateResult array{failures: list<Failure>, checkedScripts: list<string>, checkedPaths: list<string>}
 */
final class ValidateAgentsMd
{
    public const DEFAULT_REPO_ROOT = __DIR__ . '/..';
    public const DEFAULT_TARGETS = ['AGENTS.md'];

    /** File extensions that make a slash-less backticked token a path. */
    private const PATH_EXTENSION_RE = '/\.(md|json|ya?ml|toml|php|neon|xml|dist|sh|lock)$/';

    /**
     * The names of the scripts composer.json defines.
     *
     * @return list<string>
     */
    public static function loadComposerScripts(string $repoRoot): array
    {
        return array_map(strval(...), array_keys(ScriptSupport::loadComposerScripts($repoRoot . '/composer.json')));
    }

    /** @return list<string> */
    public static function extractFencedBashBlocks(string $markdown): array
    {
        preg_match_all('/```(?:bash|sh|shell)\n(.*?)```/s', str_replace("\r\n", "\n", $markdown), $matches);

        return $matches[1];
    }

    public static function stripShellComments(string $block): string
    {
        $lines = array_map(static function (string $line): string {
            $hash = strpos($line, '#');

            return $hash === false ? $line : substr($line, 0, $hash);
        }, explode("\n", $block));

        return implode("\n", $lines);
    }

    /**
     * Composer script names invoked in the given shell blocks (deduplicated, in
     * first-seen order).
     *
     * @param list<string> $blocks
     * @return list<string>
     */
    public static function extractComposerScripts(array $blocks): array
    {
        $scripts = [];
        foreach ($blocks as $block) {
            foreach (explode("\n", self::stripShellComments($block)) as $line) {
                foreach (Shell::extractRunReferences($line) as $name) {
                    $scripts[$name] = true;
                }
            }
        }

        return array_map(strval(...), array_keys($scripts));
    }

    /** @return list<string> */
    public static function extractBacktickedPaths(string $markdown): array
    {
        preg_match_all('/`([^`\n]+)`/', $markdown, $matches);
        $paths = [];
        foreach ($matches[1] as $raw) {
            $token = trim($raw);
            if (self::isNonPathToken($token)) {
                continue;
            }
            if (!str_contains($token, '/') && preg_match(self::PATH_EXTENSION_RE, $token) !== 1) {
                continue;
            }
            $cleaned = rtrim($token, '/');
            if (str_contains($cleaned, '<') || str_contains($cleaned, '>') || str_contains($cleaned, '*')) {
                continue;
            }
            $paths[] = $cleaned;
        }

        return $paths;
    }

    /**
     * Backticked tokens that are never repo paths: URLs, phrases, `@`-names,
     * elisions, bare extensions, and anything with characters a path never has.
     */
    private static function isNonPathToken(string $token): bool
    {
        return preg_match('~^https?://~', $token) === 1
            || preg_match('/\s/', $token) === 1
            || str_starts_with($token, '@')
            || str_ends_with($token, '...')
            || preg_match('/^\.[A-Za-z0-9]+$/', $token) === 1
            || preg_match('~^[.A-Za-z0-9_][A-Za-z0-9_.\-/]*/?$~', $token) !== 1;
    }

    /**
     * @param ValidateOptions $options
     * @return ValidateResult
     */
    public static function validate(array $options = []): array
    {
        $repoRoot = $options['repoRoot'] ?? self::DEFAULT_REPO_ROOT;
        $knownMissing = $options['knownMissingPaths'] ?? [];
        $scripts = self::loadComposerScripts($repoRoot);
        $failures = [];
        $checkedScripts = [];
        $checkedPaths = [];

        foreach ($options['targets'] ?? self::DEFAULT_TARGETS as $rel) {
            $src = ScriptSupport::readIfExists(ScriptSupport::resolve($repoRoot, $rel));
            if ($src === null) {
                $failures[] = ['file' => $rel, 'kind' => 'missing-doc', 'detail' => "{$rel} not found"];
                continue;
            }
            $names = self::extractComposerScripts(self::extractFencedBashBlocks($src));
            $paths = self::extractBacktickedPaths($src);
            $checkedScripts += array_fill_keys($names, true);
            array_push($checkedPaths, ...$paths);
            array_push($failures, ...self::missingScripts($rel, $names, $scripts));
            array_push($failures, ...self::missingPaths($rel, $paths, $repoRoot, $knownMissing));
        }

        return ['failures' => $failures, 'checkedScripts' => array_map(strval(...), array_keys($checkedScripts)), 'checkedPaths' => $checkedPaths];
    }

    /**
     * One document's `missing-script` failures: composer invocations that
     * name no script composer.json defines.
     *
     * @param list<string> $names the scripts the document invokes
     * @param list<string> $scripts the scripts composer.json defines
     * @return list<Failure>
     */
    private static function missingScripts(string $rel, array $names, array $scripts): array
    {
        $failures = [];
        foreach ($names as $name) {
            if (!in_array($name, $scripts, true)) {
                $failures[] = ['file' => $rel, 'kind' => 'missing-script',
                    'detail' => "`composer {$name}` referenced but not defined in composer.json scripts"];
            }
        }

        return $failures;
    }

    /**
     * One document's `missing-path` failures: referenced paths that do not
     * exist under the repo root and that the known-missing allowlist does not
     * name.
     *
     * @param list<string> $paths the paths the document references
     * @param list<string> $knownMissing
     * @return list<Failure>
     */
    private static function missingPaths(string $rel, array $paths, string $repoRoot, array $knownMissing): array
    {
        $failures = [];
        foreach ($paths as $path) {
            if (!in_array($path, $knownMissing, true) && !file_exists(ScriptSupport::resolve($repoRoot, $path))) {
                $failures[] = ['file' => $rel, 'kind' => 'missing-path', 'detail' => "referenced path `{$path}` does not exist"];
            }
        }

        return $failures;
    }

    /** @param list<string> $argv */
    public static function main(array $argv): int
    {
        $args = ScriptSupport::parseArgs($argv, ['--repo-root' => 'value', '--target' => 'list', '--known-missing' => 'list']);
        /** @var ValidateOptions $options */
        $options = ScriptSupport::present([
            'repoRoot' => ScriptSupport::value($args, '--repo-root'),
            'targets' => ScriptSupport::values($args, '--target'),
            'knownMissingPaths' => ScriptSupport::values($args, '--known-missing'),
        ]);

        $failures = self::validate($options)['failures'];
        $label = implode(', ', $options['targets'] ?? self::DEFAULT_TARGETS);

        if ($failures === []) {
            echo "✓ AGENTS.md validation passed ({$label})\n";

            return 0;
        }

        fwrite(STDERR, "✗ AGENTS.md validation failed:\n");
        foreach ($failures as $f) {
            fwrite(STDERR, "  [{$f['kind']}] {$f['file']}: {$f['detail']}\n");
        }

        return 1;
    }
}

if (ScriptSupport::isMain(__FILE__)) {
    require_once __DIR__ . '/../vendor/autoload.php';
    exit(ValidateAgentsMd::main(ScriptSupport::argv()));
}
