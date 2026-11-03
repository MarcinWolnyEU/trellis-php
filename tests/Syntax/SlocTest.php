<?php

declare(strict_types=1);

use Trellis\Syntax\Parse;
use Trellis\Syntax\Sloc;
use Trellis\Syntax\SyntaxWork;

/** Line counts for `$text` parsed as one shared parse. */
function syntaxLinesOf(string $text): array
{
    return Sloc::countLines(Parse::parseSource('a.php', $text)->sourceFile);
}

describe('countLines basic classification', function () {
    test('splits code, comment-only and blank lines and always sums to total', function () {
        $counts = syntaxLinesOf(implode("\n", [
            '<?php', // blank (open tag only)
            '// header', // commentOnly
            '', // blank
            '$a = 1; // tail', // code
            '   ', // blank (whitespace only)
            'echo $a;', // code
        ]));
        expect($counts)->toBe(['total' => 6, 'code' => 2, 'commentOnly' => 1, 'blank' => 3]);
    });

    test('counts a trailing newline as a final blank line', function () {
        expect(syntaxLinesOf("<?php \$a = 1;\n"))->toBe(['total' => 2, 'code' => 1, 'commentOnly' => 0, 'blank' => 1]);
    });

    test('classifies an empty file as one blank line', function () {
        expect(syntaxLinesOf(''))->toBe(['total' => 1, 'code' => 0, 'commentOnly' => 0, 'blank' => 1]);
    });
});

describe('countLines documented multiline handling', function () {
    test('counts every line of a multiline string literal as code', function () {
        $counts = syntaxLinesOf(implode("\n", ["<?php \$sql = '", "\tSELECT *", "\tFROM t", "';", '']));
        expect($counts)->toBe(['total' => 5, 'code' => 4, 'commentOnly' => 0, 'blank' => 1]);
    });

    test('counts every line of a heredoc as code', function () {
        $counts = syntaxLinesOf(implode("\n", ['<?php', '$sql = <<<SQL', '  SELECT *', '  FROM t', '  SQL;', '']));
        expect($counts)->toBe(['total' => 6, 'code' => 4, 'commentOnly' => 0, 'blank' => 2]);
    });

    test('counts interior lines of a block comment as comment-only', function () {
        $counts = syntaxLinesOf(implode("\n", ['<?php', '/*', ' * explanation', ' */', '$a = 1;', '/* one-liner */', '']));
        expect($counts)->toBe(['total' => 7, 'code' => 1, 'commentOnly' => 4, 'blank' => 2]);
    });

    test('counts doc comments as comment-only', function () {
        $counts = syntaxLinesOf(implode("\n", ['<?php', '/**', ' * @return int', ' */', 'function f() { return 1; }', '']));
        expect($counts)->toBe(['total' => 6, 'code' => 1, 'commentOnly' => 3, 'blank' => 2]);
    });

    test('keeps comment-looking text inside strings as code', function () {
        $counts = syntaxLinesOf("<?php\n\$s = \"// not a comment\";\n\$t = '/* nor this */';\n\$u = '# nor this';\n");
        expect($counts['code'])->toBe(3)
            ->and($counts['commentOnly'])->toBe(0);
    });

    test('keeps code-looking text inside comments as comments', function () {
        $counts = syntaxLinesOf("<?php\n// \$a = 1;\n/* if (\$x) { y(); } */\n# echo 1;\n");
        expect($counts['code'])->toBe(0)
            ->and($counts['commentOnly'])->toBe(3);
    });

    test('counts a line with both code and a trailing comment as code', function () {
        expect(syntaxLinesOf("<?php \$a = 1; /* tail */\n"))->toBe(['total' => 2, 'code' => 1, 'commentOnly' => 0, 'blank' => 1]);
    });
});

describe('countLines variants', function () {
    test('treats inline HTML and bare tags as non-code, but an echo tag as code', function () {
        $counts = syntaxLinesOf(implode("\n", ['<html>', '<?php echo 1; ?>', '<p><?= $x ?></p>', '</html>', '']));
        expect($counts)->toBe(['total' => 5, 'code' => 2, 'commentOnly' => 0, 'blank' => 3]);
    });

    test('reuses the shared parse line map, so positions agree with ranges', function () {
        $sourceFile = Parse::parseSource('a.php', "<?php\n// c\nfunction f() {}\n")->sourceFile;
        $counts = Sloc::countLines($sourceFile);
        expect($counts['total'])->toBe(count($sourceFile->getLineStarts()))
            ->and($counts['code'])->toBe(1);
    });

    test('classifies CR, CRLF and LF lines exactly as the lexer numbers them', function () {
        $kinds = Sloc::classifyLines(Parse::parseSource('a.php', "<?php\r// c\r\n\$b = 2;\n")->sourceFile);
        expect($kinds)->toBe([Sloc::BLANK, Sloc::COMMENT_ONLY, Sloc::CODE, Sloc::BLANK]);
    });
});

describe('classifyLines work accounting', function () {
    test('reports reserve, charge and release through the optional SyntaxWork seam', function () {
        $work = new class implements SyntaxWork {
            public int $charged = 0;
            /** @var list<array{string, int}> */
            public array $cells = [];

            public function charge(int $units = 1): void
            {
                $this->charged += $units;
            }

            public function reserve(int $cells): void
            {
                $this->cells[] = ['reserve', $cells];
            }

            public function release(int $cells): void
            {
                $this->cells[] = ['release', $cells];
            }
        };
        $sourceFile = Parse::parseSource('a.php', "<?php\n\$a = 1;\n")->sourceFile;
        $kinds = Sloc::classifyLines($sourceFile, $work);
        expect($kinds)->toBe([Sloc::BLANK, Sloc::CODE, Sloc::BLANK])
            ->and($work->cells)->toBe([['reserve', 9], ['release', 6]])
            ->and($work->charged)->toBeGreaterThan(count($sourceFile->tokens));
    });
});
