<?php

declare(strict_types=1);

namespace Trellis\Tests\Safeguards\Support;

use Trellis\Safeguards\CiCommands;
use Trellis\Safeguards\ShellSegments;

/**
 * A shell script around one check, read as a CI step: the script with the check in it, the GitHub workflow around it, whether the
 * check is a gating candidate of the script, and whether the step reads as wired in each shell of {@see OracleSteps}. No upstream peer.
 */
final class Steps
{
    /** The check the scripts are written around: a type check. */
    public const CHECK = 'vendor/bin/phpstan analyse';

    /** The readings of {@see self::wiredInShells()} of a script that no shell credits. */
    public const NOT_WIRED = [false, false, false, false];

    /** A script (`%C` is the check) whose check runs only where a file exists. */
    public const PATH_GUARDED = "[ -f composer.json ] && %C\necho done";

    /** A script (`%C` is the check) whose check runs only where a variable is set. */
    public const NAME_GUARDED = "[ -n \"\$SKIP\" ] && %C\necho done";

    /** The script with `%C` replaced by the check. */
    public static function withCheck(string $template): string
    {
        return str_replace('%C', self::CHECK, $template);
    }

    /** Whether `$needle` is in a gating candidate of some logical command of `$script` read with `$modes`. */
    public static function gates(string $script, int $modes, string $needle = 'phpstan'): bool
    {
        foreach (CiCommands::logical($script, null, $modes) as $command) {
            foreach (ShellSegments::candidates($command['text']) as $candidate) {
                if (str_contains($candidate, $needle)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** {@see self::gates()} with the needle first, read as GitHub's default shell reads the script (no pipefail) unless `$modes` says otherwise. */
    public static function gatesCheck(string $script, string $needle = 'phpstan', int $modes = CiCommands::NO_PIPEFAIL): bool
    {
        return self::gates($script, $modes, $needle);
    }

    /** Whether the script, as a step of `$provider`, has a gating type check. */
    public static function wiredIn(string $script, string $provider = 'github'): bool
    {
        return OracleSteps::wired($provider, $script);
    }

    /** @return array{0: bool, 1: bool, 2: bool} whether the script is a gating type check in GitHub's `bash -e`, in `shell: bash` and in a Travis item */
    public static function wiredInBashShells(string $script): array
    {
        return [self::wiredIn($script), self::wiredIn($script, 'bash'), self::wiredIn($script, 'travis')];
    }

    /** Whether the script has a gating type check as a step of one of the bash shells (GitHub's `bash -e`, `-eo pipefail`, Travis). */
    public static function wiredInSomeShell(string $script): bool
    {
        return in_array(true, self::wiredInBashShells($script), true);
    }

    /** @return array{0: bool, 1: bool, 2: bool, 3: bool} whether the script (`%C` is the check) is a gating type check in GitHub's `bash -e`, `shell: bash`, a Travis item and `shell: sh` */
    public static function wiredInShells(string $template): array
    {
        $script = self::withCheck($template);

        return [...self::wiredInBashShells($script), self::wiredIn($script, 'sh')];
    }

    /** Whether the script (`%C` is the check) is credited as a step of GitHub's default shell (`bash -e`). */
    public static function wiredInGithub(string $template): bool
    {
        return self::wiredIn(self::withCheck($template));
    }

    /** Whether a PowerShell script, as a `shell: pwsh` step of GitHub Actions, has a gating type check. */
    public static function wiredInPwsh(string $script): bool
    {
        return OracleSteps::typechecks(...OracleSteps::githubStep($script, 'pwsh'));
    }

    /** A GitHub workflow with one `run: |` step of `$script` (under `$shell` and on `$runsOn` when given), and a `matrix:` block when given. */
    public static function workflow(string $script, ?string $shell = null, string $runsOn = 'ubuntu-latest', string $matrix = ''): string
    {
        $body = implode("\n", array_map(static fn(string $line): string => '          ' . $line, explode("\n", $script)));
        $strategy = $matrix === '' ? '' : "    strategy:\n      matrix:\n{$matrix}";
        $keys = $shell === null ? '' : "shell: {$shell}\n        ";

        return "on: push\njobs:\n  t:\n    runs-on: {$runsOn}\n{$strategy}    steps:\n      - {$keys}run: |\n{$body}\n";
    }

    /**
     * A GitHub workflow with one `run: |` step of `$script`, with further keys.
     *
     * @param string $extra further keys of the step, one per line, at the indent of `run`
     * @param string $job further keys of the job, one per line, at the indent of `steps`
     */
    public static function workflowWithKeys(string $script, string $extra = '', string $job = ''): string
    {
        return "on: push\njobs:\n  t:\n    runs-on: ubuntu-latest\n{$job}    steps:\n      - run: |\n" . OracleSteps::indent($script, 10) . "\n{$extra}";
    }
}
