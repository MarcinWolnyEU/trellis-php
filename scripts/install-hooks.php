<?php

declare(strict_types=1);

namespace Trellis\Scripts;

require_once __DIR__ . '/lib/ScriptSupport.php';

/**
 * Peer of upstream's package.json `prepare` script
 * (`[ -e .git ] && git config core.hooksPath scripts/hooks || true`), run by
 * Composer's `post-install-cmd` / `post-update-cmd` events: point Git at the
 * committed hooks in scripts/hooks when the checkout is a Git working tree.
 *
 * Never fails: without a `.git` entry (a Packagist install, a source archive)
 * or without a usable `git`, it does nothing and exits 0.
 */
final class InstallHooks
{
    public const REPO_ROOT = __DIR__ . '/..';

    /** True when `$root` holds a `.git` directory or worktree file. */
    public static function isGitCheckout(string $root): bool
    {
        return file_exists($root . '/.git');
    }

    public static function main(string $root = self::REPO_ROOT): int
    {
        if (!self::isGitCheckout($root)) {
            return 0;
        }
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = @proc_open(
            ['git', 'config', 'core.hooksPath', 'scripts/hooks'],
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
            $pipes,
            $root,
        );
        if (is_resource($process)) {
            proc_close($process);
        }

        return 0;
    }
}

if (ScriptSupport::isMain(__FILE__)) {
    exit(InstallHooks::main());
}
