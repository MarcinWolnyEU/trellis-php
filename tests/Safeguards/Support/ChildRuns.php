<?php

declare(strict_types=1);

namespace Trellis\Tests\Safeguards\Support;

use Trellis\Tests\Support\TempDir;

/**
 * The inspection of a repository given as a map of files, in a child PHP at 128M ({@see ChildInspect::run()}): the readings, the
 * processor seconds, the peak, and whether the child printed only its report. One method per set of readings a suite asks for.
 * No upstream peer.
 */
final class ChildRuns
{
    /** A composer.json that requires PHPStan and PHPUnit: the tools the checks of a CI file run. */
    public const COMPOSER = "{\"require-dev\": {\"phpstan/phpstan\": \"^2\", \"phpunit/phpunit\": \"^11\"}}\n";

    /** The letter of each evidence level. */
    private const LETTERS = ['structurally-wired' => 'W', 'configured' => 'c', 'absent' => '-', 'unknown' => 'u'];

    /**
     * Inspect the files as they are: the reading of `typecheck-script` (`none` without one), the processor seconds, and whether the
     * child printed only its report.
     *
     * @param array<string, string> $files
     * @return array{level: string, seconds: float, clean: bool, exit: int, raw: string}
     */
    public static function typecheck(array $files): array
    {
        $run = self::run($files);

        return ['level' => (string) ($run['results']['typecheck-script']['evidence'] ?? 'none'), 'seconds' => $run['seconds'], 'clean' => $run['clean'], 'exit' => $run['exit'], 'raw' => $run['raw']];
    }

    /**
     * {@see self::typecheck()} of the files and {@see self::COMPOSER}.
     *
     * @param array<string, string> $files
     * @return array{level: string, seconds: float, clean: bool, exit: int, raw: string}
     */
    public static function typecheckWithComposer(array $files): array
    {
        return self::typecheck($files + ['composer.json' => self::COMPOSER]);
    }

    /**
     * Inspect the files and {@see self::COMPOSER}: the reading of each id, the processor seconds, whether the child printed only its report.
     *
     * @param array<string, string> $files
     * @return array{levels: array<string, string>, seconds: float, clean: bool, exit: int, raw: string}
     */
    public static function levels(array $files): array
    {
        $run = self::run($files + ['composer.json' => self::COMPOSER]);

        return ['levels' => self::evidence($run['results']), 'seconds' => $run['seconds'], 'clean' => $run['clean'], 'exit' => $run['exit'], 'raw' => $run['raw']];
    }

    /**
     * Inspect the files and {@see self::COMPOSER}: the 14 readings as letters ({@see self::letters()}), the reading of `typecheck-script`,
     * the processor seconds, the peak bytes, the exit code and whether the child printed only its report.
     *
     * @param array<string, string> $files
     * @return array{letters: string, typecheck: string, seconds: float, peak: int, exit: int, clean: bool, raw: string}
     */
    public static function readings(array $files): array
    {
        $run = self::run($files + ['composer.json' => self::COMPOSER]);

        return ['letters' => self::letters(self::evidence($run['results'])), 'typecheck' => (string) ($run['results']['typecheck-script']['evidence'] ?? ''),
            'seconds' => $run['seconds'], 'peak' => $run['peak'], 'exit' => $run['exit'], 'clean' => $run['clean'], 'raw' => $run['raw']];
    }

    /**
     * The readings as letters (W, configured c, absent -, unknown u), in the order of the report.
     *
     * @param array<array-key, string> $levels
     */
    public static function letters(array $levels): string
    {
        return implode('', array_map(static fn(string $level): string => self::LETTERS[$level] ?? '?', $levels));
    }

    /**
     * The least processor seconds of `$times` runs of the files, as they are, in a child.
     *
     * @param array<string, string> $files
     */
    public static function leastSeconds(array $files, int $times): float
    {
        $least = INF;
        for ($k = 0; $k < $times; $k++) {
            $least = min($least, self::run($files)['seconds']);
        }

        return $least;
    }

    /**
     * One inspection of the files in a child.
     *
     * @param array<string, string> $files
     * @return array{results: array<string, array<string, mixed>>, seconds: float, peak: int, exit: int, clean: bool, raw: string} `raw` is the first 300 bytes the child printed
     */
    private static function run(array $files): array
    {
        $run = ChildInspect::run(static function (string $repo) use ($files): void {
            TempDir::write($repo, $files);
        });

        return ['results' => $run['results'], 'seconds' => $run['seconds'], 'peak' => $run['peak'], 'exit' => $run['exit'], 'clean' => ChildInspect::reported($run), 'raw' => substr($run['raw'], 0, 300)];
    }

    /**
     * The evidence level of each result.
     *
     * @param array<string, array<string, mixed>> $results
     * @return array<string, string>
     */
    private static function evidence(array $results): array
    {
        return array_map(static fn(array $result): string => (string) $result['evidence'], $results);
    }
}
