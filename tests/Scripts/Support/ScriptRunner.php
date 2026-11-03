<?php

declare(strict_types=1);

namespace Trellis\Tests\Scripts\Support;

/**
 * Runs a scripts/*.php entry point in a fresh PHP process (the peer of the
 * upstream tests' `Bun.spawn(["bun", "run", script, ...])`).
 */
final class ScriptRunner
{
    /**
     * @param list<string> $args
     * @param array<string, string> $env extra environment variables
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    public static function run(string $script, array $args = [], array $env = []): array
    {
        $path = dirname(__DIR__, 3) . '/scripts/' . $script;
        $process = proc_open(
            [PHP_BINARY, $path, ...$args],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env === [] ? null : array_merge(getenv(), $env),
        );
        if (!is_resource($process)) {
            return ['exitCode' => -1, 'stdout' => '', 'stderr' => 'proc_open failed'];
        }
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exitCode' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
