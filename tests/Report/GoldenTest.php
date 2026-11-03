<?php

declare(strict_types=1);

/*
 * Byte parity with upstream (no upstream peer file): every case of the golden
 * catalogue renders exactly the text upstream's own renderers
 * (src/report/*.ts @ 5dc9442) produced for the same input — terminal,
 * Markdown and JSON for audit reports, terminal and Markdown for comparisons.
 * Regeneration recipe: docs/parity/report.md §4.
 *
 * trellis-php hardening (docs/parity/report.md §2): the terminal views show a
 * newline inside a value as `\n` and the Markdown views escape every
 * Markdown/HTML-significant character of a value and put a zero-width space
 * after `@`. The goldens stay upstream's bytes; each view is compared exactly
 * after undoing only those documented transforms ({@see reportUnhardened()}),
 * so every other byte — layout, padding, order, numbers — still has to match.
 */

use Trellis\Report\AuditJson;
use Trellis\Report\AuditMarkdown;
use Trellis\Report\AuditTerminal;
use Trellis\Report\CompareRender;
use Trellis\Tests\Report\Fixtures\GoldenCases;

/** The golden text at `$relative`, with line endings normalized (renderers never emit `\r`). */
function reportGolden(string $relative): string
{
    $path = __DIR__ . '/__golden__/' . $relative;
    expect(is_file($path))->toBeTrue("missing golden file {$relative}");

    return str_replace("\r\n", "\n", (string) file_get_contents($path));
}

/**
 * `$text` with the hardening transforms undone: Markdown backslash escapes removed (upstream escapes `|` too, so the
 * golden is passed through the same function), the zero-width space after `@` dropped, and a shown `\n` turned back
 * into what upstream printed — a raw newline in a terminal view, a space in a Markdown cell or list item.
 */
function reportUnhardened(string $text, bool $markdown): string
{
    if (!$markdown) {
        return str_replace('\\n', "\n", $text);
    }
    $unescaped = (string) preg_replace('/\\\\([\\\\`*_\[\]()<>!#|&~$])/', '$1', $text);

    return str_replace(['\\n', "@\u{200B}"], [' ', '@'], $unescaped);
}

describe('audit renderers match upstream byte for byte', function () {
    foreach (GoldenCases::audits() as $name => $case) {
        test("renders the {$name} terminal view", function () use ($name, $case) {
            expect(reportUnhardened(AuditTerminal::renderAuditTerminal($case['report'], $case['options']), false))
                ->toBe(reportGolden("audit/{$name}.terminal.txt"));
        });

        test("renders the {$name} Markdown view", function () use ($name, $case) {
            expect(reportUnhardened(AuditMarkdown::renderAuditMarkdown($case['report'], $case['options']), true))
                ->toBe(reportUnhardened(reportGolden("audit/{$name}.md"), true));
        });

        test("renders the {$name} JSON document", function () use ($name, $case) {
            expect(AuditJson::renderAuditJson($case['report']))->toBe(reportGolden("audit/{$name}.json"));
        });
    }
});

describe('comparison renderers match upstream byte for byte', function () {
    foreach (GoldenCases::comparisons() as $name => $case) {
        test("renders the {$name} terminal view", function () use ($name, $case) {
            expect(reportUnhardened(CompareRender::renderComparisonTerminal(
                $case['comparison'],
                $case['baseline'],
                $case['current'],
                $case['options'],
            ), false))->toBe(reportGolden("compare/{$name}.terminal.txt"));
        });

        test("renders the {$name} Markdown view", function () use ($name, $case) {
            expect(reportUnhardened(CompareRender::renderComparisonMarkdown(
                $case['comparison'],
                $case['baseline'],
                $case['current'],
                $case['options'],
            ), true))->toBe(reportUnhardened(reportGolden("compare/{$name}.md"), true));
        });
    }
});
