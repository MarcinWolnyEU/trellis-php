<?php

declare(strict_types=1);

use Trellis\Discovery\Glob;

describe('matchGlob literals', function () {
    test('matches an exact path', function () {
        expect(Glob::matchGlob('src/index.php', 'src/index.php'))->toBeTrue();
    });

    test('does not match a different path or a descendant without a glob', function () {
        expect(Glob::matchGlob('src/generated', 'src/generated/foo.php'))->toBeFalse()
            ->and(Glob::matchGlob('src', 'src/index.php'))->toBeFalse();
    });
});

describe('matchGlob * and ?', function () {
    test("* matches within one segment but never crosses '/'", function () {
        expect(Glob::matchGlob('src/*.php', 'src/index.php'))->toBeTrue()
            ->and(Glob::matchGlob('src/*.php', 'src/deep/index.php'))->toBeFalse();
    });

    test('? matches exactly one character', function () {
        expect(Glob::matchGlob('src/?.php', 'src/a.php'))->toBeTrue()
            ->and(Glob::matchGlob('src/?.php', 'src/ab.php'))->toBeFalse()
            ->and(Glob::matchGlob('src/?.php', 'src/.php'))->toBeFalse();
    });

    test('regex specials in literals match literally', function () {
        expect(Glob::matchGlob('src/foo+bar.(php)', 'src/foo+bar.(php)'))->toBeTrue()
            ->and(Glob::matchGlob('src/foo+bar.(php)', 'src/foo+barr(php)'))->toBeFalse()
            ->and(Glob::matchGlob('src/[a].php', 'src/[a].php'))->toBeTrue()
            ->and(Glob::matchGlob('src/[a].php', 'src/a.php'))->toBeFalse();
    });

    test('anchors at the very end — a trailing newline never matches', function () {
        expect(Glob::matchGlob('src/a.php', "src/a.php\n"))->toBeFalse();
    });

    test('? matches one multibyte character, and invalid UTF-8 never errors', function () {
        expect(Glob::matchGlob('src/?.php', 'src/ż.php'))->toBeTrue()
            ->and(Glob::matchGlob('src/*.php', "src/\xff.php"))->toBeTrue();
    });
});

describe('matchGlob **', function () {
    test('a leading ** matches zero or more segments', function () {
        expect(Glob::matchGlob('**/*Test.php', 'ATest.php'))->toBeTrue()
            ->and(Glob::matchGlob('**/*Test.php', 'src/deep/ATest.php'))->toBeTrue();
    });

    test('a trailing ** matches the base itself and every descendant', function () {
        expect(Glob::matchGlob('src/generated/**', 'src/generated'))->toBeTrue()
            ->and(Glob::matchGlob('src/generated/**', 'src/generated/a/b.php'))->toBeTrue()
            ->and(Glob::matchGlob('src/generated/**', 'src/other/b.php'))->toBeFalse();
    });

    test('a middle ** matches zero or more segments', function () {
        expect(Glob::matchGlob('a/**/b.php', 'a/b.php'))->toBeTrue()
            ->and(Glob::matchGlob('a/**/b.php', 'a/x/y/b.php'))->toBeTrue()
            ->and(Glob::matchGlob('a/**/b.php', 'a/x/y/c.php'))->toBeFalse();
    });

    test('** alone matches everything', function () {
        expect(Glob::matchGlob('**', 'any/path/at/all.php'))->toBeTrue();
    });
});

describe('matchAnyGlob', function () {
    test('true when any pattern matches; false for an empty pattern list', function () {
        expect(Glob::matchAnyGlob(['a/**', 'b/**'], 'b/x.php'))->toBeTrue()
            ->and(Glob::matchAnyGlob([], 'b/x.php'))->toBeFalse();
    });
});

describe('matchGlob cost (trellis-php hardening)', function () {
    test('matches repeated ** in time linear in the pattern and path segments', function () {
        // Upstream's recursion is exponential here: 10 `**` segments against a path 26 directories deep took
        // over 120 s before the memo. The memoized matcher answers in milliseconds; the bound leaves a slow CI
        // runner three orders of magnitude of room.
        $pattern = str_repeat('**/', 10) . 'zz.php';
        $path = implode('/', array_fill(0, 26, 'd')) . '/x.php';
        $alternating = implode('/', array_fill(0, 30, '**/d')) . '/zz.php';
        $deep = implode('/', array_fill(0, 60, 'd')) . '/zz.php';
        $started = hrtime(true);
        expect(Glob::matchGlob($pattern, $path))->toBeFalse()
            ->and(Glob::matchGlob($alternating, $path))->toBeFalse()
            ->and(Glob::matchGlob($alternating, $deep))->toBeTrue()
            ->and(Glob::matchGlob($pattern, 'd/d/zz.php'))->toBeTrue();
        expect((hrtime(true) - $started) / 1e9)->toBeLessThan(5.0);
    });

    test('collapses consecutive ** without changing what matches', function () {
        expect(Glob::matchGlob('a/**/**/b.php', 'a/b.php'))->toBeTrue()
            ->and(Glob::matchGlob('a/**/**/b.php', 'a/x/y/b.php'))->toBeTrue()
            ->and(Glob::matchGlob('**/**', ''))->toBeTrue()
            ->and(Glob::matchGlob('a/**/**', 'a'))->toBeTrue()
            ->and(Glob::matchGlob('a/**/**/c', 'a/b'))->toBeFalse();
    });
});
