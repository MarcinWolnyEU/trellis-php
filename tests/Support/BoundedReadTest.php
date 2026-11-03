<?php

declare(strict_types=1);

/*
 * Trellis\Support\BoundedRead — the capped, contained read of one workspace
 * file (no upstream peer: a trellis-php hardening).
 */

use Trellis\Support\BoundedRead;
use Trellis\Tests\Safeguards\Support\Links;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->root = TempDir::create('trellis-bounded-');
    $this->outside = TempDir::create('trellis-bounded-outside-');
});

afterEach(function () {
    TempDir::remove($this->root);
    TempDir::remove($this->outside);
});

describe('BoundedRead::file', function () {
    test('returns the bytes of a regular file inside the root', function () {
        file_put_contents($this->root . '/composer.json', '{"name": "acme/x"}');
        expect(BoundedRead::file($this->root, $this->root . '/composer.json'))->toBe('{"name": "acme/x"}');
    });

    test('returns null for an absent file or a directory', function () {
        mkdir($this->root . '/dir');
        expect(BoundedRead::file($this->root, $this->root . '/absent.json'))->toBeNull()
            ->and(BoundedRead::file($this->root, $this->root . '/dir'))->toBeNull();
    });

    test('returns null for a file over the cap and reads one at the cap', function () {
        file_put_contents($this->root . '/big.txt', str_repeat('x', 11));
        file_put_contents($this->root . '/fits.txt', str_repeat('x', 10));
        expect(BoundedRead::file($this->root, $this->root . '/big.txt', 10))->toBeNull()
            ->and(BoundedRead::file($this->root, $this->root . '/fits.txt', 10))->toBe(str_repeat('x', 10));
    });

    test('returns null for a symlink that resolves outside the root and follows one inside it', function () {
        file_put_contents($this->outside . '/secret.json', '{"token": "s3cr3t"}');
        file_put_contents($this->root . '/real.json', '{}');
        Links::orSkip($this->outside . '/secret.json', $this->root . '/composer.json');
        Links::orSkip($this->root . '/real.json', $this->root . '/inside.json');
        expect(BoundedRead::file($this->root, $this->root . '/composer.json'))->toBeNull()
            ->and(BoundedRead::file($this->root, $this->root . '/inside.json'))->toBe('{}');
    });
});
