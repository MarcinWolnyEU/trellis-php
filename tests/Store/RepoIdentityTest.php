<?php

declare(strict_types=1);

/*
 * Port of src/store/repo-identity.test.ts — the collision-resistant
 * repository identity (SPEC §10): `<label>#<sha256(canonical root)[:12]>`.
 */

use Trellis\Store\AuditStore;
use Trellis\Tests\Support\TempDir;

describe('repoIdentity', function () {
    beforeEach(function () {
        $this->dir = TempDir::create('trellis-identity-');
    });

    afterEach(function () {
        TempDir::remove($this->dir);
    });

    test('is stable across path spellings and symlinks of the same directory', function () {
        $base = AuditStore::repoIdentity($this->dir);
        expect(AuditStore::repoIdentity("{$this->dir}/."))->toBe($base);
        expect(AuditStore::repoIdentity("{$this->dir}/"))->toBe($base);
        expect(AuditStore::repoIdentity(str_replace('/', DIRECTORY_SEPARATOR, $this->dir)))->toBe($base);

        $link = dirname($this->dir) . '/trellis-identity-link-' . getmypid();
        set_error_handler(static fn(): bool => true);
        try {
            $linked = symlink($this->dir, $link);
        } finally {
            restore_error_handler();
        }
        if (!$linked && PHP_OS_FAMILY === 'Windows') {
            // Unprivileged Windows users cannot create symlinks; a directory
            // junction is the reparse point PHP's realpath() follows the same way.
            $native = static fn(string $path): string => str_replace('/', '\\', $path);
            exec('cmd /c mklink /J "' . $native($link) . '" "' . $native($this->dir) . '"', $output, $code);
            $linked = $code === 0;
        }
        if (!$linked) {
            $this->markTestSkipped('directory links are not permitted for this user on this platform');
        }
        try {
            expect(AuditStore::repoIdentity($link))->toBe($base);
        } finally {
            is_dir($link) && PHP_OS_FAMILY === 'Windows' ? rmdir($link) : unlink($link);
        }
    });

    test('unrelated directories with the same basename never collide', function () {
        $a = "{$this->dir}/a/proj";
        $b = "{$this->dir}/b/proj";
        mkdir($a, 0777, true);
        mkdir($b, 0777, true);

        $idA = AuditStore::repoIdentity($a);
        $idB = AuditStore::repoIdentity($b);
        expect($idA)->not->toBe($idB);
        // The human-readable label stays the shared basename; the hash separates them.
        expect($idA)->toStartWith('proj#')
            ->and($idB)->toStartWith('proj#');
    });

    test('labels the identity with the root basename only (trellis-php: never the audited manifest)', function () {
        $identity = AuditStore::repoIdentity($this->dir);
        expect($identity)->toBe(basename(str_replace('\\', '/', (string) realpath($this->dir))) . '#'
            . substr(hash('sha256', str_replace('\\', '/', (string) realpath($this->dir))), 0, 12));
    });

    test('a nonexistent path still derives a deterministic identity', function () {
        $missing = "{$this->dir}/gone";
        expect(AuditStore::repoIdentity($missing))->toBe(AuditStore::repoIdentity($missing))
            ->and(AuditStore::repoIdentity($missing))->toMatch('/^gone#[0-9a-f]{12}$/');
    });
});
