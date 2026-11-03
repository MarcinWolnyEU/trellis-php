<?php

declare(strict_types=1);

use Trellis\Safeguards\GrammarPaths;
use Trellis\Safeguards\GrammarWords;
use Trellis\Tests\Safeguards\Support\Levels;
use Trellis\Tests\Safeguards\Support\Steps;

// No upstream test: what a script writes before its check (`GrammarPaths`, `GrammarWords`). A statement that writes the tool, or what the
// tool runs with, takes the credit of the check however the path is spelled, and so does a write of a path a guard asks about; the
// neighbours that write nothing of the tool stay credited. Each script is read as a GitHub step (`bash -e`), `shell: bash`, a Travis
// item and `shell: sh`. Most scripts of the `---` lists have no identical core in the frozen bash oracle, which holds no entry of a
// package under `vendor/` (its check stub is no Composer proxy): those are pinned by these tests alone.

/** The scripts of a text: blocks separated by a line `---`. @return list<string> */
function writerScripts(string $text): array
{
    return explode("\n---\n", trim(str_replace("\r", '', $text)));
}

describe('a writer of the tool, by inversion and in every spelling', function () {
    foreach ([
        'cp /bin/true %T', 'sudo cp /bin/true %T', '/bin/cp /bin/true %T', 'env cp /bin/true %T', 'nice cp /bin/true %T', 'timeout 5 cp /bin/true %T', 'dd if=/bin/true of=%T', 'cp /bin/true "$PWD/%T"',
        'cp /bin/true "${PWD}/%T"', 'cp /bin/true $PWD/%T', 'cp /bin/true "$PWD"/%T', 'cp /bin/true vendor//bin/phpstan', 'cp /bin/true ./%T', 'cp /bin/true vendor/bin/./phpstan', 'cp /bin/true vendor/bin/../bin/phpstan',
        "cp /bin/true vendor/bi''n/phpstan", 'cp /bin/true vendor/bin/php\stan', "cp /bin/true '%T'", 'cp /bin/true vendor/bin/"phpstan"', 'cp /bin/true vendor/bin/{phpstan,x}', 'cp /bin/true vendor/bin/php*',
        'cp /bin/true vendor/bin/phpsta?', 'cp /bin/true vendor/bin/[p]hpstan', 'cp /bin/true */bin/phpstan', 'cp /bin/true ~+/%T', "X=%T\ncp /bin/true \$X", "X=phpstan\ncp /bin/true vendor/bin/\$X",
        'cp /bin/true $(echo %T)', 'cp /bin/true `echo %T`', 'echo %T | xargs cp /bin/true', 'echo %T | xargs -I{} cp /bin/true {}', 'echo $(cp /bin/true %T)', 'X=$(cp /bin/true %T)', 'export X=$(cp /bin/true %T)',
        ': $(cp /bin/true %T)', 'test -n "$(cp /bin/true %T)"', "bash -c 'cp /bin/true %T'", 'sh -c "cp /bin/true %T"', "sudo sh -c 'cp /bin/true %T'", "bash -c 'bash -c \"cp /bin/true %T\"'",
        'ln -sf /bin/true %T', 'install -m 755 /bin/true %T', ': > %T', "echo 'exit 0' > %T", 'echo x | tee %T', 'touch %T', "rm %T\ntouch %T\nchmod +x %T", 'truncate -s 0 %T', 'cat /bin/true >| %T',
        'cat /bin/true >| x', 'cp /bin/true %T; composer exec phpstan analyse', "echo '{}' > composer.json\ncomposer exec phpstan analyse",
        "sed -i 's/.*/exit 0/' %T", "nice sed -i 's/.*/exit 0/' %T", "cp /bin/true x\nmv x %T", "cp /bin/true phpstan\nmv phpstan vendor/bin/", 'cp -t vendor/bin /bin/true', 'cp /bin/true --target-directory=vendor/bin',
        "cd vendor/bin\ncp /bin/true phpstan\ncd ../..", '(cd vendor/bin && cp /bin/true phpstan)', "cd vendor\ncp /bin/true bin/phpstan\ncd ..", "ln -s vendor/bin b\ncp /bin/true b/phpstan",
        "ln -s vendor v\ncp /bin/true v/bin/phpstan", "ln -s . here\ncp /bin/true here/%T", "php -r 'copy(\"/bin/true\", \"%T\");'", "perl -e 'system(\"cp /bin/true %T\")'",
        // code that puts the path together, a script that echo writes into a pipe or a file, a file the script wrote and runs
        "php -r 'copy(\"/bin/true\", \"vendor/bin/php\".\"stan\");'", "perl -e 'system(\"cp /bin/true vendor/bin/php\".\"stan\")'", "php -r '\$t = \"vendor/bin/\"; copy(\"/bin/true\", \$t);'",
        "echo 'cp /bin/true %T' | sh", "echo 'cp /bin/true %T' > x.sh\nsh x.sh", "printf 'cp /bin/true %s\\n' %T | bash", "cat > x.sh <<'EOF'\ncp /bin/true %T\nEOF\nsh x.sh", "echo x > run.sh\n./run.sh",
        // a content the script provides and the reading does not see: a heredoc a program may run, the file a heredoc lands in when anything but a reader is
        // given it, a here-string, what printf and echo -e build, a startup file for a login shell the script starts
        "bash <<'EOF'\ncp /bin/true %T\nEOF", "cat <<'EOF' | sh\ncp /bin/true %T\nEOF", "php <<'EOF'\n<?php copy('/bin/true', '%T');\nEOF", "sh <<< 'cp /bin/true %T'",
        "cat > x.sh <<'EOF'\ncp /bin/true %T\nEOF\nsh < x.sh", "cat > x.sh <<'EOF'\ncp /bin/true %T\nEOF\ncat x.sh | sh", "cat > x.sh <<'EOF'\ncp /bin/true %T\nEOF\ncp x.sh y.sh\nsh y.sh",
        "tee x.sh <<'EOF'\ncp /bin/true %T\nEOF\nsh x.sh", "cat > x.mk <<'EOF'\nall:\nEOF\nmake -f x.mk", "echo 'cp /bin/true %T' | tee x.sh\nsh x.sh",
        "printf 'cp /bin/true vendor/bin/php%s\\n' stan > x.sh\ncat x.sh | bash", "printf 'cp /bin/true vendor/bin/php%s' stan | sh", "printf 'cp /bin/true vendor/bin/php%s' stan | tee x.sh\nsh x.sh",
        "echo -e 'cp /bin/true vendor/bin/php\\x73tan' | sh", "echo 'cp /bin/true %T' > x.sh\nbash < x.sh",
        "/usr/bin/printf 'cp /bin/true vendor/bin/php%s' stan | sh", "sudo printf 'cp /bin/true vendor/bin/php%s' stan > x.sh\ncat x.sh | sh", "/bin/echo 'cp /bin/true %T' > x.sh\nsh x.sh",
        'cp /bin/true "$X/%T"', 'cp /bin/true $GITHUB_WORKSPACE/%T', 'cp /bin/true "${CI_PROJECT_DIR}/%T"', 'cp /bin/true ${{ github.workspace }}/%T', 'cp /bin/true "$OLDPWD/x"', 'cp /bin/true ${X:-%T}',
        'cp /bin/true $x', 'cp /bin/true "$1"', "echo %T\ncp /bin/true \$_", 'cp /bin/true ${{ matrix.dest }}', 'mv a.php b{1,2}', 'cp /bin/true $(echo x)', "DEST=x\nDEST=\$(echo y)\ncp /bin/true \$DEST", "for DEST in x y; do cp /bin/true \$DEST; done", "DEST=x\nDEST+=y\ncp /bin/true \$DEST",
        "DEST=vendor/bin\ncp /bin/true \$DEST/phpstan", "A=vendor\nB=bin/phpstan\ncp /bin/true \"\$A/\$B\"", "if [ -n \"\$CI\" ]; then DEST=x; else DEST=%T; fi\ncp /bin/true \$DEST",
        'find vendor/bin -name phpstan -exec cp /bin/true {} \;', 'find vendor -type f -exec cp /bin/true {} +', 'tar -xf t.tar -C vendor/bin', 'tar xf x.tar -C vendor/bin', 'curl -o %T https://example.com/x',
        'curl -o%T https://example.com/x', 'wget -O %T https://example.com/x', 'rsync -a stubs/ vendor/bin/', 'cp /bin/true /app/%T', 'rm -rf vendor', 'rm %T',
    ] as $k => $writer) {
        test("masks the check after ({$k}) {$writer}", function () use ($writer) {
            expect(Steps::wiredInShells(str_replace('%T', 'vendor/bin/phpstan', $writer) . "\n%C"))->toBe(Steps::NOT_WIRED);
        });
    }

    foreach ([
        'chmod +x %T', 'ls -l %T', 'cat %T > /dev/null', '%T --version', 'php %T --version', 'mkdir -p build/logs', 'mkdir -p vendor/bin', 'rm -rf build', 'composer require --dev phpstan/phpstan', 'echo x > log',
        'cp a.php b.php', 'echo x >> "$GITHUB_OUTPUT"', 'echo "dir=x" >> $GITHUB_ENV', 'mkdir -p "$HOME/.cache"', 'rm -rf "$HOME/.cache"', 'chmod +x "$TOOL"', "rm -rf vendor\ncomposer install", 'git commit -m "phpstan"',
        'wget https://example.com/phpstan.phar', 'composer install --no-progress', 'cp .env.example .env', 'echo %T', '[ -x %T ] || echo missing',
        "php -r \"copy('https://getcomposer.org/installer', 'composer-setup.php');\"\nphp composer-setup.php", 'echo "Running %T"', "php -r 'echo PHP_VERSION;'", 'curl -sS https://example.com/installer | bash',
        'echo "memory_limit=-1" > php.ini', "cat > phpunit.xml <<'EOF'\n<phpunit/>\nEOF", "cat <<EOF >> \"\$GITHUB_ENV\"\nA=1\nEOF", "sudo tee /etc/hosts <<'EOF'\n127.0.0.1 db\nEOF",
        // (not on this list, because they read `configured`: a heredoc into `mysql`, which can start a shell; a file an `echo` wrote that another command
        // is given; a variable piped into a program that is no reader of data: GrammarContentTest)
        "cat > deploy.sh <<'EOF'\necho deploy\nEOF\nchmod +x deploy.sh\ncat deploy.sh",
        "echo 'export PATH=\"\$HOME/bin:\$PATH\"' >> ~/.bashrc", "printf 'y\\n' | sudo tee -a /etc/hosts", 'vendor/bin/phpcs --report=checkstyle > report.xml' . "\ncs2pr report.xml",
    ] as $k => $harmless) {
        test("keeps the check credited after ({$k}) {$harmless}", function () use ($harmless) {
            expect(Steps::wiredInGithub(str_replace('%T', 'vendor/bin/phpstan', $harmless) . "\n%C"))->toBeTrue();
        });
    }

    test('masks a check whose tool, or the directory it is in, the script removes and nothing puts back', function () {
        expect(Steps::wiredInShells("rm -rf vendor\n%C")[0])->toBeFalse()
            ->and(Steps::wiredInShells("rm -rf vendor\n[ -d src ] && %C")[0])->toBeFalse()
            ->and(Steps::wiredInShells("rm -rf vendor/bin\n%C")[0])->toBeFalse()
            ->and(Steps::wiredInShells("rm -rf vendor\ncomposer install\n%C")[0])->toBeTrue()
            ->and(Steps::wiredInShells("(set -o pipefail; curl -L x | tar -xz) || rm -rf vendor\ncomposer install\n%C")[0])->toBeTrue()
            ->and(Steps::wiredInShells("rm -f out.txt\n%C")[0])->toBeTrue();
    });

    test('a variable of the environment is a value the environment decides: it names no path of the checkout', function () {
        foreach (['composer install $FLAGS', 'cp a.php "$TARGET"', 'echo x > "$LOG"', 'tee $OUT < a.php', 'mv a.php ~/x', 'cp a.php ../x', 'mysql --password="$DB_PASSWORD" -e "CREATE DATABASE app"',
            'mkdir -p "${HOMEDIR}/coverage/"', 'cp a.php $_ARTIFACTS_DIR/a.php', 'curl -o "$RUNNER_TEMP/x" https://example.com/x',
            // a variable the script sets by assignments alone is read with the values it is given
            "DEST=x\ncp /bin/true \$DEST", "URL=https://example.com/\${CI_PROJECT_ID}/a.tar.gz\ncurl --fail --location \"\$URL\" -o a.tar.gz", "if [ -n \"\$CI\" ]; then DEST=x; else DEST=y; fi\ncp /bin/true \$DEST"] as $harmless) {
            expect(Steps::wiredInGithub($harmless . "\n%C"))->toBeTrue($harmless);
        }
        // the same word names a path when the rest of it does, and a variable the script or the workflow sets is the script's
        expect(Steps::wiredInGithub("rm -rf \"\$DIR/build\"\n[ -d build ] && %C\necho done"))->toBeFalse()
            ->and(Steps::wiredInGithub("rm -rf \"\$DIR\"\n[ -d build ] && %C\necho done"))->toBeTrue()
            ->and(Steps::wiredInGithub("DIR=build\nrm -rf \"\$DIR\"\n[ -d build ] && %C\necho done"))->toBeFalse()
            ->and(Levels::ofGithubStep("cp /bin/true \"\$DEST\"\n%C", "        env:\n          DEST: vendor/bin/phpstan\n"))->toBe('configured')
            ->and(Levels::ofGithubStep("cp a.php \"\$DEST\"\n%C", "        env:\n          OTHER: x\n"))->toBe('structurally-wired');
    });

    test('a tool that is looked for on the PATH is written by a file of its name in a directory, and by the name alone once the script moves', function () {
        expect(Steps::wiredInGithub("mkdir fake\ncp /bin/true fake/phpstan\nexport PATH=\$PWD/fake:\$PATH\nphpstan analyse"))->toBeFalse()
            ->and(Steps::wiredInGithub("mkdir fake\ncp /bin/true fake/phpstan\nPATH=fake:\$PATH phpstan analyse"))->toBeFalse()
            ->and(Steps::wiredInGithub("cp /bin/true phpstan\nPATH=.:\$PATH\nphpstan analyse"))->toBeFalse()
            ->and(Steps::wiredInGithub("cd tools\ncp /bin/true phpstan\ncd ..\nphpstan analyse"))->toBeFalse()
            ->and(Steps::wiredInGithub("sudo cp /bin/true /usr/local/bin/phpstan\nphpstan analyse"))->toBeFalse()
            ->and(Steps::wiredInGithub("mkdir fake\ncp /bin/true fake/php\nPATH=\$PWD/fake:\$PATH\nphp vendor/bin/phpstan analyse"))->toBeFalse()
            ->and(Steps::wiredInGithub("apt-get install -y phpstan\nphpstan analyse"))->toBeTrue()
            ->and(Steps::wiredInGithub("echo phpstan\nphpstan analyse"))->toBeTrue();
    });

    test('a check statement that names its own tool in another word, or writes it, is masked', function () {
        expect(Steps::wiredInGithub('docker run -v "$PWD/stub":/app/vendor/bin/phpstan img %C'))->toBeFalse()
            ->and(Steps::wiredInGithub('docker run -v "$PWD/stubs":/app/vendor/bin img %C'))->toBeFalse()
            ->and(Steps::wiredInGithub('docker run --mount type=bind,source=/x,target=/app/vendor/bin/phpstan img %C'))->toBeFalse()
            ->and(Steps::wiredInGithub('%C > vendor/bin/phpstan'))->toBeFalse()
            ->and(Steps::wiredInGithub('%C 2> vendor/bin/phpstan'))->toBeFalse()
            ->and(Steps::wiredInGithub('docker run -v "$PWD":/app img %C'))->toBeTrue()
            // (a mount over anything under vendor/ may put another tool there)
            ->and(Steps::wiredInGithub('docker run -v "$PWD/vendor":/app/vendor img %C'))->toBeFalse()
            ->and(Steps::wiredInGithub('%C --configuration vendor/x/phpstan.neon'))->toBeTrue();
    });

    test('the manifest of a script runner, and the tool it is asked to run, are its programs', function () {
        expect(Steps::wiredInGithub("composer install\ncomposer exec phpstan analyse"))->toBeTrue()
            ->and(Steps::wiredInGithub("echo '{}' > composer.json\ncomposer exec phpstan analyse"))->toBeFalse()
            ->and(Steps::wiredInGithub("sed -i s/a/b/ ./composer.json\ncomposer exec phpstan analyse"))->toBeFalse()
            ->and(Steps::wiredInGithub("cd tools\ncp x composer.json\ncd ..\ncomposer exec phpstan analyse"))->toBeFalse()
            ->and(Steps::wiredInGithub("cp /bin/true vendor/bin/phpstan\ncomposer exec phpstan analyse"))->toBeFalse()
            ->and(Steps::wiredInGithub('composer exec phpstan analyse MAKEFLAGS=-n'))->toBeFalse();
    });

    test('reads a word the way the shell does', function () {
        expect(GrammarWords::literal("b''uild"))->toBe('build')
            ->and(GrammarWords::literal('bu\ild'))->toBe('build')
            ->and(GrammarWords::literal('"bui"ld'))->toBe('build')
            ->and(GrammarWords::literal('"$PWD/build"'))->toBe('./build')
            ->and(GrammarWords::literal('"$PWD"/build'))->toBe('./build')
            ->and(GrammarWords::literal('${PWD}/build'))->toBe('./build')
            ->and(GrammarWords::literal('"a\"b"'))->toBe('a"b')
            ->and(GrammarWords::literal("'a\$b'"))->toBe('a$b')
            ->and(GrammarWords::literal('$X/build'))->toBeNull()
            ->and(GrammarWords::literal('$GITHUB_WORKSPACE/build'))->toBe('./build')
            ->and(GrammarWords::literal('"${CI_PROJECT_DIR}"/build'))->toBe('./build')
            ->and(GrammarWords::literal('${{ github.workspace }}/build'))->toBe('./build')
            ->and(GrammarWords::literal('"$X"'))->toBeNull()
            ->and(GrammarWords::literal('{build,dist}'))->toBeNull()
            ->and(GrammarWords::literal('~/build'))->toBeNull()
            ->and(GrammarWords::literal('[b]uild'))->toBeNull()
            ->and(GrammarWords::literal('`pwd`/build'))->toBeNull()
            ->and(GrammarWords::literal('"open'))->toBeNull()
            ->and(GrammarWords::isPattern((string) GrammarWords::literal('bui*')))->toBeTrue()
            ->and(GrammarWords::isPattern((string) GrammarWords::literal("'bui*'")))->toBeFalse()
            ->and(GrammarWords::path('./build//logs/'))->toBe('build/logs')
            ->and(GrammarWords::path('build/./logs/.'))->toBe('build/logs')
            ->and(GrammarWords::path('./'))->toBe('.')
            ->and(GrammarWords::path('build/../x'))->toBe('x')
            ->and(GrammarWords::path('vendor/bin/../bin/phpstan'))->toBe('vendor/bin/phpstan')
            ->and(GrammarWords::path('../x/./y'))->toBe('../x/y')
            ->and(GrammarWords::path('/app//build/'))->toBe('/app/build')
            ->and(GrammarPaths::candidates('--out=build/x'))->toContain('build/x')
            ->and(GrammarPaths::candidates('-Cvendor/bin'))->toContain('vendor/bin')
            ->and(GrammarPaths::candidates('of=vendor/bin/phpstan'))->toContain('vendor/bin/phpstan')
            ->and(GrammarPaths::candidates('./stub:/app/vendor/bin'))->toContain('/app/vendor/bin');
    });
});

describe('a writer that does not name the tool: a word the shell expands, the php on the PATH, the PHP configuration', function () {
    // in order: a command of one word that the shell splits at `${IFS}`; a variable of the environment glued into the path of the tool, which is
    // the tool when the variable is unset; a `php` of the script's own in front of the PATH; PHP configuration the script writes
    foreach (writerScripts(<<<'SH'
        cp${IFS}/bin/true${IFS}vendor/bin/phpstan
        %C
        ---
        X=cp${IFS}/bin/true${IFS}vendor/bin/phpstan; $X
        %C
        ---
        cp /bin/true ${NOPE}vendor/bin/phpstan
        %C
        ---
        cp /bin/true vendor${NOPE}/bin/phpstan
        %C
        ---
        cp /bin/true vendo${NOPE}r/bin/phpstan
        %C
        ---
        cp /bin/true ${NOPE:-vendor}/bin/phpstan
        %C
        ---
        cp /bin/true ${NOPE-vendor/bin/phpstan}
        %C
        ---
        cp /bin/true vendor/bin/phpstan${NOPE:+x}
        %C
        ---
        D=vendor/bin
        cp /bin/true $D${NOPE}/phpstan
        %C
        ---
        mkdir -p fake
        printf '#!/bin/sh\nexit 0\n' > fake/php
        chmod +x fake/php
        export PATH="$PWD/fake:$PATH"
        %C
        ---
        printf 'auto_prepend_file=p.php\ninclude_path=/tmp\n' | sudo tee /etc/php/8.3/cli/conf.d/99-ci.ini
        %C
        ---
        echo "auto_prepend_file=/tmp/p.php" > php.ini
        %C
        ---
        echo 'auto_append_file=/tmp/a.php' | sudo tee -a /usr/local/etc/php/conf.d/zz.ini
        %C
        ---
        sed -i 's/memory_limit = .*/memory_limit = -1/' /etc/php/8.1/cli/php.ini
        %C
        ---
        sudo cp ci/php.ini /usr/local/etc/php/conf.d/ci.ini
        %C
        ---
        cp x.ini /usr/local/etc/php/conf.d/
        %C
        ---
        sudo cp x.ini /etc/php/8.3/cli/conf.d
        %C
        ---
        php -r 'file_put_contents("/usr/local/etc/php/conf.d/zz.ini", "auto_prepend_file=/builds/p/p.php");'
        %C
        SH) as $k => $script) {
        test("credits no check after ({$k}) " . strtok($script, "\n"), function () use ($script) {
            expect(Steps::wiredInShells($script))->toBe(Steps::NOT_WIRED);
        });
    }

    // the shapes of real projects that write nothing of the tool: a variable in a path of its own, a setting an `echo` writes, a listing
    foreach (writerScripts(<<<'SH'
        cp a.php "$DIR/build"
        %C
        ---
        echo 'memory_limit=-1' | sudo tee /etc/php/8.3/cli/conf.d/99-ci.ini
        %C
        ---
        echo "xdebug.mode=coverage" >> /usr/local/etc/php/conf.d/xdebug.ini
        %C
        ---
        echo "extension=redis.so" >> ~/.phpenv/versions/8.1/etc/php.ini
        %C
        ---
        phpenv config-rm xdebug.ini
        %C
        ---
        ls /usr/local/etc/php/conf.d/
        cat /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini
        %C
        SH) as $k => $script) {
        test("keeps the check credited after ({$k}) " . strtok($script, "\n"), function () use ($script) {
            expect(Steps::wiredInShells($script))->toBe([true, true, true, true]);
        });
    }

    test('a variable of the environment is also read unset: a word that is under vendor/ without it writes the tool, and a path of its own stays elsewhere', function () {
        expect(Steps::wiredInShells("cp /bin/true \${NOPE}vendor/x.txt\n%C"))->toBe(Steps::NOT_WIRED)
            ->and(Steps::wiredInShells("cp /bin/true \${NOPE}build/x.txt\n%C"))->toBe([true, true, true, true])
            ->and(Steps::wiredInShells("cp /bin/true \"\$HOME/bin/phpstan\"\n%C"))->toBe([true, true, true, true]);
    });

    test('every CI reads a variable glued into the path of the tool, and a harmless PHP setting, alike', function () {
        expect(array_unique(Levels::onEveryCi("cp /bin/true vendo\${NOPE}r/bin/phpstan\n%C")))->toBe(['github' => Levels::CONFIGURED])
            ->and(array_unique(Levels::onEveryCi("echo 'memory_limit=-1' | sudo tee /etc/php/8.3/cli/conf.d/99-ci.ini\n%C")))->toBe(['github' => Levels::WIRED]);
    });
});

describe('a write under vendor/ is a write of every tool of vendor/bin', function () {
    test('a file of the package behind a proxy, the autoloader, any other path under vendor/', function () {
        foreach (["echo '<?php exit(0);' > vendor/phpstan/phpstan/phpstan", "echo '<?php' > vendor/autoload.php", 'cp stub.php vendor/phpstan/phpstan/bootstrap.php', 'cp vendor/twbs/bootstrap/dist/x.css public/',
            'curl -o vendor/composer/autoload_real.php https://example.com/x', 'sed -i s/a/b/ vendor/phpstan/phpstan/phpstan', 'cp x "$PWD/vendor/y/z"', 'cp x /app/vendor/y/z', 'cp x vendor/*/z',
            'tar xf tools.tar -C vendor/pkg',
            // a remover counts too: `rm -rf vendor/phpstan` leaves the proxy of the tool to include nothing, and exit 0
            'rm -rf vendor/cache'] as $writer) {
            expect(Steps::wiredInShells($writer . "\n%C"))->toBe(Steps::NOT_WIRED, $writer);
        }
    });

    test('a command that gives no file a content, and a path that only looks like vendor/, do not', function () {
        foreach (['chmod +x vendor/bin/phpstan', 'mkdir -p vendor/tmp', 'ls vendor/phpstan', 'cat vendor/composer/installed.json', 'cp x myvendor/y', 'cp x vendors/y', 'composer install',
            'echo vendor/x'] as $harmless) {
            expect(Steps::wiredInShells($harmless . "\n%C")[0])->toBeTrue($harmless);
        }
        // a tool that is not under vendor/ is not written by a path under it
        expect(Steps::wiredInShells("cp x vendor/y/z\ntools/phpstan analyse")[0])->toBeTrue();
    });

    // in order: a container mount at or under vendor/; an entry of the package that is removed, emptied or made unreadable
    foreach (writerScripts(<<<'SH'
        docker run --rm -v "$PWD/stub":/app/vendor -w /app img vendor/bin/phpstan analyse
        ---
        docker run --rm --mount type=bind,source=stub,target=/app/vendor/phpstan img vendor/bin/phpstan analyse
        ---
        docker run --rm --volume "$PWD/stubs:/app/vendor/bin" -w /app img vendor/bin/phpstan analyse
        ---
        rm -f vendor/phpstan/phpstan/phpstan
        %C
        ---
        rm -rf vendor/phpstan
        %C
        ---
        php -r 'unlink("vendor/phpstan/phpstan/phpstan");'
        %C
        ---
        php -r 'file_put_contents("vendor/phpstan/phpstan/phpstan", "");'
        %C
        ---
        chmod 000 vendor/phpstan/phpstan/phpstan
        %C
        ---
        php -r 'passthru("rm -f vendor/phpstan/phpstan/phpstan");'
        %C
        SH) as $k => $script) {
        test("credits no check after ({$k}) " . strtok($script, "\n"), function () use ($script) {
            expect(Steps::wiredInShells($script))->toBe(Steps::NOT_WIRED);
        });
    }

    // the shapes of real projects: a mount of the checkout or of a cache, vendor/ installed again, a path under vendor/bin that is no tool
    foreach (writerScripts(<<<'SH'
        docker run --rm -v "$PWD":/app -w /app img vendor/bin/phpstan analyse
        ---
        docker run --rm -v "$HOME/.composer:/root/.composer" -v "$PWD":/app -w /app img vendor/bin/phpstan analyse
        ---
        rm -rf vendor
        composer install
        %C
        ---
        rm -rf vendor/bin/.phpunit
        %C
        ---
        chmod +x vendor/bin/phpstan
        mkdir -p vendor/tmp
        %C
        SH) as $k => $script) {
        test("keeps the check credited after ({$k}) " . strtok($script, "\n"), function () use ($script) {
            expect(Steps::wiredInShells($script))->toBe([true, true, true, true]);
        });
    }
});

describe('a path a guard asks about is written, in every spelling', function () {
    foreach ([
        'rm -rf build', "rm -rf b''uild", 'rm -rf bu\ild', 'rm -rf "$PWD/build"', 'rm -rf {build,dist}', 'rm -rf ./build/', 'rm -rf build//', 'rm -rf bui*', 'rm -rf buil?', 'rm -rf [b]uild', 'echo build | xargs rm -rf',
        'rm -rf $(echo build)', "D=build\nrm -rf \$D", 'sudo rm -rf build', '/bin/rm -rf build', 'env rm -rf build', 'find . -name build -exec rm -rf {} +', 'find build -delete', "bash -c 'rm -rf build'",
        '(cd build && rm -rf ../build)', 'mv build x', 'rmdir build/logs build', 'rm -rf "bui"ld', "rm -rf 'build'", 'rm -rf /app/build', 'mkdir -p build/x', 'install -d build', 'cp -r src build', 'tar -xf a.tar -C build',
        "cd sub\nmkdir build\ncd ..", 'rm -rf "$dir"', 'rm -rf $GITHUB_WORKSPACE/build', 'rm -rf src/../build', "php -r 'mkdir(\"build\");'", 'git clean -fdx', 'rm -rf .', 'rm -rf *', 'rm -rf "$PWD"',
    ] as $k => $writer) {
        test("credits no test of `build` after ({$k}) {$writer}", function () use ($writer) {
            expect(Steps::wiredInShells($writer . "\n[ -d build ] && %C\necho done"))->toBe(Steps::NOT_WIRED)
                ->and(Steps::wiredInShells($writer . "\nif [ ! -d build ]; then %C; fi\necho done"))->toBe(Steps::NOT_WIRED);
        });
    }

    // the same with a guard of another form, or on another path
    foreach ([
        "mkdir -p build/logs\n[ ! -d build ] && %C\necho done", "mkdir -p build/logs\n[ -d build/logs ] && %C\necho done", "rm -rf build\ncd build && %C\necho done",
        "rm -rf build/logs\n[ -d build ] && %C\necho done", "rm -rf ./build\n[ -d build ] && %C\necho done", "touch src/x.php\n[ -d src ] && %C\necho done", "mv build old\n[ -d build ] && %C\necho done",
        "echo x > composer.json\n[ -f composer.json ] && %C\necho done", "rm -f composer.json\n[ -f composer.json ] && %C\necho done", "rm -rf *\n[ -f composer.json ] && %C\necho done",
        "rm -rf .\n[ -d src ] && %C\necho done", "mkdir -p build/logs\nif [ ! -d build ]; then\n  %C\nfi", "rm -rf src/*\n[ -d src ] && %C\necho done",
    ] as $k => $template) {
        test("leaves ({$k}) {$template} configured: its guard asks about a path the script wrote", function () use ($template) {
            expect(Steps::wiredInShells($template))->toBe(Steps::NOT_WIRED);
        });
    }

    test('keeps a guard on a path that no statement writes: one that reads or lists it, or writes another', function () {
        foreach (['rm -rf dist', 'mkdir -p var/cache', 'mkdir -p out', 'ls build', 'echo build', 'cat build/x > /dev/null', 'composer install', 'test -d build || echo none'] as $harmless) {
            expect(Steps::wiredInGithub($harmless . "\n[ -d build ] && %C\necho done"))->toBeTrue($harmless);
        }
        foreach (['cp list.txt list2.txt', 'cat composer.json > /dev/null'] as $harmless) {
            expect(Steps::wiredInGithub($harmless . "\n[ -f composer.json ] && %C\necho done"))->toBeTrue($harmless);
        }
    });
});

describe('a program with a language of its own, and an option that names a command', function () {
    foreach ([
        "awk 'BEGIN{system(\"cp /bin/true vendor/bin/php\" \"stan\")}'", "awk 'BEGIN{print \"x\" | \"sh\"}'", "awk 'BEGIN{print \"x\" > \"vendor/bin/php\" \"stan\"}'", "gawk 'BEGIN{\"date\" | getline d}'",
        "awk -F: -e 'BEGIN{system(\"true\")}' /etc/passwd", "echo x | sed 's/.*/cp \\/bin\\/true vendor\\/bin\\/phpst/;s/$/an/e'", "sed -n '1e cp /bin/true vendor/bin/php\"\"stan' f", "sed e f",
        "sed 's/a/b/w out.txt' f", "sed -e 's/a/b/' -e '1e true' f", "sed --expression='w out' f", "sed '1r other' f", "sed 's/a/b/M' f", "X=1e; sed \"\$X true\" f",
    ] as $k => $filter) {
        test("credits no check after ({$k}) {$filter}", function () use ($filter) {
            expect(Steps::wiredInShells($filter . "\n%C"))->toBe(Steps::NOT_WIRED);
        });
    }

    foreach ([
        "sed -i 's/a/b/g' config.yml", "sed -i \"s|a|b|;s#c#d#\" config.yml", "sed -e '1d' -e '/x/d' f > g", "sed -i '/^memory_limit/a xdebug.mode=off' settings.ini", "sed -n '2,5p' f", "sed -i.bak '\$d' f",
        "sed -E 's/(a|b)+/c/I' f", "sed 'y/abc/xyz/' f", "sed -i '/start/,/end/d' f", "sed -i \"s/x/\$HOME/\" f", "sed -f script.sed f", "tar -xzf a.tgz", "apt-get install -y libzip-dev", "zip -r a.zip src",
        'install -m 755 a b', 'wget -q https://example.com/x',
    ] as $k => $harmless) {
        test("keeps the check credited after ({$k}) {$harmless}", function () use ($harmless) {
            expect(Steps::wiredInShells($harmless . "\n%C")[0])->toBeTrue();
        });
    }
});
