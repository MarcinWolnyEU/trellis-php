<?php

declare(strict_types=1);

/*
 * File names a report cannot hold (no upstream peer: upstream's JSON encoder and its renderers take whatever the file
 * system returns). Discovery excludes a PHP file or a directory whose name is not valid UTF-8, holds a backslash or starts
 * with a drive letter, so `audit --json` never fails on it; a control character in a path (a newline, a terminal escape)
 * is shown, not acted on, by the terminal and Markdown renderers.
 *
 * The names cannot be created on NTFS, and a name with a byte that is not UTF-8 cannot be created on APFS either, so the tests
 * that need one probe the file system (TempDir::holdsInvalidUtf8Names()) instead of assuming the OS; the rest run everywhere but
 * Windows.
 */

use Trellis\Discovery\Inventory;
use Trellis\Report\Text;
use Trellis\Tests\Audit\Fixtures\AuditFixtures as F;
use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Support\TempDir;

afterEach(function () {
    if (isset($this->dir)) {
        TempDir::remove($this->dir);
    }
});

/** Write a file whose name is raw bytes (TempDir::write would only take a text name). */
function unrepresentablePut(string $root, string $relative, string $contents): void
{
    $target = $root . '/' . $relative;
    if (!is_dir(dirname($target))) {
        mkdir(dirname($target), 0777, true);
    }
    file_put_contents($target, $contents);
}

describe('Text::visible', function () {
    test('shows a newline, a carriage return and a tab by name', function () {
        expect(Text::visible("src/a\nb\rc\td.php"))->toBe('src/a\nb\rc\td.php');
    });

    test('shows other C0 controls, DEL and C1 controls by code', function () {
        expect(Text::visible("a\x1b[31mb\x00\x7fc"))->toBe('a\x1b[31mb\x00\x7fc')
            ->and(Text::visible("a\u{9b}b\u{85}"))->toBe('a\u{9b}b\u{85}');
    });

    test('leaves printable text, other Unicode and an existing backslash alone', function () {
        expect(Text::visible('src/é/日本/😀 x\y.php'))->toBe('src/é/日本/😀 x\y.php');
    });

    test('leaves a Markdown cell on one row once a path is shown', function () {
        // The cell escapes the backslash of the shown `\n` too (trellis-php Markdown hardening).
        expect(Text::cell('a|' . Text::visible("b\nc")))->toBe('a\|b\\\\nc');
    });
});

describe('names the report cannot encode', function () {
    beforeEach(function () {
        if (PHP_OS_FAMILY === 'Windows') {
            test()->markTestSkipped('NTFS cannot hold invalid UTF-8, a backslash or a control character in a file name');
        }
        $this->dir = TempDir::create('trellis-badname-');
        $this->utf8Names = TempDir::holdsInvalidUtf8Names();
        F::seedFixtureRepo($this->dir, 'sloppy');
    });

    test('discovery excludes an invalid UTF-8 name, a backslash and a drive-letter name, and shows the first with U+FFFD', function () {
        if ($this->utf8Names) {
            unrepresentablePut($this->dir, "src/\xff.php", "<?php\n");
            unrepresentablePut($this->dir, "bad\xfedir/inner.php", "<?php\n");
            unrepresentablePut($this->dir, "notes\xff.txt", "plain\n");
        }
        unrepresentablePut($this->dir, 'src/x\y.php', "<?php\n");
        unrepresentablePut($this->dir, 'C:drive.php', "<?php\n");

        $inventory = Inventory::discoverSourceInventory($this->dir);
        $excluded = array_column($inventory->excluded, 'reason', 'path');

        $expected = ['C:drive.php' => 'unrepresentable-name'];
        if ($this->utf8Names) {
            $expected["bad\u{FFFD}dir"] = 'unrepresentable-name';
        }
        $expected['src/x\y.php'] = 'unrepresentable-name';
        if ($this->utf8Names) {
            $expected["src/\u{FFFD}.php"] = 'unrepresentable-name';
        }
        expect($excluded)->toBe($expected)
            ->and(array_column($inventory->files, 'path'))->not->toContain("src/\xff.php")
            ->and($inventory->unsupported['files'])->toBe(0);
    });

    test('audit --json succeeds and keeps every report path valid', function () {
        if ($this->utf8Names) {
            unrepresentablePut($this->dir, "src/\xff.php", "<?php\n");
        }
        unrepresentablePut($this->dir, 'src/x\y.php', "<?php\n");

        $run = Cli::run(['audit', $this->dir, '--json', '--quiet']);
        expect($run['code'])->toBe(0);
        $report = json_decode($run['stdout'], true, 512, JSON_THROW_ON_ERROR);

        expect($report['sourceCoverage']['excluded']['files'])->toBe($this->utf8Names ? 2 : 1)
            ->and($run['stdout'])->not->toContain('x\\y.php');
    });

    test('a name that is only bad in a directory is excluded once, never walked', function () {
        if (!$this->utf8Names) {
            test()->markTestSkipped('the file system cannot hold a directory whose name is not valid UTF-8 (APFS)');
        }
        unrepresentablePut($this->dir, "lib\xff/a.php", "<?php\n");
        unrepresentablePut($this->dir, "lib\xff/b.php", "<?php\n");

        $inventory = Inventory::discoverSourceInventory($this->dir);

        expect(array_column($inventory->excluded, 'path'))->toBe(["lib\u{FFFD}"]);
    });

    test('the terminal and the Markdown report show a newline or an escape in a path instead of breaking the line or the row', function (string $flag, string $shown) {
        $tangled = (string) file_get_contents($this->dir . '/src/Tangled.php');
        unrepresentablePut($this->dir, "src/Tang\nled\x1b[31m.php", str_replace('Tangled', 'TangledTwo', $tangled));

        $run = Cli::run(array_values(array_filter(['audit', $this->dir, $flag, '--quiet'])));
        expect($run['code'])->toBe(0)
            ->and($run['stdout'])->toContain($shown)
            ->and($run['stdout'])->not->toContain("\x1b")
            ->and($run['stdout'])->not->toContain("Tang\n");
    })->with([
        'terminal' => ['', 'src/Tang\nled\x1b[31m.php'],
        // Markdown also escapes the backslashes and the bracket of the shown text.
        'markdown' => ['--md', 'src/Tang\\\\nled\\\\x1b\\[31m.php'],
    ]);

    test('JSON keeps a control character in a path as a JSON escape', function () {
        $tangled = (string) file_get_contents($this->dir . '/src/Tangled.php');
        unrepresentablePut($this->dir, "src/Tang\nled.php", str_replace('Tangled', 'TangledTwo', $tangled));

        $run = Cli::run(['audit', $this->dir, '--json', '--quiet']);
        expect($run['code'])->toBe(0)
            ->and($run['stdout'])->toContain('src/Tang\nled.php');
    });
});
