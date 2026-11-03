<?php

declare(strict_types=1);

use Trellis\Safeguards\CiFiles;
use Trellis\Tests\Safeguards\Support\Links;
use Trellis\Tests\Support\TempDir;

// How CiFiles reads the files of a CI configuration: the size limit of one file, the budget of one inspection, and a
// path found by its exact name and through no symlink.
// No upstream test: CiFiles has no upstream file.

/** A file of exactly `$size` bytes (sparse where the filesystem allows it). */
function ciFileOfSize(string $path, int $size): void
{
    $handle = fopen($path, 'w');
    ftruncate($handle, $size);
    fclose($handle);
}

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-');
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('read', function () {
    test('an absent file is null and a small file is read', function () {
        file_put_contents($this->repo . '/a.yml', 'x: 1');
        $files = new CiFiles();
        expect($files->read($this->repo, 'missing.yml'))->toBeNull()
            ->and($files->read($this->repo, 'a.yml'))->toBe(['text' => 'x: 1']);
    });

    test('a file of exactly the per-file limit is read and one byte more is refused by size', function () {
        ciFileOfSize($this->repo . '/limit.yml', CiFiles::MAX_BYTES);
        ciFileOfSize($this->repo . '/over.yml', CiFiles::MAX_BYTES + 1);
        $files = new CiFiles();
        expect($files->read($this->repo, 'limit.yml'))->toHaveKey('text')
            ->and($files->read($this->repo, 'over.yml'))->toBe(['issue' => 'exceeds the 1048576-byte limit; not read']);
    });

    test('the aggregate budget allows exactly 8 MiB of files and refuses the next byte', function () {
        $files = new CiFiles();
        for ($i = 0; $i < 8; $i++) {
            ciFileOfSize($this->repo . "/f{$i}.yml", CiFiles::MAX_BYTES);
            expect($files->read($this->repo, "f{$i}.yml"))->toHaveKey('text');
        }
        file_put_contents($this->repo . '/last.yml', 'x');
        $refused = $files->read($this->repo, 'last.yml');
        expect($refused)->toBe(['issue' => 'not read: the CI files of this repository exceed the 8388608-byte budget']);
    });

    test('a refused file does not count against the budget, and each inspection has its own', function () {
        $files = new CiFiles();
        ciFileOfSize($this->repo . '/over.yml', CiFiles::MAX_BYTES + 1);
        for ($i = 0; $i < 7; $i++) {
            ciFileOfSize($this->repo . "/f{$i}.yml", CiFiles::MAX_BYTES);
            $files->read($this->repo, "f{$i}.yml");
        }
        $files->read($this->repo, 'over.yml');
        ciFileOfSize($this->repo . '/f7.yml', CiFiles::MAX_BYTES);
        expect($files->read($this->repo, 'f7.yml'))->toHaveKey('text')
            ->and((new CiFiles())->read($this->repo, 'f7.yml'))->toHaveKey('text');
    });
});

describe('a path a CI file names', function () {
    test('is found by its exact name, part by part, on every system', function () {
        TempDir::write($this->repo, ['ci/a.yml' => "a: 1\n", '.gitlab-ci.yml' => "b: 1\n"]);
        $files = new CiFiles();
        expect($files->exact($this->repo, 'ci/a.yml'))->toBeTrue()
            ->and($files->exact($this->repo, 'CI/a.yml'))->toBeFalse()
            ->and($files->exact($this->repo, 'ci/A.yml'))->toBeFalse()
            ->and($files->exact($this->repo, 'ci/a.yml.'))->toBeFalse()
            ->and($files->exact($this->repo, './ci/a.yml'))->toBeFalse()
            ->and($files->exact($this->repo, 'ci/../ci/a.yml'))->toBeFalse()
            ->and($files->read($this->repo, '.GITLAB-CI.yml'))->toBeNull()
            ->and($files->read($this->repo, '.gitlab-ci.yml'))->toBe(['text' => "b: 1\n"]);
    });

    test('is not read through a symlink, where the system has them', function () {
        TempDir::write($this->repo, ['other.yml' => "variables:\n  FOO: \"1\"\n", 'ci/.keep' => '']);
        try {
            Links::orSkip("{$this->repo}/other.yml", "{$this->repo}/ci/a.yml");
            $files = new CiFiles();
            expect($files->read($this->repo, 'ci/a.yml', false, true))->toBeNull()
                ->and($files->read($this->repo, 'ci/a.yml'))->toBe(['text' => "variables:\n  FOO: \"1\"\n"]);
        } finally {
            // the link may outlive its target in the clean-up, whose chmod() then warns on Linux
            set_error_handler(static fn(): bool => true);
            try {
                TempDir::remove($this->repo);
            } finally {
                restore_error_handler();
            }
        }
    });
});
