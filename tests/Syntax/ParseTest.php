<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Return_;
use Trellis\Syntax\Parse;
use Trellis\Syntax\Types;

describe('parseSource', function () {
    test('parses PHP into the shared statement list with no diagnostics', function () {
        $parsed = Parse::parseSource('src/index.php', "<?php\nconst X = 1;\n");
        expect($parsed->sourceFile->statements)->toHaveCount(1)
            ->and($parsed->sourceFile->fileName)->toBe('src/index.php')
            ->and($parsed->diagnostics)->toBe([]);
    });

    test('sets parent pointers so analyzers can walk upward', function () {
        $statements = Parse::parseSource('a.php', "<?php\nfunction f() { return 1; }\n")->sourceFile->statements;
        $function = $statements[0];
        expect($function)->toBeInstanceOf(Function_::class)
            ->and($function->getAttribute('parent'))->toBeNull()
            ->and($function->stmts[0])->toBeInstanceOf(Return_::class)
            ->and($function->stmts[0]->getAttribute('parent'))->toBe($function);
    });

    test('surfaces syntax errors as located diagnostics instead of throwing', function () {
        $parsed = Parse::parseSource('src/broken.php', "<?php\n\$x = ;\nfunction f() { return 1; }\n");
        expect($parsed->diagnostics)->toHaveCount(1);
        $diagnostic = $parsed->diagnostics[0];
        expect($diagnostic['path'])->toBe('src/broken.php')
            ->and($diagnostic['code'])->toBe(Types::PARSE_ERROR_CODE)
            ->and($diagnostic['message'])->toBe("Syntax error, unexpected ';'")
            ->and($diagnostic['range'])->toBe(['start' => ['line' => 2, 'column' => 6], 'end' => ['line' => 2, 'column' => 7]])
            // The parser recovers: a (partial) tree is still available for analysis.
            ->and(count($parsed->sourceFile->statements))->toBeGreaterThan(0);
    });

    test('locates later-line errors with 1-based positions', function () {
        $diagnostics = Parse::parseSource('b.php', "<?php\n\$ok = 1;\n\nif (\n")->diagnostics;
        expect($diagnostics)->not->toBeEmpty()
            ->and($diagnostics[0]['range']['start'])->toBe(['line' => 5, 'column' => 1])
            ->and($diagnostics[0]['message'])->toBe('Syntax error, unexpected EOF');
    });

    test('an unrecoverable parse yields an empty tree plus its diagnostic', function () {
        $parsed = Parse::parseSource('c.php', "<?php\nfunction f( {\n");
        expect($parsed->sourceFile->statements)->toBe([])
            ->and($parsed->diagnostics)->toHaveCount(1)
            ->and($parsed->diagnostics[0]['range']['start'])->toBe(['line' => 2, 'column' => 13]);
    });

    test('reports lexer errors such as an unterminated comment', function () {
        $diagnostics = Parse::parseSource('d.php', "<?php\n/* unterminated\n")->diagnostics;
        expect($diagnostics)->toHaveCount(1)
            ->and($diagnostics[0]['message'])->toBe('Unterminated comment');
    });

    test('keeps the token list of the parse, ending in the sentinel token', function () {
        $tokens = Parse::parseSource('a.php', "<?php echo 1;\n")->sourceFile->tokens;
        expect($tokens[0]->id)->toBe(T_OPEN_TAG)
            ->and($tokens[1]->id)->toBe(T_ECHO)
            ->and(end($tokens)->id)->toBe(0);
    });
});

describe('name resolution', function () {
    test('resolves class references to fully qualified names, preserving the original', function () {
        $statements = Parse::parseSource('a.php', "<?php\nnamespace App;\nuse Foo\\Bar;\nnew Bar();\nhelper();\n\\strlen('x');\n")
            ->sourceFile->statements;
        $body = $statements[0]->stmts;
        $new = $body[1];
        expect($new)->toBeInstanceOf(Expression::class)
            ->and($new->expr)->toBeInstanceOf(New_::class)
            ->and($new->expr->class)->toBeInstanceOf(FullyQualified::class)
            ->and($new->expr->class->toString())->toBe('Foo\\Bar')
            ->and($new->expr->class->getAttribute('originalName')->toString())->toBe('Bar');

        // Unqualified function calls keep PHP's runtime global fallback: not resolved.
        $call = $body[2]->expr;
        expect($call)->toBeInstanceOf(FuncCall::class)
            ->and($call->name)->not->toBeInstanceOf(FullyQualified::class)
            ->and($call->name->getAttribute('namespacedName')->toString())->toBe('App\\helper')
            ->and($body[3]->expr->name)->toBeInstanceOf(FullyQualified::class);
    });

    test('records namespaced names on declarations without touching declared identifiers', function () {
        $function = Parse::parseSource('a.php', "<?php\nnamespace App\\Http;\nfunction run() {}\n")->sourceFile->statements[0]->stmts[0];
        expect($function->name->toString())->toBe('run')
            ->and($function->namespacedName)->toBeInstanceOf(Name::class)
            ->and($function->namespacedName->toString())->toBe('App\\Http\\run');
    });
});

describe('positionAt / rangeAt / nodeRange', function () {
    test('maps byte offsets to 1-based line and column', function () {
        $sourceFile = Parse::parseSource('a.php', "<?php\n\$a = 1;\n\nfunction f() {\n\treturn \$a;\n}\n")->sourceFile;
        expect(Parse::positionAt($sourceFile, 0))->toBe(['line' => 1, 'column' => 1])
            // "function" starts at offset 15 → line 4, column 1.
            ->and(Parse::positionAt($sourceFile, 15))->toBe(['line' => 4, 'column' => 1])
            // "return" starts at offset 31 (after the tab) → line 5, column 2.
            ->and(Parse::positionAt($sourceFile, 31))->toBe(['line' => 5, 'column' => 2]);
    });

    test('builds a half-open range from two offsets', function () {
        $sourceFile = Parse::parseSource('a.php', "<?php\n\$a = 1;\n\$b = 2;\n")->sourceFile;
        expect(Parse::rangeAt($sourceFile, 6, 13))->toBe([
            'start' => ['line' => 2, 'column' => 1],
            'end' => ['line' => 2, 'column' => 8],
        ]);
    });

    test('counts columns in UTF-16 code units like upstream', function () {
        $text = "<?php\n\$s = 'zażółć'; \$t = '😀'; \$u = 1;";
        $sourceFile = Parse::parseSource('a.php', $text)->sourceFile;
        expect(Parse::positionAt($sourceFile, strpos($text, '$t')))->toBe(['line' => 2, 'column' => 16])
            ->and(Parse::positionAt($sourceFile, strpos($text, '$u')))->toBe(['line' => 2, 'column' => 27]);
    });

    test('follows the lexer line map for CR and CRLF endings', function () {
        $sourceFile = Parse::parseSource('a.php', "<?php\r\$a = 1;\r\n\$b = 2;\n\$c = 3;")->sourceFile;
        expect($sourceFile->getLineStarts())->toHaveCount(4);
        foreach ($sourceFile->tokens as $token) {
            if ($token->id !== 0) {
                expect($sourceFile->lineAt($token->pos))->toBe($token->line);
            }
        }
    });

    test('ranges a node from its attributes and modifiers, excluding its doc comment', function () {
        $sourceFile = Parse::parseSource('a.php', "<?php\n/** doc */\n#[Pure]\nfunction f() {}\n")->sourceFile;
        expect(Parse::nodeRange($sourceFile, $sourceFile->statements[0]))->toBe([
            'start' => ['line' => 3, 'column' => 1],
            'end' => ['line' => 4, 'column' => 16],
        ]);
    });
});

describe('parser identity', function () {
    test('records the php-parser version and the targeted PHP version', function () {
        $installed = ltrim((string) InstalledVersions::getPrettyVersion('nikic/php-parser'), 'v');
        expect(Parse::parserVersion())->toBe($installed)
            ->and(Parse::targetPhpVersion())->toBe(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION)
            ->and(Parse::compilerVersion())->toBe($installed . '+php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION);
    });
});
