<?php

declare(strict_types=1);

use Trellis\Tests\Safeguards\Support\Levels;

// No upstream test: the frozen repositories of `Fixtures/ci-repositories/*.txt`, each read at its pinned level. A block of a file is
// `<label> => <level>` and the files of one repository (`Levels::repositories()`); a label starts with the CI the repository is for.

foreach ([
    'gating-keys' => 'the key lists of every CI',
    'config-probes' => 'key probes, includes, triggers, patterns and refusals',
    'regex-dialects' => 'patterns that RE2, Ruby and PCRE read differently',
] as $file => $subject) {
    describe("{$subject}: each repository reads at its pinned level", function () use ($file) {
        foreach (Levels::repositories((string) file_get_contents(__DIR__ . "/Fixtures/ci-repositories/{$file}.txt")) as $label => [$level, $files]) {
            test("reads {$label} as {$level}", function () use ($level, $files) {
                expect(Levels::of($files))->toBe($level);
            });
        }
    });
}
