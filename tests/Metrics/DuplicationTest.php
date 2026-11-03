<?php

declare(strict_types=1);

use Trellis\Metrics\Duplication;
use Trellis\Tests\Metrics\Support\DuplicationFixtures as Fixtures;
use Trellis\Tests\Metrics\Support\DuplicationSources as Src;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->repo = TempDir::create('trellis-duplication-');
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('analyzeDuplication detection semantics', function () {
    test('exact clone in two files forms one group with both members', function () {
        TempDir::write($this->repo, ['src/a.php' => Src::CLONE_FN, 'src/b.php' => Src::CLONE_FN]);
        $scope = Src::analyze($this->repo)['scopes']['production'];
        expect($scope['groups'])->toHaveCount(1)
            ->and($scope['groups'][0]['id'])->toBe('clone-group-1')
            ->and(Src::memberSpans($scope['groups'][0]))->toBe(['src/a.php:2-14', 'src/b.php:2-14'])
            ->and($scope['duplicatedLines'])->toBe(26)
            ->and($scope['codeLines'])->toBe(26)
            ->and($scope['density'])->toBe(1);
    });

    test('identifier/literal-renamed clone is detected at density 1', function () {
        TempDir::write($this->repo, ['src/a.php' => Src::CLONE_FN, 'src/b.php' => Src::RENAMED_FN]);
        $scope = Src::analyze($this->repo)['scopes']['production'];
        expect($scope['groups'])->toHaveCount(1)
            ->and(Src::memberSpans($scope['groups'][0]))->toBe(['src/a.php:2-14', 'src/b.php:2-14'])
            ->and($scope['density'])->toBe(1);
    });

    test('the same function in four files forms one group with four members', function () {
        foreach (['a', 'b', 'c', 'd'] as $name) {
            TempDir::write($this->repo, ["src/{$name}.php" => Src::CLONE_FN]);
        }
        $scope = Src::analyze($this->repo)['scopes']['production'];
        expect($scope['groups'])->toHaveCount(1)
            ->and($scope['groups'][0]['members'])->toHaveCount(4)
            ->and($scope['duplicatedLines'])->toBe(52);
    });

    test('a below-threshold shared idiom forms no group', function () {
        TempDir::write($this->repo, ['src/a.php' => Src::SHORT_IDIOM, 'src/b.php' => Src::SHORT_IDIOM]);
        $scope = Src::analyze($this->repo)['scopes']['production'];
        expect($scope['groups'])->toHaveCount(0)
            ->and($scope['duplicatedLines'])->toBe(0)
            ->and($scope['density'])->toBe(0);
    });

    test('a within-file repeat counts as a clone', function () {
        TempDir::write($this->repo, ['src/a.php' => Src::CLONE_FN . substr(Src::CLONE_FN, strlen("<?php\n"))]);
        $scope = Src::analyze($this->repo)['scopes']['production'];
        expect($scope['groups'])->toHaveCount(1)
            ->and(Src::memberSpans($scope['groups'][0]))->toBe(['src/a.php:2-14', 'src/a.php:15-27']);
    });

    test('a near clone reports only the maximal shared run (type-3 out of scope)', function () {
        $shared = "<?php\n"
            . "function near(int \$a, int \$b): int {\n" // 2
            . "\t\$s = \$a + \$b;\n"; // 3
        for ($i = 0; $i < 9; $i++) {
            $shared .= "\tif (\$a > {$i}) return " . ($i + 1) . ";\n"; // 4–12
        }
        TempDir::write($this->repo, [
            'src/a.php' => "{$shared}\treturn \$s * 2;\n}\n",
            'src/b.php' => "{$shared}\treturn \$s;\n}\n",
        ]);
        $scope = Src::analyze($this->repo)['scopes']['production'];
        // The shared `return $s` tokens on line 13 extend the maximal run onto a
        // partial boundary line — the documented overhang semantics (SPEC §5.3).
        expect($scope['groups'])->toHaveCount(1)
            ->and(Src::memberSpans($scope['groups'][0]))->toBe(['src/a.php:2-13', 'src/b.php:2-13']);
    });

    test('a 100-token clone compressed onto two lines is dropped by the 3-line minimum', function () {
        $entries = [];
        foreach (range('a', 'z') as $i => $key) {
            $entries[] = "'{$key}' => " . ($i + 1);
        }
        $wide = "<?php\n\$config = [" . implode(', ', $entries) . "];\n"
            . "\$ready = \$config['a'] + \$config['z'];\n";
        TempDir::write($this->repo, ['src/a.php' => $wide, 'src/b.php' => $wide]);
        $tokens = count(Duplication::collectTokenStream(Fixtures::sourceFile('a.php', $wide))->kinds);
        expect($tokens)->toBeGreaterThanOrEqual(100);
        expect(Src::analyze($this->repo)['scopes']['production']['groups'])->toHaveCount(0);
    });

    test('interpolated-string, heredoc and numeric content normalizes to one placeholder', function () {
        $first = "<?php\n"
            . "function render(string \$name, int \$count): int {\n"
            . "\t\$pattern = '/alpha+/';\n"
            . "\t\$text = \"hello {\$name} x{\$count}\";\n"
            . "\t\$note = <<<EOT\n\talpha \$name\n\tEOT;\n"
            . "\tif (preg_match(\$pattern, \$text) && \$count > 0x10) return strlen(\$text);\n"
            . "\tif (\$count > 1.5) return strlen(\$text) + 1;\n"
            . "\tif (\$count > 2) return strlen(\$text) + 2;\n"
            . "\tif (\$count > 3) return strlen(\$note) + 3;\n"
            . "\tif (\$count > 4) return strlen(\$note) + 4;\n"
            . "\treturn 0;\n"
            . "}\n";
        $second = str_replace(['alpha+', 'hello', '0x10', '1.5', "alpha \$name", 'EOT'], ['beta-', 'goodbye', '99', '7', "beta \$name", 'TXT'], $first);
        TempDir::write($this->repo, ['src/a.php' => $first, 'src/b.php' => $second]);
        $scope = Src::analyze($this->repo)['scopes']['production'];
        expect($scope['groups'])->toHaveCount(1)
            ->and($scope['density'])->toBe(1);
    });
});

describe('analyzeDuplication overlap and subsumption', function () {
    test('overlapping clones form two groups and count shared lines once', function () {
        TempDir::write($this->repo, [
            'src/a.php' => "<?php\n" . Src::REGION_X . Src::REGION_Y, // 15 code lines: X+Y
            'src/b.php' => "<?php\n" . Src::REGION_Y . Src::REGION_Z, // 13 code lines: Y+Z
            'src/c.php' => "<?php\n" . Src::REGION_X . Src::REGION_Y . Src::REGION_Z, // 20 code lines: X+Y+Z
        ]);
        $scope = Src::analyze($this->repo)['scopes']['production'];
        expect($scope['groups'])->toHaveCount(2)
            ->and(Src::memberSpans($scope['groups'][0]))->toBe(['src/a.php:2-16', 'src/c.php:2-16'])
            ->and(Src::memberSpans($scope['groups'][1]))->toBe(['src/b.php:2-14', 'src/c.php:9-21'])
            // c's lines are counted once in the union: 15 + 13 + 20 = 48, not more.
            ->and($scope['duplicatedLines'])->toBe(48)
            ->and($scope['codeLines'])->toBe(48)
            ->and($scope['density'])->toBe(1);
    });
});

describe('analyzeDuplication grouping edge cases', function () {
    test('two same-length groups with different content stay separate groups', function () {
        // Same token count, different operator content: both matches land in
        // the same length bucket and content identity keeps them apart.
        $variant = str_replace(['$a + $b', 'alpha'], ['$a - $b', 'beta'], Src::CLONE_FN);
        TempDir::write($this->repo, [
            'src/a.php' => Src::CLONE_FN,
            'src/b.php' => Src::CLONE_FN,
            'src/c.php' => $variant,
            'src/d.php' => $variant,
        ]);
        $groups = Src::analyze($this->repo)['scopes']['production']['groups'];
        expect($groups)->toHaveCount(2)
            ->and(Src::memberSpans($groups[0]))->toBe(['src/a.php:2-14', 'src/b.php:2-14'])
            ->and(Src::memberSpans($groups[1]))->toBe(['src/c.php:2-14', 'src/d.php:2-14']);
    });

    test('a prefix clone beside a fuller clone survives subsumption', function () {
        // a/c hold X+Y, b holds X alone: the X-only group is not subsumed (b's
        // member is in no larger clone), and the two groups share a
        // first-member path and start line — sorted by end line.
        $tail = "\$list = [1, 2, 3];\n\$doubled = array_map(fn (\$n) => \$n * 2, \$list);\n\$first = \$doubled[0];\n";
        TempDir::write($this->repo, [
            'src/a.php' => Src::CLONE_FN . $tail,
            'src/b.php' => Src::CLONE_FN,
            'src/c.php' => Src::CLONE_FN . $tail,
        ]);
        $scope = Src::analyze($this->repo)['scopes']['production'];
        expect($scope['groups'])->toHaveCount(2)
            ->and(Src::memberSpans($scope['groups'][0]))->toBe(['src/a.php:2-14', 'src/b.php:2-14', 'src/c.php:2-14'])
            ->and(Src::memberSpans($scope['groups'][1]))->toBe(['src/a.php:2-17', 'src/c.php:2-17'])
            // Union per file: a 16, b 13, c 16.
            ->and($scope['duplicatedLines'])->toBe(45);
    });
});

describe('analyzeDuplication scope discipline', function () {
    test('test-to-production matches are never detected (sets are measured separately)', function () {
        TempDir::write($this->repo, ['src/a.php' => Src::CLONE_FN, 'src/AlphaTest.php' => Src::CLONE_FN]);
        $scopes = Src::analyze($this->repo)['scopes'];
        expect($scopes['production']['groups'])->toHaveCount(0)
            ->and($scopes['test']['groups'])->toHaveCount(0)
            ->and($scopes['production']['duplicatedLines'])->toBe(0)
            ->and($scopes['test']['duplicatedLines'])->toBe(0);
    });

    test('generated, vendored, declaration-only, installed and excluded files are never tokenized', function () {
        TempDir::write($this->repo, [
            'src/a.php' => Src::CLONE_FN,
            'src/generated/b.php' => Src::CLONE_FN,
            'third_party/c.php' => Src::CLONE_FN,
            'vendor/acme/c.php' => Src::CLONE_FN,
            'src/types.stub.php' => Src::CLONE_FN,
            'dist/d.php' => Src::CLONE_FN,
        ]);
        $scope = Src::analyze($this->repo)['scopes']['production'];
        expect($scope['groups'])->toHaveCount(0)
            ->and($scope['duplicatedLines'])->toBe(0)
            ->and($scope['files'])->toBe(1);
    });

    test('a clone pair inside the test set is measured in the test scope only', function () {
        TempDir::write($this->repo, ['src/AlphaTest.php' => Src::CLONE_FN, 'tests/b.php' => Src::CLONE_FN]);
        $scopes = Src::analyze($this->repo)['scopes'];
        expect($scopes['test']['groups'])->toHaveCount(1)
            ->and($scopes['test']['density'])->toBe(1)
            ->and($scopes['production']['groups'])->toHaveCount(0);
    });
});

describe('duplication token stream (conventions §6.4)', function () {
    test('normalizes identifiers, literals and true/false/null per the PHP table', function () {
        $identifier = Duplication::IDENTIFIER_KIND;
        $literal = Duplication::LITERAL_KIND;
        $source = "<?php\n/** doc */\nnamespace App\\Http; // c\n"
            . "\$a = \\Foo\\bar(namespace\\baz(), Q\\X::C, 1, 2.5, 'x', \"s{\$v[0]}\", TRUE, false, Null, self::class);\n"
            . "?>\n<p>html</p>\n<?= \$a ?>\n";
        $stream = Duplication::collectTokenStream(Fixtures::sourceFile('a.php', $source));
        $expected = [
            T_NAMESPACE, $identifier, ord(';'),
            $identifier, ord('='), $identifier, ord('('), $identifier, ord('('), ord(')'), ord(','),
            $identifier, T_DOUBLE_COLON, $identifier, ord(','),
            $literal, ord(','), $literal, ord(','), $literal, ord(','),
            ord('"'), $literal, T_CURLY_OPEN, $identifier, ord('['), $literal, ord(']'), ord('}'), ord('"'), ord(','),
            Duplication::TRUE_KIND, ord(','), Duplication::FALSE_KIND, ord(','), Duplication::NULL_KIND, ord(','),
            $identifier, T_DOUBLE_COLON, T_CLASS, ord(')'), ord(';'),
            T_OPEN_TAG_WITH_ECHO, $identifier,
        ];
        expect($stream->kinds)->toBe($expected)
            ->and($stream->startLines[0])->toBe(3)
            ->and($stream->startLines[count($stream->startLines) - 1])->toBe(7);
    });

    test('collects exactly the normalizeToken image of the shared lexer tokens', function () {
        $file = Fixtures::sourceFile('a.php', Fixtures::repeatedSource('a') . "?>\n<b>x</b>\n<?php echo \"{\$v}\" . null;\n");
        $expected = [];
        foreach ($file->sourceFile->tokens as $token) {
            $kind = Duplication::normalizeToken($token->id, $token->text);
            if ($kind !== null) {
                $expected[] = $kind;
            }
        }
        expect(Duplication::collectTokenStream($file)->kinds)->toBe($expected)
            ->and(Duplication::normalizeToken(0, "\0"))->toBeNull()
            ->and(Duplication::normalizeToken(T_BAD_CHARACTER, "\x01"))->toBeNull()
            ->and(Duplication::normalizeToken(-3, 'emulated'))->toBe(Duplication::COMPAT_KIND_BASE + 3);
    });

    test('keeps true, false and null distinct while renamed identifiers and literals match', function () {
        $kinds = fn(string $code) => Duplication::collectTokenStream(Fixtures::sourceFile('a.php', "<?php\n{$code}\n"))->kinds;
        expect($kinds('$a = foo(1, "x");'))->toBe($kinds('$bee = Bar\\baz(2.0, \'y\');'))
            ->and($kinds('return true;'))->not->toBe($kinds('return false;'))
            ->and($kinds('return false;'))->not->toBe($kinds('return null;'))
            ->and($kinds('return TRUE;'))->toBe($kinds('return true;'))
            ->and($kinds('return truex;'))->toBe($kinds('return x;'));
    });

    test('locates multi-line tokens by their first and last byte lines', function () {
        $source = "<?php\n\$s = 'one\ntwo\nthree';\n\$h = <<<EOT\n  body\n  EOT;\n";
        $stream = Duplication::collectTokenStream(Fixtures::sourceFile('a.php', $source));
        $located = [];
        foreach ($stream->kinds as $i => $kind) {
            $located[] = [$kind, $stream->startLines[$i], $stream->endLines[$i]];
        }
        expect($located)->toBe([
            [Duplication::IDENTIFIER_KIND, 2, 2], [ord('='), 2, 2], [Duplication::LITERAL_KIND, 2, 4], [ord(';'), 4, 4],
            [Duplication::IDENTIFIER_KIND, 5, 5], [ord('='), 5, 5], [T_START_HEREDOC, 5, 5],
            [Duplication::LITERAL_KIND, 6, 6], [T_END_HEREDOC, 7, 7], [ord(';'), 7, 7],
        ]);
    });

    test('finds the corpus clone pair Invoice::total / Shipping::cost as one 126-token group', function () {
        $root = dirname(__DIR__, 2) . '/corpus/fixtures';
        $base = Src::analyze("{$root}/clone-base");
        $groups = $base['scopes']['production']['groups'];
        expect($groups)->toHaveCount(1)
            ->and($groups[0]['tokenCount'])->toBe(126)
            ->and(Src::memberSpans($groups[0]))->toBe(['src/Invoice.php:3-30', 'src/Shipping.php:3-30']);
        expect(Src::analyze("{$root}/clone-removed")['scopes']['production']['groups'])->toBe([]);
    });
});
