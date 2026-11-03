<?php

declare(strict_types=1);

use Trellis\Scripts\InstallHooks;
use Trellis\Tests\Support\TempDir;

require_once __DIR__ . '/../../scripts/install-hooks.php';

/** Run git in `$cwd`; returns [exitCode, stdout] or null when git is unavailable. */
function gitIn(string $cwd, string ...$args): ?array
{
    $process = @proc_open(['git', ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($process)) {
        return null;
    }
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), trim($out)];
}

describe('install-hooks', function () {
    test('is a no-op that never fails outside a git checkout', function () {
        $root = TempDir::create('install-hooks-');
        try {
            expect(InstallHooks::isGitCheckout($root))->toBeFalse()
                ->and(InstallHooks::main($root))->toBe(0);
        } finally {
            TempDir::remove($root);
        }
    });

    test('points core.hooksPath at scripts/hooks inside a git checkout', function () {
        $root = TempDir::create('install-hooks-');
        try {
            $init = gitIn($root, 'init', '--quiet');
            if ($init === null || $init[0] !== 0) {
                $this->markTestSkipped('git is not available');
            }
            expect(InstallHooks::isGitCheckout($root))->toBeTrue()
                ->and(InstallHooks::main($root))->toBe(0)
                ->and(gitIn($root, 'config', '--local', 'core.hooksPath'))->toBe([0, 'scripts/hooks']);
        } finally {
            TempDir::remove($root);
        }
    });

    test('the canonical pre-commit hook runs the lint and analyse gates', function () {
        $hook = (string) file_get_contents(dirname(__DIR__, 2) . '/scripts/hooks/pre-commit');
        expect($hook)->toStartWith("#!/usr/bin/env bash\n")
            ->toContain("composer lint\n")
            ->toContain("composer analyse\n")
            ->not->toContain("\r\n");
    });
});
