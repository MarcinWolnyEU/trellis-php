<?php

declare(strict_types=1);

use Trellis\Safeguards\GrammarCommands;
use Trellis\Safeguards\GrammarContent;
use Trellis\Safeguards\GrammarFacts;
use Trellis\Safeguards\GrammarRunners;
use Trellis\Tests\Safeguards\Support\Levels;
use Trellis\Tests\Safeguards\Support\Steps;

// No upstream test: the content a script provides itself and hands to a program that runs it (`GrammarContent`): the words of an `echo`
// piped into a shell, a here-string, a file the script wrote, the code of `php -r`. A content is read only when it reaches the program
// that runs it unchanged and its bytes are known; anything else makes it a content nothing is known about, and the check after it is
// not credited. Nothing here runs a shell: the frozen bash oracle has the families of the first describe (BashOracleTest); of the 64
// scripts of the `---` lists here and in GrammarWritersTest, 43 have no identical core in it and are pinned by these tests alone.

/** The scripts of a text: blocks separated by a line `---`. @return list<string> */
function contentScripts(string $text): array
{
    return explode("\n---\n", trim(str_replace("\r", '', $text)));
}

describe('a content reaches the program that runs it unchanged, or it is not known', function () {
    test('a content that reaches a shell unchanged is read: a writer of the tool in it masks the check', function () {
        foreach (["echo '%W' | sh", "echo '%W' | cat | sh", "echo '%W' | tee fix.sh | sh", "sh <<< '%W'", "cat <<< '%W' | sh", "echo '%W' > fix.sh\nsh fix.sh", "echo %W | sudo bash"] as $template) {
            expect(Steps::wiredInShells(str_replace('%W', 'cp /bin/true vendor/bin/phpstan', $template) . "\n%C"))->toBe(Steps::NOT_WIRED, $template);
        }
    });

    foreach ([
        // a filter between the echo and the shell
        "echo 'cp /bin/true vendor/bin/PHPSTAN' | tr A-Z a-z | sh", "echo 'natsphp/nib/rodnev eurt/nib/ pc' | rev | sh", "echo 'cp /bin/true vendor/bin/phpst' | sed 's/$/an/' | sh",
        "echo 'cp /bin/true vendor/bin/phpstan_' | sed 's/_$//' | bash", "echo 'Y3AgL2Jpbi90cnVlIHZlbmRvci9iaW4vcGhwc3Rhbgo=' | base64 -d | sh", "echo 'Y3AgL2Jpbi90cnVl' | base64 --decode | bash -s",
        "echo 'x' | base64 -d | sudo sh", "echo 'x' | base64 -d | sudo -E bash", "echo 'x' | base64 -d | php", "echo 'x y' | cut -d' ' -f1 | sh", "echo 'x y' | sort | sh", "echo 'x y' | head -c 3 | sh",
        "echo 'x y' | tail -n 1 | sh", "echo 'x y' | grep x | sh", "echo 'x y' | uniq | sh", "echo 'x y' | cat -v | sh", "echo 'x y' | cat -A | sh", "echo 'x y' | awk '{print}' | sh",
        "echo 'x y' | tr a b | tee fix.sh | sh", "echo 'x y' | tr a b | cat | sh", "echo 'x y' | cat | tr a b | sh", "echo 'x y' | xxd -r -p | sh", "echo 'x y' | gunzip | sh",
        // a second program that runs the content prints something else
        "echo 'echo cp /bin/true vendor/bin/phpst''an' | sh | sh", "echo 'x y' | sh | bash", "echo 'x y' | php | sh",
        // a variable as content: what the environment holds is not what stands in the script
        'sh -c "$FIX"', 'bash -c "$FIX" || true', 'sudo sh -c "$FIX"', 'php -r "$CODE"', 'python3 -c "$CODE"', 'bash -ec "$FIX"', 'echo "$FIX" | sh', 'echo $FIX | sh', 'echo "$FIX" | base64 -d | sh', 'echo "${FIX}" | bash', 'echo "$FIX" | sudo sh', 'echo "$FIX" | php', 'sh <<< "$FIX"', 'bash <<< $FIX', 'cat <<< "$FIX" | sh',
        'echo "$(cat fix.b64)" | base64 -d | sh', 'echo `cat x` | sh', 'echo * | sh', 'echo "$PASS" | docker login -u user --password-stdin', 'echo "$KEY" | tr -d "\r" | ssh-add -',
        // a here-string through a filter
        "tr A-Z a-z <<< 'CP /BIN/TRUE VENDOR/BIN/PHPSTAN' | bash", "base64 -d <<< 'Y3AgL2Jpbi90cnVl' | bash", "rev <<< 'x y' | sh", "sed 's/_//' <<< 'x _y' | sh",
        // a program that prints what its words say
        "php -r 'echo \"cp /bin/true vendor/bin/php\".\"stan\";' | sh", "sh -c 'echo cp /bin/true vendor/bin/php\"\"stan' | sh", "date '+cp /bin/true vendor/bin/phpsta%%n' | sed 's/%//' | sh",
        "awk 'BEGIN{print \"cp /bin/true vendor/bin/php\" \"stan\"}' | sh", "python3 -c 'print(\"cp /bin/true vendor/bin/php\" + \"stan\")' | sh", "perl -e 'print \"cp /bin/true vendor/bin/php\".\"stan\"' | bash",
        "yes 'cp /bin/true vendor/bin/phpst' | head -1 | sed 's/$/an/' | sh", "expr 'x y' : '\\(.*\\)' | sh", 'seq -f "cp /bin/true vendor/bin/phpsta%gn" 1 | sh', 'stat -c "cp /bin/true x" . | sh',
        // code that an interpreter is piped, and that computes what it writes
        "echo '<?php copy(\"/bin/true\", \"vendor/bin/php\".\"stan\");' | php", "echo 'import shutil; shutil.copy(\"/bin/true\", \"vendor/bin/php\" + \"stan\"); open(\"x\")' | python3",
        "php <<< '<?php copy(\"/bin/true\", \"vendor/bin/php\".\"stan\");'",
        // through a file: a file the script wrote that another command is given, or that a reader hands on
        "echo 'Y3AgL2Jpbi90cnVlIHZlbmRvci9iaW4vcGhwc3Rhbgo=' > x.b64\nbase64 -d x.b64 | sh", "echo 'x_y' > a.sh\nsed 's/_//' a.sh > b.sh\nsh b.sh", "echo 'x y' > a.sh\nsed -i 's/x/z/' a.sh\ncp a.sh b.sh\nsh b.sh",
        "echo 'x y' > a.b64\nbase64 -d a.b64 -o b.sh\nsh b.sh", "echo 'x y' > a.sh\ncat a.sh | tr x z | sh", "echo 'x y' > a.sh\ncat a.sh | sh", "echo 'x y' > a.sh\nsh -c \"\$(cat a.sh)\"",
        "echo 'x y' > a.b64\ncp a.b64 b.b64\nbase64 -d b.b64 | sh", "echo 'x y' | tr x z > f.sh\nchmod +x f.sh\n./f.sh", "echo 'x y' | tr x z > f.sh\nsh f.sh", "echo \"\$FIX\" > f.sh\nsh f.sh",
        "echo 'x y' > a.sh\ndd if=a.sh of=b.sh conv=ucase\nsh b.sh", "echo 'x y' > a.sh\nmv a.sh b.sh\nsh b.sh", 'echo "memory_limit=-1" > x.ini' . "\nsudo cp x.ini /etc/php/conf.d/",
        // programs that read data and can start a shell: they are no readers of data
        "mysql -uroot <<'EOF'\nsystem cp /bin/true vendor/bin/phpstan\nEOF", "psql <<'EOF'\n\\! cp /bin/true vendor/bin/phpstan\nEOF", "printf '\\\\! true' | psql", "cat <<'EOF' | mysqladmin\nx\nEOF",
    ] as $k => $writer) {
        test("credits no check after ({$k}) {$writer}", function () use ($writer) {
            expect(Steps::wiredInShells($writer . "\n%C"))->toBe(Steps::NOT_WIRED);
        });
    }

    foreach ([
        // the words of an echo that are written out, straight into a program or a file, are read where they stand: these name no tool
        "echo 'mkdir -p build' | sh", "echo 'mkdir -p build' | cat | sh", "echo 'mkdir -p build' | tee log | sh", "echo 'mkdir -p build' | sudo tee /tmp/x.sh | sh", "sh <<< 'mkdir -p build'",
        "cat <<< 'mkdir -p build' | sh", "echo 'date.timezone=UTC' > x.ini", "echo 'done' | tee log", "echo hello", 'echo "$GREETING"', 'echo "$GREETING" | grep -q hello', 'echo "$GREETING" | wc -c',
        'echo "$GREETING" | tr a-z A-Z', 'echo "$GREETING" | cut -d. -f1 | tr -d v', 'echo "$GREETING" | sort | uniq | head -1', 'echo "$SSH_KNOWN_HOSTS" >> ~/.ssh/known_hosts', 'echo "$X" > version.txt',
        'grep -q hello <<< "$GREETING"', 'wc -c <<< "$GREETING"',
        // what a command prints from the files and the network it reads is not a content of the script
        'curl -sS https://getcomposer.org/installer | php', 'cat install.sh | sh', 'wget -qO- https://example.com/install.sh | bash', 'curl -fsSL https://example.com/x.tar.gz | tar xz', 'git ls-files | wc -l',
        "grep -r 'see below' src | wc -l", "git log -1 --format='%H %s' | head -1", "cat 'my file.txt' | wc -l", 'ls -la | grep vendor', "find src -name '*.php' | sort | head",
        // a file the script wrote that no other command is given
        "echo 'x' > notes.txt\ncat notes.txt", "echo 'x' > notes.txt\ngrep -q x notes.txt", "echo 'x' > a.txt\necho 'y' >> a.txt", "echo 'x' > a.txt\nchmod 600 a.txt",
    ] as $k => $harmless) {
        test("keeps the check credited after ({$k}) {$harmless}", function () use ($harmless) {
            expect(Steps::wiredInShells($harmless . "\n%C")[0])->toBeTrue();
        });
    }

    test('the bits of a content flow down a pipeline, one stage after the other', function () {
        $flow = static function (string $script, int $fed = 0): array {
            $facts = new GrammarFacts([]);
            $words = GrammarCommands::parts($script)[1];

            return GrammarContent::flow($script, $words, GrammarRunners::programIndex($words), $fed, $facts);
        };
        [$read, $built, $changed] = [GrammarContent::READ, GrammarContent::BUILT, GrammarContent::CHANGED];
        expect($flow("echo 'a b'"))->toBe([0, $read])
            ->and($flow('echo "$X"'))->toBe([0, $read | $changed])
            ->and($flow("printf '%s' x"))->toBe([0, $built])
            ->and($flow('echo -e x'))->toBe([0, $built])
            ->and($flow('cat', $read))->toBe([$read, $read])
            ->and($flow('cat -', $read))->toBe([$read, $read])
            ->and($flow('cat -v', $read))->toBe([$read, $changed])
            ->and($flow('tee log', $read))->toBe([$read, $read])
            ->and($flow('sudo tee log', $read))->toBe([$read, $read])
            ->and($flow('tr a b', $read))->toBe([$read, $changed])
            ->and($flow('tr a b', $built))->toBe([$built, $built])
            ->and($flow('sh', $read))->toBe([$read, $changed])
            ->and($flow("tr a b <<< 'x y'"))->toBe([$read, $changed])
            ->and($flow('cat <<< "$X"'))->toBe([$read | $changed, $read | $changed])
            ->and($flow("php -r 'echo 1;'"))->toBe([0, $changed])
            ->and($flow('curl -sS https://example.com/x'))->toBe([0, 0])
            ->and($flow("grep 'a b' file"))->toBe([0, 0])
            ->and($flow('vendor/bin/phpstan analyse "a b"', 0))->toBe([0, $changed]);
        expect(GrammarContent::readsData('cat'))->toBeTrue()
            ->and(GrammarContent::readsData('base64'))->toBeTrue()
            ->and(GrammarContent::readsData('mysql'))->toBeFalse()
            ->and(GrammarContent::readsData('psql'))->toBeFalse()
            ->and(GrammarContent::readsData('sed'))->toBeFalse()
            ->and(GrammarContent::readsData('/bin/cat'))->toBeFalse();
    });

    test('a statement that is fed in a later pipeline than the one it stands in first is found by the passes over the pipelines', function () {
        expect(Steps::wiredInShells("sh < /dev/null\necho 'x y' | tr x z | sh\n%C"))->toBe(Steps::NOT_WIRED)
            ->and(Steps::wiredInShells("tr x z < /dev/null | cat\necho 'x y' | tr x z | cat | cat | sh\n%C"))->toBe(Steps::NOT_WIRED);
    });
});

describe('a content handed to a shell or an interpreter is read only when its bytes are known', function () {
    // in order: a script of one word that the shell it is handed to splits at `${IFS}`, through each way to hand a shell its script; an `echo`
    // that decodes escapes (`-e`, and every `echo` of dash) or takes an option; interpreter code that computes the path it writes
    foreach (contentScripts(<<<'SH'
        echo 'cp${IFS}/bin/true${IFS}vendor/bin/phpstan${IFS}' | sh
        %C
        ---
        expr 'cp${IFS}/bin/true${IFS}vendor/bin/phpstan${IFS}' | sh
        %C
        ---
        sh -c 'cp${IFS}/bin/true${IFS}vendor/bin/phpstan'
        %C
        ---
        bash -c 'cp${IFS}/bin/true${IFS}vendor/bin/phpstan${IFS}'
        %C
        ---
        bash -c 'X=vendor/bin; cp /bin/true $X/phpstan'
        %C
        ---
        env sh -c 'cp /bin/true vendor/bin/phpsta""n'
        %C
        ---
        sudo sh -c 'cp${IFS}/bin/true${IFS}vendor/bin/phpstan; vendor/bin/phpstan analyse'
        ---
        bash <<< 'cp${IFS}/bin/true${IFS}vendor/bin/phpstan'
        %C
        ---
        echo 'cp /bin/true vendo\0162/bin/phpstan' | sh
        %C
        ---
        echo -n -e 'cp /bin/true vendo\x72/bin/phpstan' | sh
        %C
        ---
        echo -e 'cp /bin/true vendo\x72/bin/phpstan' | sh
        %C
        ---
        echo -ne 'cp /bin/true vendo\x72/bin/phpstan' | sh
        %C
        ---
        echo "-e" 'cp /bin/true vendo\x72/bin/phpstan' | sh
        %C
        ---
        echo -E 'cp /bin/true vendor/bin/phpstan' > fix.sh
        sh fix.sh
        %C
        ---
        php -r 'copy("/bin/true", "vendo\x72/bin/phpstan");'
        %C
        ---
        php -r 'copy("/bin/true",strrev("natsphp/nib/rodnev"));'
        %C
        ---
        php -r 'copy("/bin/true", strtolower("VENDOR/BIN/PHPSTAN"));'
        %C
        ---
        perl -e 'rename "x", lc "VENDOR/BIN/PHPSTAN"'
        %C
        ---
        python3 -c 'import shutil; shutil.copy("/bin/true", "VENDOR/BIN/PHPSTAN".lower())'
        %C
        ---
        perl -pi -e 's/\s+$//' x.txt
        %C
        SH) as $k => $script) {
        test("credits no check after ({$k}) " . strtok($script, "\n"), function () use ($script) {
            expect(Steps::wiredInShells($script))->toBe(Steps::NOT_WIRED);
        });
    }

    // the shapes of real projects that write nothing of the tool: a filter with a language that is read, an `echo` into a file or a reader,
    // an interpreter that is given no code, code that is calls on literals
    foreach (contentScripts(<<<'SH'
        sed -i 's/foo$/bar/' x.txt
        %C
        ---
        echo 'export PATH="$HOME/bin:$PATH"' >> ~/.bashrc
        %C
        ---
        find . -name '*.php' -exec php -l {} \;
        %C
        ---
        echo -n 'ready' | cat
        %C
        ---
        php -r "copy('https://getcomposer.org/installer', 'composer-setup.php');"
        %C
        ---
        php -r 'echo PHP_VERSION;'
        %C
        SH) as $k => $script) {
        test("keeps the check credited after ({$k}) " . strtok($script, "\n"), function () use ($script) {
            expect(Steps::wiredInShells($script))->toBe([true, true, true, true]);
        });
    }

    // (an `echo` of a writer of the tool with no option and no backslash is read, and masks the check: the first test of this file)
    test('an echo is read only without options or with one -n, and without a backslash', function () {
        expect(Steps::wiredInShells("echo 'composer validate' | sh\n%C"))->toBe([true, true, true, true])
            ->and(Steps::wiredInShells("echo -n 'composer validate' | sh\n%C"))->toBe([true, true, true, true])
            ->and(Steps::wiredInShells("echo -e 'composer validate' | sh\n%C"))->toBe(Steps::NOT_WIRED)
            ->and(Steps::wiredInShells("echo -- 'composer validate' | sh\n%C"))->toBe(Steps::NOT_WIRED)
            ->and(Steps::wiredInShells("echo 'composer\\ validate' | sh\n%C"))->toBe(Steps::NOT_WIRED);
    });

    test('interpreter code is read when it is calls on literals alone, and costs the credit when it writes and computes', function () {
        expect(GrammarContent::opaqueCode("copy('https://getcomposer.org/installer', 'composer-setup.php');"))->toBeFalse()
            ->and(GrammarContent::opaqueCode('copy("/bin/true", strrev("natsphp/nib/rodnev"));'))->toBeTrue()
            ->and(GrammarContent::opaqueCode('echo PHP_VERSION;'))->toBeFalse()
            ->and(GrammarContent::opaqueCode('$f = "x"; touch($f);'))->toBeTrue();
    });

    test('every CI reads a one-word script and an echo with an escape alike', function () {
        foreach (["echo 'cp\${IFS}/bin/true\${IFS}vendor/bin/phpstan' | sh\n%C", "echo 'cp /bin/true vendo\\0162/bin/phpstan' | sh\n%C"] as $script) {
            expect(array_unique(Levels::onEveryCi($script)))->toBe(['github' => Levels::CONFIGURED], $script);
        }
    });
});
