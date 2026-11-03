<?php

declare(strict_types=1);

use Trellis\Scripts\ScriptSupport;
use Trellis\Tests\Support\TempDir;

require_once __DIR__ . '/../../scripts/lib/ScriptSupport.php';

describe('ScriptSupport', function () {
    test('parseArgs handles value, list, bool and bare arguments', function () {
        $args = ScriptSupport::parseArgs(
            ['report.xml', '--budget', 'a.json', '--root', 'src', '--junit', '--root', 'scripts', '--budget', 'b.json', '--unknown'],
            ['--budget' => 'value', '--root' => 'list', '--junit' => 'bool'],
        );
        expect($args)->toBe(['' => ['report.xml'], '--budget' => 'b.json', '--root' => ['src', 'scripts'], '--junit' => true])
            ->and(ScriptSupport::value($args, '--budget'))->toBe('b.json')
            ->and(ScriptSupport::value($args, '--missing'))->toBeNull()
            ->and(ScriptSupport::values($args, '--root'))->toBe(['src', 'scripts'])
            ->and(ScriptSupport::values($args, '--missing'))->toBe([]);
    });

    test('parseArgs ignores a value flag with no value', function () {
        expect(ScriptSupport::parseArgs(['--budget'], ['--budget' => 'value']))->toBe([]);
    });

    test('walk yields files depth-first in sorted order, skipping excluded segments', function () {
        $root = TempDir::create('script-support-');
        try {
            TempDir::write($root, ['b.php' => '', 'a/z.php' => '', 'a/b/y.php' => '', 'vendor/x.php' => '', 'a/__golden__/g.php' => '']);
            $files = array_map(fn(string $f): string => ScriptSupport::relative($root, $f), iterator_to_array(ScriptSupport::walk($root), false));
            expect($files)->toBe(['a/b/y.php', 'a/z.php', 'b.php']);
            expect(iterator_to_array(ScriptSupport::walk("{$root}/missing"), false))->toBe([]);
        } finally {
            TempDir::remove($root);
        }
    });

    test('phpFiles yields repo-relative PHP files under the roots, skipping excluded segments and prefixes', function () {
        $root = TempDir::create('script-support-');
        try {
            TempDir::write($root, ['src/a.php' => '', 'src/b.txt' => '', 'src/skip/c.php' => '', 'src/Fixtures/d.php' => '', 'tests/e.php' => '']);
            $files = iterator_to_array(ScriptSupport::phpFiles($root, ['src', 'tests', 'missing'], ['Fixtures'], ['src/skip/']));
            expect(array_keys($files))->toBe(['src/a.php', 'tests/e.php'])
                ->and($files['src/a.php'])->toBe("{$root}/src/a.php")
                ->and(ScriptSupport::hasPrefix('src/skip/c.php', ['tests/', 'src/']))->toBeTrue()
                ->and(ScriptSupport::hasPrefix('src/a.php', []))->toBeFalse();
        } finally {
            TempDir::remove($root);
        }
    });

    test('isJsonObject accepts string-keyed and empty arrays only', function () {
        expect(ScriptSupport::isJsonObject(['a' => 1]))->toBeTrue()
            ->and(ScriptSupport::isJsonObject([]))->toBeTrue()
            ->and(ScriptSupport::isJsonObject([1]))->toBeFalse()
            ->and(ScriptSupport::isJsonObject('x'))->toBeFalse()
            ->and(ScriptSupport::isJsonObject(null))->toBeFalse();
    });

    test('writeIfChanged writes only changed text and never on a dry run', function () {
        $root = TempDir::create('script-support-');
        try {
            $path = "{$root}/data.json";
            expect(ScriptSupport::writeIfChanged($path, "a\n", true))->toBe('would change')
                ->and(is_file($path))->toBeFalse()
                ->and(ScriptSupport::writeIfChanged($path, "a\n", false))->toBe('updated')
                ->and((string) file_get_contents($path))->toBe("a\n")
                ->and(ScriptSupport::writeIfChanged($path, "a\n", false))->toBe('unchanged')
                ->and(ScriptSupport::writeIfChanged($path, "b\n", true))->toBe('would change')
                ->and((string) file_get_contents($path))->toBe("a\n");
        } finally {
            TempDir::remove($root);
        }
    });

    test('relative and resolve normalize separators and keep absolute paths', function () {
        expect(ScriptSupport::relative('C:\\repo\\', 'C:\\repo\\src\\A.php'))->toBe('src/A.php')
            ->and(ScriptSupport::relative('/repo', '/elsewhere/A.php'))->toBe('/elsewhere/A.php')
            ->and(ScriptSupport::resolve('/repo', 'src'))->toBe('/repo/src')
            ->and(ScriptSupport::resolve('/repo', '/abs/src'))->toBe('/abs/src')
            ->and(ScriptSupport::resolve('/repo', 'C:\\abs'))->toBe('C:\\abs');
    });

    test('decodeObject and readJson reject non-objects and missing files', function () {
        expect(ScriptSupport::decodeObject('{"a": 1}', 'x'))->toBe(['a' => 1])
            ->and(fn() => ScriptSupport::decodeObject('{nope', 'x.json'))->toThrow(RuntimeException::class, 'x.json: invalid JSON')
            ->and(fn() => ScriptSupport::decodeObject('42', 'x.json'))->toThrow(RuntimeException::class, 'expected a JSON object')
            ->and(fn() => ScriptSupport::readJson('/nonexistent/x.json'))->toThrow(RuntimeException::class, 'file not found');
    });

    test('loadComposerScripts normalizes bodies and tolerates a missing manifest', function () {
        $root = TempDir::create('script-support-');
        try {
            TempDir::write($root, ['composer.json' => '{"scripts": {"a": "x", "b": ["y", "@a"], "c": [1, "z"]}}']);
            expect(ScriptSupport::loadComposerScripts("{$root}/composer.json"))->toBe(['a' => ['x'], 'b' => ['y', '@a'], 'c' => ['z']])
                ->and(ScriptSupport::loadComposerScripts("{$root}/missing.json"))->toBe([]);
        } finally {
            TempDir::remove($root);
        }
    });

    test('fixed renders JS toFixed-style decimals', function () {
        expect(ScriptSupport::fixed(1.25, 1))->toBe('1.3')
            ->and(ScriptSupport::fixed(97.0, 2))->toBe('97.00')
            ->and(ScriptSupport::fixed(-0.5, 2))->toBe('-0.50');
    });

    test('scanOptions maps the ratchet CLI onto scan options, dropping absent flags', function () {
        expect(ScriptSupport::scanOptions(['--budget', 'b.json', '--root', 'src', '--root', 'tests'], 'budgetPath'))
            ->toBe(['budgetPath' => 'b.json', 'scanRoots' => ['src', 'tests']])
            ->and(ScriptSupport::scanOptions([], 'budgetsPath'))->toBe([]);
    });

    test('ratchetVerdict passes clean, and fails on failures or stale entries alone', function () {
        $err = fopen('php://memory', 'w+');
        ob_start();
        $clean = ScriptSupport::ratchetVerdict(['stale:', [], 'fix stale'], ['failed:', [], 'fix it'], 'all good', $err);
        $out = (string) ob_get_clean();
        $failed = ScriptSupport::ratchetVerdict(['stale:', [], 'fix stale'], ['failed:', ['a.php: too big'], 'fix it'], 'ok', $err);
        $stale = ScriptSupport::ratchetVerdict(['stale:', ['gone.php'], 'fix stale'], ['failed:', [], 'fix it'], 'ok', $err);
        rewind($err);
        expect($clean)->toBe(0)
            ->and($out)->toBe("all good\n")
            ->and($failed)->toBe(1)
            ->and($stale)->toBe(1)
            ->and((string) stream_get_contents($err))->toBe("failed:\n  a.php: too big\n\nfix it\nstale:\n  - gone.php\nfix stale\n\n");
    });

    test('isMain is false for an included script', function () {
        expect(ScriptSupport::isMain(dirname(__DIR__, 2) . '/scripts/lib/ScriptSupport.php'))->toBeFalse();
    });
});
