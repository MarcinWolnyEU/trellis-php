<?php

declare(strict_types=1);

use Trellis\Safeguards\GrammarRunners;
use Trellis\Safeguards\GrammarTools;
use Trellis\Tests\Safeguards\Support\Steps;

// No upstream test: the runners of the credit grammar (`GrammarRunners`). A check behind `xargs`, `env`, `timeout`, `sudo`, `php`, `docker run`
// or a shell given `-c` is credited only in the exact forms of the runner's row; a program that runs its arguments and is no runner of the
// table hides the check (`GrammarTools::hidden()`). Nothing here runs a shell: the frozen oracle pins the verdicts of the runner families
// in bash, dash and ash (BashOracleTest), and RealToolsTest pins the script runners against what the real tools did.

describe('a runner is credited only in the exact forms of its row', function () {
    foreach ([
        'xargs %C', 'xargs -n1 %C', 'xargs -n 1 %C', 'xargs -0 %C', 'xargs -0 -t %C', 'xargs --null -t %C', 'xargs -P 2 %C', 'xargs -P 2 -n 1 %C', 'xargs --max-args=1 %C',
        'env %C', 'env -i %C', 'env -i FOO=1 %C', 'env -u FOO %C', 'env FOO=1 %C', 'env FOO=1 BAR=2 %C', '/usr/bin/env %C',
        'timeout 60 %C', 'timeout 1m %C', 'timeout -s KILL 60 %C', 'timeout --signal=KILL 60 %C', 'timeout -k 5 60 %C', 'timeout --kill-after 5 60 %C', 'timeout --preserve-status 60s %C',
        'timeout --preserve-status --foreground 60 %C',
        'nice %C', 'nice -n 5 %C', 'nice -n5 %C', 'nice -n 10 %C', 'nice --adjustment=5 %C', 'nice -n 5 timeout 30 %C', 'nohup %C', 'time %C', 'time -p %C',
        'sudo %C', 'sudo -E %C', 'sudo -E -H %C', 'sudo -E -H -n %C', 'sudo -u root %C', 'sudo -u nobody -g nogroup %C', 'sudo --preserve-env %C', 'sudo FOO=1 %C', 'sudo timeout 60 nice %C',
        'php vendor/bin/phpstan analyse', 'php -d memory_limit=-1 %C', 'php -dmemory_limit=-1 %C', 'php -d memory_limit=-1 -d xdebug.mode=off vendor/bin/phpstan analyse',
        'php -dmemory_limit=1G -n -q vendor/bin/phpstan analyse', 'php -f vendor/bin/phpstan analyse', 'php -n -c tests/php.ini vendor/bin/phpstan analyse',
        'docker run --rm img %C', 'docker run --rm -it img %C', 'docker run --rm -v "$PWD":/app -w /app img %C', 'docker run --rm -v "$PWD":/app -w /app -e FOO=1 img %C',
        'docker run --pull never --name t img %C', 'docker exec -T ctr %C', 'docker compose exec -T app %C', 'docker compose run --rm app %C', 'docker-compose run --rm app %C',
        // a shell given its script with -c, behind a runner: the script is read by the grammar as a script of its own
        "sudo bash -c '%C'", "sudo bash -lc '%C'", "sudo bash -ec '%C; true'", "sudo sh -euxc '%C'", "sudo bash --noprofile --norc -o errexit -c '%C'", "sudo bash -o pipefail -c '%C | cat'",
        "sudo bash -c 'true && %C'", 'docker run --rm img bash -c "%C"', "docker run --rm img sh -c 'cd src && %C'",
    ] as $k => $template) {
        test("credits ({$k}) {$template}", function () use ($template) {
            expect(Steps::wiredInGithub($template))->toBeTrue();
        });
    }

    foreach ([
        // xargs runs nothing when its input is empty with these (the standard input of a step is)
        'xargs -r %C', 'xargs --no-run-if-empty %C', 'xargs -I{} %C {}', 'xargs -I {} %C {}', 'xargs -i %C', 'xargs -L1 %C', 'xargs -E x %C', 'xargs -a list.txt %C', 'xargs -d , %C', 'xargs -s 100 %C',
        'xargs -x %C', 'xargs -p %C', 'xargs -p -a list.txt %C', 'xargs -n x %C', 'xargs --unknown %C', "printf '' | xargs -r %C", 'echo a | xargs -I{} %C {}',
        // a shell that only parses, options that are not read, and a statement that starts with the shell (it is no runner of a check)
        "sudo bash -nc '%C'", "sudo bash -n -c '%C'", "sudo bash -cn '%C'", "sudo sh -n -c '%C'", "sudo bash -o noexec -c '%C'", "timeout 60 bash -o noexec -c '%C'", "sudo bash -vc '%C'",
        "sudo bash -rc '%C'", "sudo bash --posix -c '%C'", "sudo bash -ic '%C'", "sudo bash +e -c '%C'", "sudo bash -O extglob -c '%C'", "sudo bash --rcfile x -c '%C'", "sudo zsh -c '%C'",
        "bash -n -c '%C'", "sh -n -c '%C'", "bash -nc '%C'", "echo start\nsh -c '%C'", 'bash -n vendor/bin/phpstan analyse', 'sudo bash vendor/bin/phpstan analyse',
        // the script of a shell is read by the grammar: one line, every check credited there, nothing after it
        "sudo bash -c '%C; true'", "sudo bash -c '%C || true'", "sudo bash -c '%C' x y", "sudo bash -c 'true' %C", "sudo bash -c 'cp /bin/true vendor/bin/phpstan; %C'",
        "sudo bash -c 'stdbuf -oL %C || true; %C'", "sudo bash -c 'cd /tmp && %C'", "sudo bash -c 'exit 0; %C'", "sudo bash -c '! %C'", 'sudo bash -c "%C $X"', "sudo bash -c 'sudo bash -c \"%C\"'",
        "sudo bash -c '%C | cat'", "sudo sh -c '[[ -f x ]] && %C'", "sudo bash -c '%C\necho done'",
        // docker: an entrypoint is another program; a detached container passes no status on; a variable that changes the shell in the container
        'docker run --entrypoint=true img %C', 'docker run --entrypoint true img %C', 'docker run --rm --entrypoint "" img %C', 'docker compose run --rm --entrypoint true app %C',
        'docker-compose run --entrypoint=/bin/true app %C', 'docker run -d img %C', 'docker run --rm -d img %C', 'docker run -dit img %C', 'docker run --detach img %C', 'docker exec -d ctr %C',
        'docker compose run -d app %C', 'docker compose up -d %C', 'docker run --read-only img %C', 'docker run --unknown img %C', 'docker run -e BASH_ENV=x.sh img %C', 'docker run --env ENV=x img %C',
        'docker run img',
        // env, timeout, nice, nohup, time, sudo, php, phpdbg: an option that is not in the row, or a word that is not the check
        'env -C /tmp %C', 'env -C src %C', 'env --chdir=/tmp %C', 'env -0 %C', 'env - %C', 'env -S true %C', 'env -S "x" %C', 'env -v %C', 'env true %C', 'env FOO=1 true %C', 'env IFS=x %C',
        'env BASH_ENV=x.sh %C', 'env PATH=/nonexistent %C', 'env -- %C', 'timeout %C', 'timeout 60 true %C', 'timeout x %C', 'timeout -t 60 %C', 'timeout -s kill; 60 %C',
        'timeout --signal=KILL --unknown 60 %C', 'nice -5 %C', 'nice -n x %C', 'nice --unknown %C', 'nice true %C', 'nohup true %C', 'nohup -x %C', 'time -v %C', 'time true %C',
        'sudo -b %C', 'sudo --background %C', 'sudo -E -b %C', 'sudo -l %C', 'sudo -v %C', 'sudo -e %C', 'sudo -s %C', 'sudo -i %C', 'sudo -S %C', 'sudo true %C', 'sudo -- %C', 'sudo LD_PRELOAD=x.so %C',
        'php -r x %C', 'php -z x %C',
        'php -i vendor/bin/phpstan analyse', 'php -s vendor/bin/phpstan analyse', 'php -w vendor/bin/phpstan analyse', 'php -v vendor/bin/phpstan analyse', 'php -c "$INI" vendor/bin/phpstan analyse',
        "echo auto_prepend_file=x.php > tests/php.ini\nphp -c tests/php.ini vendor/bin/phpstan analyse", "cp ci.ini ./tests/php.ini\nphp -n -c tests/php.ini vendor/bin/phpstan analyse",
        "php -r 'exit(0);' vendor/bin/phpstan analyse", 'php -d auto_prepend_file=x.php vendor/bin/phpstan analyse', 'php -dauto_prepend_file=x.php vendor/bin/phpstan analyse',
        'php -d disable_functions=exit vendor/bin/phpstan analyse', 'php -d vendor/bin/phpstan analyse', 'phpdbg vendor/bin/phpstan analyse', 'phpdbg -q vendor/bin/phpstan analyse', 'phpdbg -qrr vendor/bin/phpstan analyse',
        'phpdbg -qrr -d auto_prepend_file=x.php vendor/bin/phpstan analyse',
        // an assignment in front of the check that changes what a runner runs
        'MAKEFLAGS=-n %C', 'BASH_ENV=x.sh %C', 'SHELL=/bin/true %C', 'LD_PRELOAD=x.so %C', 'PHPRC=. %C', 'COMPOSER=other.json %C', 'NODE_OPTIONS=x %C', 'npm_config_ignore_scripts=true %C',
    ] as $k => $template) {
        test("leaves ({$k}) {$template} configured", function () use ($template) {
            expect(Steps::wiredInShells($template))->toBe(Steps::NOT_WIRED);
        });
    }

    test('masks the other copies of a kind when one copy runs in a detached container (the recognizer reads no invocation in it)', function () {
        $skip = '[ -n "$SKIP" ] && %C';
        expect(Steps::wiredInShells("docker run -dit img %C || false\n$skip\ntouch out.txt")[0])->toBeFalse()
            ->and(Steps::wiredInShells("docker run -d img %C\n$skip\ntouch out.txt")[0])->toBeFalse()
            ->and(Steps::wiredInShells("docker run --detach img %C\n%C\necho done")[0])->toBeFalse()
            ->and(Steps::wiredInShells("docker run --rm -it img %C\n$skip\ntouch out.txt")[0])->toBeTrue();
    });

    // (what the real tools do with a command they are given is frozen in Fixtures/real-tools/runner-tools.tsv, which RealToolsTest reads)
    test('the runners the real tools did not bear out are no runners of a check', function () {
        foreach (['npx %C', 'npx --no-install %C', 'npx -y %C', 'npx phpstan analyse', 'npm exec %C', 'npm exec -- %C', 'yarn %C', 'yarn -s %C', 'yarn run %C', 'yarn phpstan', 'ddev exec %C', 'lando %C', 'lando php %C'] as $template) {
            expect(Steps::wiredInShells($template))->toBe(Steps::NOT_WIRED, $template);
        }
        expect(Steps::wiredInShells('yarn exec %C')[0])->toBeTrue()
            ->and(Steps::wiredInShells('yarn --silent exec %C')[0])->toBeTrue()
            ->and(Steps::wiredInShells('composer exec %C')[0])->toBeTrue()
            ->and(Steps::wiredInShells('pnpm exec %C')[0])->toBeTrue();
    });

    // run in bash 5.2, dash 0.5.12 and busybox ash 1.37: dash stops at every long option, ash at --norc and --noprofile, bash at one after a short option;
    // none of them runs the script then, as in a Jenkins step `cd -- src && nice sh -o xtrace --login -c 'C'`
    test('credits the long options of a shell that is given its script with -c for bash alone, in front of its short options', function () {
        foreach (["sudo sh --login -c '%C'", "sudo sh -o xtrace --login -c '%C'", "nice sh -o xtrace --login -c '%C' > log 2>&1", "sudo dash --login -c '%C'", "sudo sh --norc -c '%C'",
            "sudo sh --noprofile --norc -ec '%C'", "sudo bash -x --login -c '%C'", "sudo bash -e --norc -c '%C'", "sudo bash -c --login '%C'", "sudo bash -o xtrace --login -c '%C'",
            "sudo bash --login -x --norc -c '%C'", "sudo sh -o pipefail -c '%C'", "sudo dash -e -o pipefail -c '%C'"] as $template) {
            expect(Steps::wiredInShells($template))->toBe(Steps::NOT_WIRED, $template);
        }
        foreach (["sudo bash --login -c '%C'", "sudo bash --noprofile --norc -ec '%C'", "sudo bash --login -o pipefail -ec '%C'", "sudo sh -l -c '%C'", "sudo sh -o errexit -c '%C'", "sudo bash -c '%C'", "sudo bash -o pipefail -ec '%C'"] as $template) {
            expect(Steps::wiredInShells($template)[0])->toBeTrue($template);
        }
    });

    test('reads the options of a runner with their arity: a long option takes its value from the next word, a short one may hold it', function () {
        expect(GrammarRunners::read(['timeout', '--kill-after', '5', '60', 'vendor/bin/phpstan'], false))->not->toBeNull()
            ->and(GrammarRunners::read(['timeout', '--kill-after=5', '60', 'vendor/bin/phpstan'], false))->not->toBeNull()
            ->and(GrammarRunners::read(['timeout', '-k5', '60', 'vendor/bin/phpstan'], false))->not->toBeNull()
            ->and(GrammarRunners::read(['timeout', '--kill-after', '60', 'vendor/bin/phpstan'], false))->toBeNull()
            ->and(GrammarRunners::read(['timeout', '-k', 'x', '60', 'vendor/bin/phpstan'], false))->toBeNull()
            ->and(GrammarRunners::read(['nice', '-n', 'vendor/bin/phpstan'], false))->toBeNull()
            ->and(GrammarRunners::read(['make', 'phpstan'], false)['files'] ?? [])->toBe(['Makefile', 'makefile', 'GNUmakefile'])
            ->and(GrammarRunners::read(['make', 'MAKEFLAGS=-n', 'phpstan'], false))->toBeNull()
            ->and(GrammarRunners::read(['make', '-n', 'phpstan'], false))->toBeNull()
            ->and(GrammarRunners::read(['make', '-C', 'src', 'phpstan'], false))->toBeNull()
            ->and(GrammarRunners::read(['composer', '--working-dir=/tmp', 'phpstan'], false))->toBeNull()
            ->and(GrammarRunners::read(['composer', 'run-script', 'phpstan', '--', '--level=5'], false))->not->toBeNull()
            ->and(GrammarRunners::programIndex(['sudo', '-E', 'cp', 'a', 'b']))->toBe(2)
            ->and(GrammarRunners::programIndex(['php', 'vendor/bin/phpunit', '--version']))->toBe(1)
            ->and(GrammarRunners::programIndex(['env', '-C', '/tmp', 'cp', 'a', 'b']))->toBe(0);
    });
});

describe('a program that runs its arguments and is no runner of the table', function () {
    foreach ([
        'stdbuf -oL %C', 'ionice -c3 %C', 'flock /tmp/l %C', 'flock -n /tmp/l %C', 'setsid %C', 'setsid -w %C', 'chrt -b 0 %C', 'taskset 1 %C', "script -qc '%C' /dev/null", 'bash vendor/bin/phpstan analyse',
        'sh ./vendor/bin/phpstan analyse', 'setarch x86_64 %C', 'linux64 %C', 'prlimit --nofile=1024 %C', "su -c '%C'", 'unknownwrapper %C', './run %C', 'busybox sh vendor/bin/phpstan analyse', 'sudo ionice -c3 %C',
        'watch -n1 %C', 'strace -f %C', 'catchsegv %C', 'git bisect run %C', 'parallel %C', 'wine %C',
    ] as $k => $hidden) {
        test("credits no copy of the check next to ({$k}) {$hidden}", function () use ($hidden) {
            expect(Steps::wiredInShells($hidden))->toBe(Steps::NOT_WIRED)
                ->and(Steps::wiredInShells($hidden . " || true\n%C"))->toBe(Steps::NOT_WIRED)
                ->and(Steps::wiredInShells("%C\n" . $hidden . ' || true'))->toBe(Steps::NOT_WIRED)
                ->and(Steps::wiredInShells('( ' . $hidden . " || true )\n[ -f composer.json ] && %C\necho done"))->toBe(Steps::NOT_WIRED)
                ->and(Steps::wiredInShells('if ' . $hidden . "; then echo ok; fi\n%C"))->toBe(Steps::NOT_WIRED);
        });
    }

    test('a command that is known to leave its arguments alone hides nothing', function () {
        foreach (['echo %C', 'echo "%C" || true', 'ls vendor/bin/phpstan', 'git commit -m "run phpstan" || true', 'composer require phpstan/phpstan || true', 'apt-get install -y phpstan || true', 'printf "%s\n" "%C"',
            'grep -q "phpstan analyse" Makefile || true', 'sudo apt-get install phpstan', 'wget https://example.com/phpstan || true', 'composer global require phpstan/phpstan', 'mkdir -p build/phpstan'] as $plain) {
            expect(Steps::wiredInGithub($plain . "\n%C"))->toBeTrue($plain);
        }
    });

    test('reads the kinds a statement hides', function () {
        expect(GrammarTools::hidden('stdbuf -oL vendor/bin/phpstan analyse'))->toBe(['typecheck' => true])
            ->and(GrammarTools::hidden("script -qc 'vendor/bin/phpunit' /dev/null"))->toBe(['test' => true])
            ->and(GrammarTools::hidden('sudo flock l vendor/bin/phpcs src'))->toBe(['lint' => true])
            ->and(GrammarTools::hidden('echo vendor/bin/phpstan analyse'))->toBe([])
            ->and(GrammarTools::hidden('composer require phpunit/phpunit'))->toBe([])
            ->and(GrammarTools::hidden('x ' . str_repeat('php ', 9)))->toBeNull();
    });

    test('a check among the arguments of a program that may run them is a copy nothing is known about', function () {
        foreach (["tar --to-command='vendor/bin/phpstan' -xf a.tar vendor/bin/phpstan", 'tar -I vendor/bin/phpstan -xf a.tar', 'apt-get -o DPkg::Pre-Invoke::=x install vendor/bin/phpstan',
            'zip -TT vendor/bin/phpstan a.zip', 'install --strip-program x vendor/bin/phpstan b', 'wget --use-askpass=x vendor/bin/phpstan', 'sed -n 1p vendor/bin/phpstan',
            'mysql -e x vendor/bin/phpstan', 'psql -c x vendor/bin/phpstan'] as $statement) {
            expect(GrammarTools::hidden($statement))->toBe(['typecheck' => true], $statement);
        }
        foreach (['tar -xf a.tar vendor/bin/phpstan', 'apt-get install -y phpstan', 'zip -r a.zip vendor/bin/phpstan', 'wget -q vendor/bin/phpstan', 'mysqladmin create phpstan'] as $statement) {
            expect(GrammarTools::hidden($statement))->toBe([], $statement);
        }
    });
});
