<?php

declare(strict_types=1);

/*
 * Trellis\Support\Untrusted — the guards for workspace text shown in a
 * terminal, a CI log, a Markdown PR comment or the JSON report (no upstream
 * file: a trellis-php hardening).
 */

use Trellis\Support\Untrusted;

describe('Untrusted::visible', function () {
    test('shows terminal controls instead of acting on them', function () {
        $shown = Untrusted::visible("\x1b]0;PWNED\x07\x1b[31mRED\r\nFAKE LINE\xc2\x9b2J\x7f");
        expect($shown)->toBe('\x1b]0;PWNED\x07\x1b[31mRED\r\nFAKE LINE\u{9b}2J\x7f')
            ->and(preg_match('/[\x00-\x1f\x7f]/', $shown))->toBe(0);
    });

    test('shows bidi overrides and line separators by code point', function () {
        expect(Untrusted::visible("a\u{202E}b\u{2028}c\u{2066}d"))->toBe('a\u{202e}b\u{2028}c\u{2066}d');
    });

    test('keeps a value from starting a GitHub Actions workflow command', function () {
        expect(Untrusted::visible('::error file=x::forged'))->toBe('\x3a:error file=x::forged')
            ->and(Untrusted::visible('  ::add-mask::x'))->toBe('  \x3a:add-mask::x')
            ->and(Untrusted::visible('a ##[error]b'))->toBe('a #\x23[error]b')
            ->and(Untrusted::visible('Foo::bar'))->toBe('Foo::bar');
    });

    test('changes nothing when applied twice', function () {
        $once = Untrusted::visible("::x\x1b[0m ##[y]\u{202E}");
        expect(Untrusted::visible($once))->toBe($once);
    });

    test('maps every string of a nested array and keeps its keys', function () {
        expect(Untrusted::visibleDeep(['a' => ["x\ny", 3], "k\n" => null]))->toBe(['a' => ['x\ny', 3], "k\n" => null]);
    });
});

describe('Untrusted::markdown', function () {
    test('escapes HTML, links, images, fences, comments and table breaks', function () {
        $md = Untrusted::markdown('x | <img src=x onerror=alert(1)> [click](https://e.example) ![t](p.png) ``` <!-- *b* _i_ # & ~ $');
        expect($md)->toBe('x \| \<img src=x onerror=alert\(1\)\> \[click\]\(https://e.example\) \!\[t\]\(p.png\) \`\`\` \<\!-- \*b\* \_i\_ \# \& \~ \$');
    });

    test('breaks every @mention with a zero-width space', function () {
        expect(Untrusted::markdown('ping @octocat and @org/team'))->toBe("ping @\u{200B}octocat and @\u{200B}org/team");
    });

    test('puts a value on one line with no control character', function () {
        expect(Untrusted::markdown("a\nb\x1b[31m"))->toBe('a\\\\nb\\\\x1b\\[31m');
    });
});

describe('Untrusted::codeSpan', function () {
    test('fences a value longer than its longest backtick run', function () {
        expect(Untrusted::codeSpan('a`b``c'))->toBe('```a`b``c```')
            ->and(Untrusted::codeSpan('`edge`'))->toBe('`` `edge` ``')
            ->and(Untrusted::codeSpan('plain'))->toBe('`plain`')
            ->and(Untrusted::codeSpan(''))->toBe('` `');
    });

    test('escapes a pipe so a table cell never splits', function () {
        expect(Untrusted::codeSpan('a|b'))->toBe('`a\|b`');
    });
});

describe('Untrusted::guardStream', function () {
    test('escapes raw controls but keeps LF and TAB', function () {
        expect(Untrusted::guardStream("a\tb\nc\x1b[2J\rd\xc2\x9b"))->toBe("a\tb\nc\\u001b[2J\\u000dd\\u009b");
    });

    test('defuses a line that starts a workflow command', function () {
        expect(Untrusted::guardStream("ok\n::error::x\n  ::warning::y\nFoo::bar"))
            ->toBe("ok\n\\u003a:error::x\n  \\u003a:warning::y\nFoo::bar");
    });

    test('keeps a JSON document a JSON document with the same value', function () {
        $json = json_encode(['a' => "del\x7f c1\u{85}"], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $guarded = Untrusted::guardStream($json);
        expect($guarded)->not->toContain("\x7f")
            ->and(json_decode($guarded, true, 512, JSON_THROW_ON_ERROR))->toBe(['a' => "del\x7f c1\u{85}"]);
    });

    test('returns clean text unchanged', function () {
        expect(Untrusted::guardStream("trellis audit · x\n  metric  1\n"))->toBe("trellis audit · x\n  metric  1\n");
    });
});

describe('Untrusted::text', function () {
    test('replaces invalid UTF-8 and bounds the length', function () {
        expect(Untrusted::text("\xff\xfe ok"))->toBe("\u{FFFD}\u{FFFD} ok");
        $long = Untrusted::text(str_repeat('a', Untrusted::MAX_TEXT + 10));
        expect(strlen($long))->toBeLessThan(Untrusted::MAX_TEXT + 40)
            ->and($long)->toEndWith('… [10 more bytes not shown]');
    });

    test('maps every string of a nested array', function () {
        expect(Untrusted::textDeep(['s' => "\xff", 'n' => [1, "\xfe"]]))->toBe(['s' => "\u{FFFD}", 'n' => [1, "\u{FFFD}"]]);
    });
});
