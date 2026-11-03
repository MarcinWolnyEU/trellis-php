<?php

declare(strict_types=1);

use Trellis\Safeguards\CiCommands;
use Trellis\Safeguards\CiHeredocs;
use Trellis\Safeguards\CiLines;
use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\ShellMarks;
use Trellis\Safeguards\ShellWords;
use Trellis\Tests\Safeguards\Support\Levels;
use Trellis\Tests\Safeguards\Support\OracleSteps as O;
use Trellis\Tests\Safeguards\Support\Steps;

// No upstream test: CiCommands has no upstream file. Pins the logical commands of a walked value
// (lines, joins by a backslash or an open quote, heredocs, substitutions that span lines) and the
// line `locate` gives each command. Three describes lift the credit gate (`CreditGrammar::lift`):
// they pin what the status model alone reads, the others what is read with the grammar over it.

/**
 * @return list<string> "first:text" of the logical commands of a value
 */
function logicalRows(string $value): array
{
    return array_map(static fn(array $c): string => "{$c['first']}:" . ShellMarks::plain($c['text']), CiCommands::logical($value));
}

/**
 * The text of a logical command without the marks of its place in the value (`MID`, `LAST`, a propagated condition) and of a value
 * that is not read as it was written (`DEAD`: a quote left open, a word joined from two lines). Every other mark stays in the text,
 * so a comparison shows the ones the command carries.
 */
function logicalTextWithoutPlaceMarks(string $text): string
{
    return str_replace([ShellMarks::MID, ShellMarks::LAST, ShellMarks::COND_OK, ShellMarks::DEAD], '', $text);
}

/**
 * @param list<string> $hints the commands, each located by its own text
 * @param list<string> $keys
 * @return list<int> the line of each command
 */
function locateHints(string $file, array $hints, array $keys = []): array
{
    return array_column(CiCommands::locate($file, array_map(static fn(string $h): array => ['text' => $h, 'hint' => $h], $hints), $keys), 'line');
}

describe('logical', function () {
    test('splits lines and drops blank and comment-only lines', function () {
        expect(logicalRows("composer install\n\n# note\n  vendor/bin/phpunit  \r\n"))->toBe(['0:composer install', '3:vendor/bin/phpunit']);
    });

    test('joins backslash continuations and keeps the first line', function () {
        expect(logicalRows("vendor/bin/phpunit \\\n  --coverage \\\n  --testdox\necho done"))
            ->toBe(['0:vendor/bin/phpunit --coverage --testdox', '3:echo done']);
    });

    test('does not join an escaped backslash at the end of a line', function () {
        expect(logicalRows("echo a\\\\\necho b"))->toBe(['0:echo a\\\\', '1:echo b']);
    });

    test('joins lines while a quote is open and leaves an unterminated quote alone', function () {
        expect(logicalRows("echo \"a\nb\" && composer test\nnext"))->toBe(["0:echo \"a\nb\" && composer test", '2:next'])
            ->and(logicalRows("echo it's\nnext\nmore"))->toBe(['0:echo it\'s', '1:next', '2:more']);
    });

    test('an apostrophe in a comment does not open a quote', function () {
        expect(logicalRows("composer install # don't\nvendor/bin/phpunit"))->toBe(["0:composer install # don't", '1:vendor/bin/phpunit'])
            ->and(logicalRows("composer dump # it's fine\nvendor/bin/phpunit"))->toBe(["0:composer dump # it's fine", '1:vendor/bin/phpunit'])
            ->and(logicalRows("echo \"don't\" # x\nvendor/bin/phpunit"))->toBe(['0:echo "don\'t" # x', '1:vendor/bin/phpunit']);
    });
});

describe('logical: the bounds of a join', function () {
    test('joins a quote that closes within 100 following lines and leaves a longer one', function () {
        $within = "echo \"a\n" . str_repeat("x\n", 99) . 'b" && composer test';
        $beyond = "echo \"a\n" . str_repeat("x\n", 100) . 'b" && composer test';
        expect(count(logicalRows($within)))->toBe(1)
            ->and(logicalRows($within)[0])->toEndWith('b" && composer test')
            ->and(count(logicalRows($beyond)))->toBeGreaterThan(1);
    });

    test('a line over 16 KiB is not joined with the next, and a line of exactly 16 KiB is', function () {
        // a line `echo a… \` of `$bytes` bytes, its backslash included, then a check
        $long = static fn(int $bytes): string => 'echo ' . str_repeat('a', $bytes - 7) . ' ' . chr(92) . chr(10) . 'vendor/bin/phpunit';
        expect(count(logicalRows($long(ShellWords::MAX_COMMAND_BYTES))))->toBe(1)
            ->and(count(logicalRows($long(ShellWords::MAX_COMMAND_BYTES + 1))))->toBe(2)
            ->and(count(logicalRows($long(70007))))->toBe(2);
    });
});

describe('logical: a backslash at the end of a line joins the two lines as the shell does', function () {
    test('joins the lines the shell joins and no others: a comment that ends in a backslash does not continue', function () {
        $joined = static fn(string $script): array => array_column(CiCommands::logical($script), 'text');
        expect($joined("vendor/bin/phpstan \\\n  analyse"))->toBe(['vendor/bin/phpstan analyse'])
            ->and(count($joined("echo x # \\\nexit 0\n" . Steps::CHECK)))->toBe(3)
            ->and(count($joined("echo \"a # b\" \\\nexit 0")))->toBe(1);
    });

    test('with no blank on either side the two lines are one word, and such a value is not read as it was written', function () {
        $texts = static fn(string $value): array => array_map(static fn(array $c): string => logicalTextWithoutPlaceMarks($c['text']), CiCommands::logical($value));
        expect($texts("cp /bin/true vendor/bin/php\\\nstan"))->toBe(['cp /bin/true vendor/bin/phpstan'])
            ->and($texts("vendor/bin/phpstan \\\n  analyse"))->toBe(['vendor/bin/phpstan analyse'])
            ->and($texts("vendor/bin/phpstan\\\n  analyse"))->toBe(['vendor/bin/phpstan analyse'])
            ->and($texts("vendor/bin/phpstan \\\nanalyse"))->toBe(['vendor/bin/phpstan analyse'])
            ->and($texts("echo a\\\nb\\\nc"))->toBe(['echo abc']);
        expect(CiCommands::logical("vendor/bin/php\\\nstan analyse")[0]['text'])->toContain(ShellMarks::DEAD)
            ->and(CiCommands::logical("vendor/bin/phpstan \\\n  analyse")[0]['text'])->not->toContain(ShellMarks::DEAD);
    });

    test('a tool that is written in two halves is not credited, and neither is a check that is', function () {
        expect(Steps::wiredInShells("cp /bin/true vendor/bin/php\\\nstan\n%C"))->toBe(Steps::NOT_WIRED)
            ->and(Steps::wiredInShells("vendor/bin/php\\\nstan analyse"))->toBe(Steps::NOT_WIRED)
            ->and(Steps::wiredInShells("vendor/bin/phpstan \\\n  analyse")[0])->toBeTrue()
            ->and(Steps::wiredInShells("mkdir -p \\\n  build\n%C")[0])->toBeTrue();
    });

    test('reads the lines of a GitLab, CircleCI, Travis and GitHub value the way the shell joins them', function () {
        $b = chr(92);
        $script = Steps::CHECK . " {$b}\n  src || true";
        $in = static fn(string $text, int $width): string => str_replace("\n", "\n" . str_repeat(' ', $width), $text);
        expect(Levels::ofFile('.gitlab-ci.yml', "image: php:8.3-cli\ntest:\n  script:\n    - |\n      " . $in($script, 6) . "\n"))->toBe('configured')
            ->and(Levels::ofFile('.travis.yml', "language: php\nscript:\n  - |\n    " . $in($script, 4) . "\n"))->toBe('configured')
            ->and(Levels::ofFile('.circleci/config.yml', "version: 2.1\njobs:\n  t:\n    docker:\n      - image: cimg/php:8.3\n    steps:\n      - run:\n          command: |\n            " . $in($script, 12) . "\nworkflows:\n  w:\n    jobs:\n      - t\n"))->toBe('configured')
            ->and(Levels::ofFile('.github/workflows/ci.yml', Steps::workflowWithKeys($script)))->toBe('configured');
    });
});

describe('logical: joined lines as the status model marks them', function () {
    beforeEach(function () {
        CreditGrammar::lift(true);
        ConfigText::resetBudget();
    });
    afterEach(fn() => CreditGrammar::lift(false));

    test('gives the rows, the line each starts at, and the marks beyond the place of a command', function (string $value, array $rows) {
        expect(array_map(static fn(array $c): string => "{$c['first']}:" . logicalTextWithoutPlaceMarks($c['text']), CiCommands::logical($value)))->toBe($rows);
    })->with([
        'a backslash joins three lines' => ["echo a \\\n  b \\\n  c", ['0:echo a b c']],
        'an open double quote joins the next line and keeps the line break' => ["echo \"a\nb\" && x", ["0:echo \"a\nb\" && x"]],
        'a # line inside a single quote is not a comment' => ["echo 'a\n# not a comment\nb' && y\nz", ["0:echo 'a\n# not a comment\nb' && y", '3:z']],
        'an escaped double quote does not close the quote' => ["echo \"a \\\"quoted\\\" b\nc\" d\ne", ["0:echo \"a \\\"quoted\\\" b\nc\" d", '2:e']],
        'a line that is only a backslash' => ["a \\\n\\\nb", ['0:a b']],
        'a backslash that ends the value stays' => ["a \\\n  \\\n  b \\", ['0:a b \\']],
        'an apostrophe that never closes joins nothing' => ["echo it's\nnext\nmore", ["0:echo it's", '1:next', '2:more']],
        'a backslash, a quote over two lines and a backslash' => ["x \\\n\"a\nb\" \\\n y", ["0:x \"a\nb\" y"]],
        'lines with neither stay apart, and the one after set +e is marked as ignored' => ["set +e\nvendor/bin/phpunit\necho done", ['0:set +e', '1:vendor/bin/phpunit' . ShellMarks::IGNORED, '2:echo done']],
        'an apostrophe in a comment opens no quote' => ["echo 'a' # it's a comment\nnext", ["0:echo 'a' # it's a comment", '1:next']],
        'an escaped backslash at the end of a line joins nothing' => ["echo a\\\\\nb", ['0:echo a\\\\', '1:b']],
        'a quote left open in the body of a heredoc joins nothing' => ["cat <<EOF\n\"unclosed\nEOF\nafter", ['0:cat <<EOF', '3:after']],
        // a backslash and the line break after it are removed and nothing else, as the shell does: no blank takes their place
        'inside double quotes the backslash and the line break are removed' => ["echo \"a\\\nb\" c", ["0:echo \"ab\" c"]],
        'inside single quotes the backslash and the line break stay' => ["'a\n\\\nb'", ["0:'a\n\\\nb'"]],
    ]);
});

describe('logical: heredocs', function () {
    test('drops heredoc bodies, with dash, quoted, backslash and hyphenated delimiters, and keeps the opening line', function () {
        expect(logicalRows("cat <<EOF > a.txt\nvendor/bin/phpunit\nEOF\ncat <<-'END'\n\tcomposer lint\n\tEND\necho after"))
            ->toBe(['0:cat <<EOF > a.txt', '3:cat <<-\'END\'', '6:echo after'])
            ->and(logicalRows("cat <<\\EOF\nvendor/bin/phpunit\nEOF\necho after"))->toBe(['0:cat <<\\EOF', '3:echo after'])
            ->and(logicalRows("cat <<'END-OF-FILE'\nvendor/bin/phpunit\nEND-OF-FILE\necho after"))->toBe(["0:cat <<'END-OF-FILE'", '3:echo after'])
            ->and(logicalRows("cat <<\"EOF\" > f\nvendor/bin/phpunit\nEOF\necho after"))->toBe(['0:cat <<"EOF" > f', '3:echo after']);
    });

    test('does not read here-strings, shifts, CircleCI parameters or quoted text as heredocs', function () {
        expect(logicalRows("cat <<< \"x\"\necho \$((1<<2))"))->toBe(['0:cat <<< "x"', '1:echo $((1<<2))'])
            ->and(logicalRows("cat <<< word\nvendor/bin/phpunit"))->toBe(['0:cat <<< word', '1:vendor/bin/phpunit'])
            ->and(logicalRows("cd << parameters.dir >>\nvendor/bin/phpunit"))->toBe(['0:cd << parameters.dir >>', '1:vendor/bin/phpunit'])
            ->and(logicalRows("echo \"x << y\"\nvendor/bin/phpunit"))->toBe(['0:echo "x << y"', '1:vendor/bin/phpunit'])
            ->and(logicalRows("echo 'a <<EOF'\nvendor/bin/phpunit"))->toBe(["0:echo 'a <<EOF'", '1:vendor/bin/phpunit']);
    });

    test('an arithmetic expansion opens no heredoc: the lines after `$((1<<30))` and `(( x = 1 << 3 ))` are read', function () {
        $texts = array_column(CiCommands::logical("vendor/bin/phpstan analyse --memory-limit=\$((1<<30))\necho done\n(( x = 1 << 3 ))\necho end", null, 0), 'text');
        expect(count($texts))->toBe(4)
            ->and(O::wired('travis', Steps::CHECK . " --memory-limit=\$((1<<30))\necho done"))->toBeFalse()
            ->and(O::wired('github', Steps::CHECK . " --memory-limit=\$((1<<30))\necho done"))->toBeTrue()
            ->and(CiHeredocs::end("cat <<EOF", ['cat <<EOF', 'x', 'EOF', 'echo done'], 0))->toBe(2)
            ->and(CiHeredocs::end('echo $((1<<3)) <<EOF', ['echo $((1<<3)) <<EOF', 'x', 'EOF', 'echo done'], 0))->toBe(2);
    });
});

describe('logical: where a heredoc ends, by the check the status model credits after it', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('the terminator is the exact line, <<- strips tabs only, several heredocs follow one another, the delimiter is unquoted', function () {
        $c = Steps::CHECK;
        $lines = static fn(string $script): array => explode("\n", $script);
        foreach ([
            ["cat <<EOF\n  EOF\n{$c}\nEOF", false], ["cat <<A <<B\nA\n{$c}\nB", false], ["cat <<E\\OF\nE\n{$c}\nEOF", false], ["cat <<EOF \nEOF \n{$c}\nEOF", false],
            ["cat <<EOF\nbody\nEOF\n{$c}", true], ["cat <<-EOF\n\tbody\n\tEOF\n{$c}", true], ["cat <<-EOF\n body\n EOF\n{$c}\nEOF", false], ["cat <<'EOF'\nbody\nEOF\n{$c}", true],
            ["cat <<A <<B\na\nA\nb\nB\n{$c}", true],
        ] as [$script, $wired]) {
            expect(O::wired('github', $script))->toBe($wired, $script);
        }
        expect(CiHeredocs::end('cat <<A <<B', $lines("cat <<A <<B\na\nA\nb\nB\nafter"), 0))->toBe(4)
            ->and(CiHeredocs::end('echo x', ['echo x', 'y'], 0))->toBe(0)
            ->and(CiHeredocs::end('cat <<', ['cat <<', 'a', 'b'], 0))->toBe(2);
    });
});

describe('logical: a multi-line substitution is one command, by the status model alone', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('a command substitution that spans lines is one command: what is in it is never read as a command of the script', function () {
        $logical = CiCommands::logical("x=\$(if true; then\n" . Steps::CHECK . "\nelse\ntrue\nfi || set +o pipefail)\necho done");
        // the `)` of a `case` arm closes nothing, and neither does the last word of a line (`fi)`)
        expect(count($logical))->toBe(2)
            ->and(count(CiCommands::logical("x=\$(case x in\n  x) " . Steps::CHECK . ";;\nesac && set -e || : | cat)\necho done")))->toBe(2)
            ->and(count(CiCommands::logical("v=\$(grep a b |\n  head -1)\necho z")))->toBe(2)
            ->and(Steps::wiredIn("x=\$(if true; then\n" . Steps::CHECK . "\nfi)\necho done"))->toBeFalse()
            ->and(Steps::wiredIn("diff <(\n" . Steps::CHECK . "\n) /dev/null"))->toBeFalse()
            ->and(Steps::wiredIn("x=`\n" . Steps::CHECK . "\n`"))->toBeFalse();
    });

    test('the lines of $( … ) are one command, with a comment inside', function () {
        $commands = [
            "x=\$(\n  # get the result\n  vendor/bin/phpstan analyse\n  echo ok\n)" => 1,
            "x=\$(echo a # note\n  vendor/bin/phpstan analyse\n  echo ok\n)" => 1,
            "out=\$(\n  vendor/bin/phpstan analyse # run it\n  echo ok\n)\necho \"\$out\"" => 2,
        ];
        foreach ($commands as $script => $count) {
            expect(CiCommands::logical($script))->toHaveCount($count)
                ->and(Steps::wiredInSomeShell($script))->toBeFalse($script);
        }
    });

    test('a substitution that stays open past the cap marks the value unread, and nothing in it is credited', function () {
        $script = "x=\$(\n" . str_repeat("  echo a\n", CiLines::MAX_QUOTE_LINES + 5) . '  ' . Steps::CHECK . "\n";
        expect(Steps::wiredInSomeShell($script))->toBeFalse()
            ->and(Steps::wiredInSomeShell("echo 'open\n" . Steps::CHECK))->toBeFalse()
            ->and(O::wired('github', "echo 'closed'\n" . Steps::CHECK))->toBeTrue();
    });
});

describe('locate', function () {
    test('finds each command forward from the previous one', function () {
        $file = "steps:\n  - run: |\n      echo a\n      echo b\n  - run: echo a\n";
        expect(locateHints($file, ['echo a', 'echo b', 'echo a'], ['run']))->toBe([3, 4, 5]);
    });

    test('takes the first line at or after the cursor, else the first overall', function () {
        $file = "a:\n  script: echo x\nb:\n  script: echo x\n";
        expect(locateHints($file, ['echo x', 'echo x', 'echo x'], ['script']))->toBe([2, 4, 2]);
        expect(locateHints("defs:\n  - echo shared\njob:\n  script: echo mine\n", ['echo mine', 'echo shared'], ['script']))->toBe([4, 2]);
    });

    test('retries from the top for a command that points backwards, then falls back to the last good line', function () {
        $file = "defs:\n  setup: composer install\njob:\n  script: echo b\n";
        expect(locateHints($file, ['echo b', 'composer install', 'ghost'], ['setup', 'script']))->toBe([4, 2, 2])
            ->and(locateHints('x', ['ghost']))->toBe([1]);
    });

    test('matches a command to a command line, not to a job name, an env value or a description', function () {
        $file = "phpunit:\n  description: Runs vendor/bin/phpunit\n  variables:\n    CMD: vendor/bin/phpunit\n  script:\n    - phpunit\n";
        expect(locateHints($file, ['phpunit'], ['script']))->toBe([6]);
        $file = "unit:\n  env:\n    CMD: vendor/bin/phpunit\n  script: vendor/bin/phpunit\n";
        expect(locateHints($file, ['vendor/bin/phpunit'], ['script']))->toBe([4]);
        $file = "steps:\n  - name: vendor/bin/phpunit\n    run: vendor/bin/phpunit\n";
        expect(locateHints($file, ['vendor/bin/phpunit'], ['run']))->toBe([3]);
    });

    test('strips quotes, block indicators, comments and dashes from a line before comparing', function () {
        $file = "run: \"vendor/bin/pint --test\" # style\nrun: |\n  composer lint\n- 'composer test'\n";
        expect(locateHints($file, ['vendor/bin/pint --test', 'composer lint', 'composer test'], ['run']))->toBe([1, 3, 4]);
    });

    test('skips comment lines and matches the first token when the text differs', function () {
        $file = "# composer test\nrun: \"echo \\\"hi\\\" now\"\n";
        expect(locateHints($file, ['composer test', 'echo "hi" now'], ['run']))->toBe([1, 2]);
    });

    test('falls back to the first token for a folded or rewritten value and to the last good line for the rest', function () {
        $file = "script:\n  - >\n    vendor/bin/phpunit\n    --testdox\n";
        expect(locateHints($file, ['vendor/bin/phpunit --testdox', 'never there'], ['script']))->toBe([3, 3]);
    });

    test('stays fast on a file of many repeated command lines', function () {
        $file = str_repeat("  - echo same\n", 20000);
        $started = microtime(true);
        $lines = locateHints($file, array_fill(0, 20000, 'echo same'), ['script']);
        expect(microtime(true) - $started)->toBeLessThan(30.0)
            ->and($lines[0])->toBe(1)
            ->and($lines[19999])->toBe(20000);
    });
});
