<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Trellis\Support\Path;
use WeakMap;

/**
 * The files Pest loads on every run of its default test directory (no upstream file; the Pest arch entry of {@see ToolCatalog}).
 *
 * Pest 4's `Bootstrappers\BootFiles` loads, before any test runs, `tests/Expectations.php`, `tests/Helpers.php` and
 * `tests/Pest.php`, every `.php` file below `tests/Expectations/` and `tests/Helpers/` (`STRUCTURE`: a directory of any of
 * the five names is walked, a file of any of them loaded), and every `.php` file below `tests/` that is named `Datasets.php`
 * or sits inside a `Datasets` directory (`bootDatasets()`, `DatasetInfo`). {@see self::problem()} reads each one as
 * {@see PestArch::loadedProblem()} does, and the first that may skip, filter or end the tests keeps every arch file from
 * being credited. So does one it cannot read: a boot file over {@see PestArch::MAX_BYTES} or not valid UTF-8, more than
 * {@see self::MAX_FILES} of them, a link below `tests/`, or a `tests/` of more than {@see self::MAX_ENTRIES} entries (the walk
 * stops there). Names are compared byte for byte, as Pest compares them on the file system of a CI runner. The answer is
 * worked out once per context.
 */
final class PestBoot
{
    /** Pest's default test directory (`--test-directory` changes it; {@see PestRuns} credits no run that passes it). */
    public const TESTS = 'tests';
    /** The most entries below `tests/` the walk lists. */
    public const MAX_ENTRIES = 4096;
    /** The most boot files read. */
    public const MAX_FILES = 32;
    /** `BootFiles::STRUCTURE`: what Pest loads below the test directory, each a file, or a directory whose `.php` files it loads. */
    private const STRUCTURE = ['Expectations', 'Expectations.php', 'Helpers', 'Helpers.php', 'Pest.php'];
    /** `DatasetInfo::DATASETS_FILE_NAME` and `DATASETS_DIR_NAME`. */
    private const DATASETS_FILE = 'Datasets.php';
    private const DATASETS_DIR = 'Datasets';
    private const UNREAD = ' (the files Pest loads on every run are not read)';

    /** @var WeakMap<SafeguardContext, array{0: string|null}>|null the answer for each context */
    private static ?WeakMap $memo = null;

    /** Why the files every run loads keep any arch file from being credited, as a clause for a note, or `null`. */
    public static function problem(SafeguardContext $ctx): ?string
    {
        self::$memo ??= new WeakMap();

        return (self::$memo[$ctx] ??= [self::find($ctx)])[0];
    }

    private static function find(SafeguardContext $ctx): ?string
    {
        $files = ExactPaths::isDirectory($ctx, self::TESTS) ? self::walk($ctx) : [];
        if (is_string($files)) {
            return $files;
        }
        $boot = array_values(array_filter($files, self::loads(...)));
        if (count($boot) > self::MAX_FILES) {
            return 'Pest loads more than ' . self::MAX_FILES . ' files below ' . self::TESTS . '/ on every run, which are not read';
        }
        foreach ($boot as $file) {
            $problem = self::fileProblem($ctx, $file);
            if ($problem !== null) {
                return $problem;
            }
        }

        return null;
    }

    private static function fileProblem(SafeguardContext $ctx, string $file): ?string
    {
        $text = $ctx->escapes($file) ? null : $ctx->readText($file);
        if ($text === null || strlen($text) > PestArch::MAX_BYTES) {
            return "{$file} is not read";
        }
        $problem = PestArch::loadedProblem($text);

        return $problem === null ? null : "{$file} {$problem}";
    }

    /**
     * Whether Pest loads the file `$file` below `tests/` on every run (`tests/Helpers/a.php`, `tests/Unit/Datasets/b.php`).
     */
    private static function loads(string $file): bool
    {
        $parts = explode('/', substr($file, strlen(self::TESTS) + 1));
        $base = array_pop($parts);

        return str_ends_with($base, '.php')
            && (in_array($parts[0] ?? $base, self::STRUCTURE, true) || $base === self::DATASETS_FILE || in_array(self::DATASETS_DIR, $parts, true));
    }

    /**
     * Every file below `tests/`, breadth first, or why they are not listed.
     *
     * @return list<string>|string
     */
    private static function walk(SafeguardContext $ctx): array|string
    {
        $files = [];
        $queue = [self::TESTS];
        $entries = 0;
        while (($dir = array_shift($queue)) !== null) {
            $names = self::listing($ctx, $dir);
            $entries += count($names ?? []);
            if ($names === null || $entries > self::MAX_ENTRIES) {
                return ($names === null ? "{$dir} is not listed" : self::TESTS . '/ has more than ' . self::MAX_ENTRIES . ' entries') . self::UNREAD;
            }
            foreach ($names as $name) {
                $rel = "{$dir}/{$name}";
                if (is_link(Path::join($ctx->root, $rel))) {
                    return "{$rel} is a link" . self::UNREAD;
                }
                if (is_dir(Path::join($ctx->root, $rel))) {
                    $queue[] = $rel;
                } else {
                    $files[] = $rel;
                }
            }
        }

        return $files;
    }

    /**
     * The names in a directory below the root, sorted byte for byte, without `.` and `..`; `null` when it cannot be listed.
     *
     * @return list<string>|null
     */
    private static function listing(SafeguardContext $ctx, string $dir): ?array
    {
        // (a directory that resolves outside the root is never listed: `tests/` may be a link)
        $abs = Path::join($ctx->root, $dir);
        $names = ConfigText::inside($ctx->root, $abs) ? @scandir($abs, SCANDIR_SORT_NONE) : false;
        if ($names === false) {
            return null;
        }
        $names = array_values(array_diff($names, ['.', '..']));
        usort($names, strcmp(...));

        return $names;
    }
}
