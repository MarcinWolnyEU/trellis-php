<?php

declare(strict_types=1);

/*
 * The renderers' JavaScript string semantics (no upstream peer file):
 * column widths count UTF-16 code units like `String.prototype.length`,
 * `trimStart` strips JavaScript's whitespace set, and Markdown cells escape
 * pipes and flatten newlines exactly like upstream's `cell()`.
 */

use Trellis\Report\Text;

describe('Text', function () {
    test('measures length in UTF-16 code units, as JavaScript does', function () {
        expect(Text::length('abc'))->toBe(3)
            ->and(Text::length('é'))->toBe(1)
            ->and(Text::length('→'))->toBe(1)
            ->and(Text::length('😀'))->toBe(2)
            ->and(Text::length(''))->toBe(0);
    });

    test('pads columns by code units, never truncating a longer value', function () {
        expect(Text::pad('é', 3))->toBe('é  ')
            ->and(Text::pad('😀', 3))->toBe('😀 ')
            ->and(Text::pad('abcd', 3))->toBe('abcd')
            ->and(Text::padStart('7', 3))->toBe('  7')
            ->and(Text::padStart('1234', 3))->toBe('1234');
    });

    test('computes a column width with its floor', function () {
        expect(Text::columnWidth(5, []))->toBe(5)
            ->and(Text::columnWidth(5, ['production', 'test']))->toBe(10);
    });

    // trellis-php hardening: upstream escapes only `|` and flattens newlines; every Markdown-significant character is
    // escaped and a newline is shown as `\n` (docs/parity/report.md).
    test('escapes Markdown and shows newlines as text in table cells', function () {
        expect(Text::cell("a | b\nc"))->toBe('a \\| b\\\\nc')
            ->and(Text::cell('a\\|b'))->toBe('a\\\\\\|b')
            ->and(Text::cell('<b>@x</b> [l](u)'))->toBe("\\<b\\>@\u{200B}x\\</b\\> \\[l\\]\\(u\\)");
    });

    test('trims leading JavaScript whitespace only', function () {
        expect(Text::trimStart("  \t caveat"))->toBe('caveat')
            ->and(Text::trimStart("\u{00A0}\u{3000}\u{FEFF}x "))->toBe('x ')
            ->and(Text::trimStart("\u{200B}x"))->toBe("\u{200B}x");
    });
});
