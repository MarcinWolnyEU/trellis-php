<?php

declare(strict_types=1);

/*
 * Port of src/cli/pipe.test.ts — the CLI drains a large (> 1 MiB) JSON report
 * to a slow pipe reader before it exits, for a clean run (exit 0) and a
 * tripped policy (exit 2). The PHP workspace peer: 300 literal `require`s of
 * missing files with 1500-character names (the peer of upstream's 300
 * unresolvable imports) — every unresolved reference is a located finding,
 * so the report is ~1.5 MB.
 */

use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Support\TempDir;

describe('CLI pipe output', function () {
    test('drains a large JSON report to a slow reader before exit', function (int $code) {
        $root = TempDir::create('trellis-pipe-');
        $capture = TempDir::create('trellis-pipe-capture-');
        try {
            $lines = ['<?php'];
            for ($i = 0; $i < 300; $i++) {
                $lines[] = "require __DIR__ . '/missing-{$i}-" . str_repeat('x', 1500) . ".php';";
            }
            file_put_contents("{$root}/main.php", implode("\n", $lines));
            if ($code === 2) {
                file_put_contents("{$root}/trellis.yaml", "policy:\n  maxIndex: 0\n");
            }
            $process = proc_open(
                [PHP_BINARY, Cli::bin(), 'audit', $root, '--json', '--quiet'],
                [0 => ['file', Cli::nullDevice(), 'r'], 1 => ['pipe', 'w'], 2 => ['file', "{$capture}/stderr", 'w']],
                $pipes,
                null,
                Cli::childEnv(['TRELLIS_DB' => "{$capture}/unused.db"]),
            );
            expect($process)->toBeResource();
            $stdout = '';
            while (!feof($pipes[1])) {
                $chunk = fread($pipes[1], 65536);
                if ($chunk === false) {
                    break;
                }
                $stdout .= $chunk;
                usleep(5000);
            }
            fclose($pipes[1]);
            $exit = proc_close($process);
            $stderr = (string) file_get_contents("{$capture}/stderr");

            expect($exit)->toBe($code)
                ->and(strlen($stdout))->toBeGreaterThan(1_048_576)
                ->and(json_decode($stdout, true, 512, JSON_THROW_ON_ERROR))->toHaveKey('schemaVersion');
            if ($code === 2) {
                expect($stderr)->toContain('policy max-index failed');
            }
        } finally {
            TempDir::remove($root);
            TempDir::remove($capture);
        }
    })->with([0, 2]);
});
