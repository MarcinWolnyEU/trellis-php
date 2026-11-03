<?php

declare(strict_types=1);

use Trellis\Safeguards\GrammarFacts;
use Trellis\Tests\Safeguards\Support\Levels;
use Trellis\Tests\Safeguards\Support\Steps;

// No upstream test: the vocabularies of the credit grammar, as allow-lists: the builtins a statement may be, the ways to set the variable a
// status is captured in, what the lexer makes of a `[[` test, `$[ ]`, a comment that ends in a backslash and a statement that is a number,
// and a known value among the arguments of a check. A word that is on no list puts the script outside the grammar: it reads `configured`.

describe('the builtins of a statement', function () {
    foreach (['echo start', 'printf "%s\n" ok', 'true', ':', 'pwd', 'export FOO=1', 'export FOO', 'unset FOO', 'type php', 'FOO=1', 'command -v php', 'echo a | cat', ': > log', 'export PATH=$PATH:bin', 'export PATH="$HOME/.composer/vendor/bin:$PATH"', 'PATH=$PWD/vendor/bin:$PATH', 'COMPOSER_HOME=/tmp/composer', 'export COMPOSER_MEMORY_LIMIT=-1', 'export COMPOSE_FILE=docker-compose.yml:docker-compose.mysql.yml'] as $k => $statement) {
        test("credits ({$k}) a check after `{$statement}`", function () use ($statement) {
            expect(Steps::wiredInShells($statement . "\n%C")[0])->toBeTrue();
        });
    }

    foreach ([
        "mapfile -t -C 'exit 0;:' -c 1 arr < /etc/passwd", 'readarray -t lines < list.txt', 'jobs -x exit 0', 'hash -p /bin/true phpstan', 'hash -r', 'enable -n test', 'coproc cat', 'select x in a b; do break; done',
        'disown', 'bind -x "\C-x":x', 'complete -r', 'fc -l', 'history', 'printf -v SKIP 1', 'printf -vSKIP 1', 'let SKIP=1', 'read x < list.txt', 'declare x=1', 'typeset x=1', 'readonly x=1', 'local x=1',
        'shift', 'getopts a OPT', 'umask 022', 'ulimit -c 0', 'wait', "trap 'exit 0' EXIT", 'exec true', 'eval true', 'source /dev/null', '. /dev/null', 'alias phpstan=true', 'shopt -uo errexit', 'builtin true',
        'command true', 'kill -0 $$', 'return', 'break', 'time true', 'times', 'dirs', 'pushd src', 'caller', 'chdir src', 'set -f', 'set --', 'export -n SKIP', 'export -f f', 'unset PATH', 'unset -v SKIP',
        'PATH=/nonexistent', 'export PATH=/nonexistent', 'PATH=$(echo /nonexistent)', 'IFS=:', 'export IFS=:', 'CDPATH=/', 'ENV=/tmp/x', 'BASH_ENV=/tmp/x', 'PROMPT_COMMAND="exit 0"', 'SHELLOPTS=errexit',
        'BASHOPTS=x', 'COMP_WORDS=x', 'COMPREPLY=x', 'BASHPID=1', 'BASH_ARGV=x', 'PROMPT_DIRTRIM=1', 'GLOBIGNORE="*"', 'POSIXLY_CORRECT=1', 'BASH_CMDS[phpstan]=/bin/true', 'x[0]=1', 'arr=(1 2)', 'OPTIND=5', 'RANDOM=1', 'TMOUT=1',
    ] as $k => $statement) {
        test("leaves ({$k}) a check after `{$statement}` configured: a word the grammar knows nothing about", function () use ($statement) {
            expect(Steps::wiredInShells($statement . "\n%C")[0])->toBeFalse();
        });
    }

    test('lets a subshell run what stays in it, and no word that reaches out', function () {
        foreach (['( cd src ); %C', '( set +e ); %C', '( read x < list.txt ); %C', '( mapfile x < list.txt ); %C'] as $template) {
            expect(Steps::wiredInShells($template)[0])->toBeTrue($template);
        }
        foreach (['( kill $PPID ); %C', "( eval 'kill \$PPID' ); %C", '( exit 0 ); %C', '( exec true ); %C', '( kill -9 $$ ); %C'] as $template) {
            expect(Steps::wiredInShells($template)[0])->toBeFalse($template);
        }
    });
});

describe('ways to set the status variable that an assignment count does not see', function () {
    foreach (['printf -vrc 0', 'printf -v rc 0', 'x[rc=0]=1', 'x[rc+=1]=1', 'let rc=0', '(( rc = 0 ))', ': $((rc=0))', 'echo $[rc=0]', 'read rc < list.txt', 'mapfile rc < list.txt', 'declare rc=0', 'for rc in 0; do :; done', ': ${rc:=0}', ': ${rc=0}', 'unset rc', 'getopts a rc'] as $k => $fact) {
        test("masks ({$k}) a captured status when `{$fact}` can set it", function () use ($fact) {
            expect(Steps::wiredInShells("%C || rc=\$?\n{$fact}\nexit \$rc")[0])->toBeFalse();
        });
    }

    test('credits the capture that nothing else touches', function () {
        expect(Steps::wiredInShells("%C || rc=\$?\nexit \$rc")[0])->toBeTrue()
            ->and(Steps::wiredInShells("%C || rc=\$?\necho x\nexit \$rc")[0])->toBeTrue();
    });
});

describe('the lexer: a `[[` test, a comment that ends in a backslash, `$[ ]` and a statement that is a number', function () {
    test('puts a [[ test back together only while it is open, and reads one that is closed and has words after it as it is', function () {
        // (a check behind a test that is no single guard is not credited, also at the end of a script; the test is still one statement)
        expect(Steps::wiredInShells('[[ -f composer.json && -d src ]] && %C')[0])->toBeFalse()
            ->and(Steps::wiredInShells("[[ -f composer.json && -d src ]] && echo yes\n%C")[0])->toBeTrue()
            ->and(Steps::wiredInShells("true && [[ -f composer.json ]] > /dev/null\nh='exit 0'\ntrap \"\$h\" EXIT\necho ]]\n%C")[0])->toBeFalse()
            ->and(Steps::wiredInShells("true && [[ -f composer.json ]] > /dev/null\n[ -d / ] && exit 0\necho ]]\n%C")[0])->toBeFalse()
            ->and(Steps::wiredInShells("true && [[ -f composer.json ]] > /dev/null\n[ -n \"\$CI\" ] && exit 0\necho ]]\n%C")[0])->toBeFalse()
            ->and(Steps::wiredInShells("true && [[ -f composer.json ]] > /dev/null\nshopt -uo errexit\necho ]]\n%C")[0])->toBeFalse();
    });

    test('does not continue a comment onto the next line, and reads $[ … << … ] as arithmetic', function () {
        expect(Steps::wiredInShells("echo x # \\\nexit 0\n%C"))->toBe(Steps::NOT_WIRED)
            ->and(Steps::wiredInShells("x=\$[1<<30]\n%C\necho done")[0])->toBeTrue()
            ->and(Steps::wiredInShells("echo \$[1 << 3]\n%C\necho done")[0])->toBeTrue()
            ->and(Steps::wiredInShells("echo \"a # b\" \\\n  c\n%C")[0])->toBeTrue();
    });

    test('reads a script with a statement that is only an integer: no TypeError, and the CI file is not dropped', function () {
        foreach (["%C\n1", "1\n%C", "%C && (( 0 ))", "%C\n007", "0\n%C", "%C\n1 2", "%C; 1", "if 1; then %C; fi", "[ -f 1 ] && %C\necho done", "%C\n-1", "%C\n1e3", "%C\n0x10"] as $template) {
            expect(Steps::wiredInShells($template))->toBeArray();
        }
        expect(Steps::wiredInGithub("%C\n1"))->toBeTrue()
            ->and(Levels::ofGithubStep("%C\n1"))->toBe('structurally-wired')
            ->and(Levels::ofFile('.gitlab-ci.yml', "123:\n  script:\n    - " . Steps::CHECK . "\n    - 1\n"))->not->toBe('unknown');
    });
});

describe('a known value among the arguments of a check', function () {
    test('a value that turns the statement into no check takes its credit', function () {
        $matrix = static fn(string $values): string => "    strategy:\n      matrix:\n        args: {$values}\n";
        expect(Levels::ofGithubStep('vendor/bin/phpstan analyse ${{ matrix.args }}', '', $matrix("['--version']")))->toBe('configured')
            ->and(Levels::ofGithubStep('vendor/bin/phpstan analyse ${{ matrix.args }}', '', $matrix("['--level=5', '--help']")))->toBe('configured')
            ->and(Levels::ofGithubStep('vendor/bin/phpstan analyse ${{ matrix.args }}', '', $matrix("['--level=5', '--level=6']")))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep('vendor/bin/phpstan analyse $ARGS', "        env:\n          ARGS: --version\n"))->toBe('configured')
            ->and(Levels::ofGithubStep('vendor/bin/phpstan analyse "$ARGS"', '', "    env:\n      ARGS: --version\n"))->toBe('configured')
            ->and(Levels::ofGithubStep('vendor/bin/phpstan analyse ${ARGS}', '', '', "env:\n  ARGS: --help\n"))->toBe('configured')
            ->and(Levels::ofGithubStep('vendor/bin/phpstan analyse $ARGS', "        env:\n          ARGS: --level=5\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep('vendor/bin/phpstan analyse ${{ env.ARGS }}', "        env:\n          ARGS: --version\n"))->toBe('configured')
            ->and(Levels::ofGithubStep('vendor/bin/phpstan analyse $ARGS', "        env:\n          ARGS: \${{ inputs.args }}\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep('vendor/bin/phpstan analyse $ARGSX', "        env:\n          ARGS: --version\n"))->toBe('structurally-wired');
    });

    test('a value the script gives a variable that takes the check out of the statement', function () {
        expect(Steps::wiredInShells("ARGS=--version\nvendor/bin/phpstan analyse \$ARGS"))->toBe(Steps::NOT_WIRED)
            ->and(Steps::wiredInShells("ARGS='--version'\nvendor/bin/phpstan analyse \${ARGS}"))->toBe(Steps::NOT_WIRED)
            ->and(Steps::wiredInShells("ARGS=--help\nvendor/bin/phpstan analyse \"\$ARGS\""))->toBe(Steps::NOT_WIRED)
            ->and(Steps::wiredInShells("ARGS=--version\nvendor/bin/phpstan \$ARGS"))->toBe(Steps::NOT_WIRED)
            // the words as the tool gets them: a quoted `--version` is `--version`
            ->and(Steps::wiredInShells('vendor/bin/phpstan analyse "--version"'))->toBe(Steps::NOT_WIRED)
            ->and(Steps::wiredInShells("vendor/bin/phpstan analyse '--help'"))->toBe(Steps::NOT_WIRED)
            ->and(Steps::wiredInShells('vendor/bin/phpstan analyse --level=5 "src" --memory-limit="1G"')[0])->toBeTrue()
            ->and(Steps::wiredInShells('vendor/bin/phpstan analyse -c "my phpstan.neon"')[0])->toBeTrue()
            ->and(Steps::wiredInShells("ARGS='-c phpstan.neon'\nvendor/bin/phpstan analyse \$ARGS")[0])->toBeTrue()
            ->and(Steps::wiredInShells("LEVEL=5\nvendor/bin/phpstan analyse --level=\$LEVEL")[0])->toBeTrue()
            ->and(Steps::wiredInShells('vendor/bin/phpstan analyse $ARGS')[0])->toBeTrue();
    });

    test('the values the CI file gives a variable, as the facts of a script hold them', function () {
        $facts = new GrammarFacts([], ['ARGS', "?ARGS='--version'", '?{{matrix.args}}=--version', '?{{matrix.args}}=-v', "PLAIN='x'"]);
        expect($facts->argumentsOf('ARGS'))->toBe(['--version'])
            ->and($facts->argumentsOf('{{matrix.args}}'))->toBe(['--version', '-v'])
            ->and($facts->argumentsOf('PLAIN'))->toBe(['x'])
            ->and($facts->argumentsOf('OTHER'))->toBe([])
            ->and($facts->valuesOf('ARGS'))->toBeNull()
            ->and($facts->constants())->toBe(['PLAIN' => 'x']);
    });
});
