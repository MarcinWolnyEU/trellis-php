<?php

declare(strict_types=1);

namespace Trellis\Tests\Safeguards\Support;

use Trellis\Safeguards\CiConfigs;
use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\Inspect;
use Trellis\Safeguards\Shell;
use Trellis\Safeguards\ShellMemo;
use Trellis\Tests\Support\TempDir;

/**
 * A script as a CI step, for the suites that judge one script at a time and for the frozen bash oracle. `github` is a `run:` step
 * (GitHub's default shell, `bash -e`, without `pipefail`); `bash` is a `run:` step with `shell: bash` (`bash -eo pipefail`); `sh` is
 * a `run:` step with `shell: sh` (`sh -e`: dash, or busybox ash); `travis` is an item of `script:` (a shell without `-e`).
 * No upstream peer.
 */
final class OracleSteps
{
    /** The YAML file the script is a step of, and its provider label. @return array{0: string, 1: string, 2: string} path, label, YAML */
    public static function file(string $provider, string $script): array
    {
        return match ($provider) {
            'github' => self::githubStep($script),
            'bash', 'sh' => self::githubStep($script, $provider),
            default => ['.travis.yml', 'Travis CI', "language: php\nscript:\n  - |\n" . self::indent($script, 4) . "\n"],
        };
    }

    /** A GitHub workflow whose one step runs the script, under `shell: $shell` when given. @return array{0: string, 1: string, 2: string} path, label, YAML */
    public static function githubStep(string $script, string $shell = ''): array
    {
        $keys = $shell === '' ? '' : "shell: {$shell}\n        ";

        return ['.github/workflows/ci.yml', 'GitHub Actions', "on: push\njobs:\n  t:\n    runs-on: ubuntu-latest\n    steps:\n      - {$keys}run: |\n" . self::indent($script, 10) . "\n"];
    }

    /** The text with every line (but an empty last one) moved `$width` spaces in: the body of a block scalar. */
    public static function indent(string $text, int $width): string
    {
        return (string) preg_replace('~^~m', str_repeat(' ', $width), $text);
    }

    /** Whether the step has a command that is recognized as a type check and gates (what `structurally-wired` is built on). */
    public static function wired(string $provider, string $script): bool
    {
        // every call is one inspection of its own: the YAML budget and the memo of the shell analysis are those of the process, and a run of thousands of shapes
        // (the build of the oracle) spent the budget after about 8,000 parses, so that the later shapes were read as not wired by a file "too complex to parse safely"
        ConfigText::resetBudget();
        ShellMemo::reset();

        return self::typechecks(...self::file($provider, $script));
    }

    /** Whether the CI file has a gating command that is recognized as a type check, within the budgets the process has left. */
    public static function typechecks(string $path, string $label, string $yaml): bool
    {
        foreach (CiConfigs::parseYamlFile($path, $label, $yaml)['entry']['commands'] as $step) {
            if (in_array('typecheck', Shell::recognizeChecks($step['text']), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The evidence level of `typecheck-script` for the script as the step of a CI file in `$repo` (a directory that holds that one CI file,
     * rewritten by every call: one repository serves a whole run of shapes of one provider), through {@see Inspect::inspectSafeguards()}.
     */
    public static function levelIn(string $repo, string $provider, string $script): string
    {
        [$path, , $yaml] = self::file($provider, $script);
        TempDir::write($repo, [$path => $yaml]);

        return self::typecheck($repo)[0];
    }

    /** The evidence level of the `typecheck-script` safeguard of a repository whose only file is the step, and the notes of the result. @return array{0: string, 1: string} */
    public static function level(string $provider, string $script): array
    {
        [$path, , $yaml] = self::file($provider, $script);

        return self::levelOf([$path => $yaml]);
    }

    /**
     * The evidence level of `typecheck-script` of a repository that holds only `$files`, and the notes of the result.
     *
     * @param array<string, string> $files path => content
     * @return array{0: string, 1: string}
     */
    public static function levelOf(array $files): array
    {
        $repo = TempDir::create('trellis-oracle-');
        try {
            TempDir::write($repo, $files);

            return self::typecheck($repo);
        } finally {
            TempDir::remove($repo);
        }
    }

    /** @return array{0: string, 1: string} the evidence level and the notes of `typecheck-script` of the repository */
    private static function typecheck(string $repo): array
    {
        foreach (Inspect::inspectSafeguards($repo)['results'] as $result) {
            if ($result['id'] === 'typecheck-script') {
                return [$result['evidence'], $result['notes'] ?? ''];
            }
        }

        return ['', ''];
    }
}
