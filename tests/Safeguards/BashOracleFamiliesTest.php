<?php

declare(strict_types=1);

use Trellis\Tests\Safeguards\Fixtures\OracleCores;
use Trellis\Tests\Safeguards\Support\Steps;

// No upstream test: the cores of the bash oracle (`Fixtures/bash-oracle/cores/`, read through `OracleCores`). The list holds a family
// for every production, vocabulary and allow-list entry the unit tests name, and no script whose verdict differs from run to run.

describe('the cores of the oracle', function () {
    test('no core has a background job nobody waits for or a process substitution, and the productions of the grammar and the shapes that look wired while bash passes them are in the list', function () {
        $cores = OracleCores::all();
        // a background job that the script waits for (`wait` in the core) ends before the script does, and its verdict is the same in every run
        $racy = array_values(array_filter($cores, static fn(string $core): bool => preg_match('~<\(|>\(~', $core) === 1 || (preg_match('~(?<![&>|<])&(?![&>])~', $core) === 1 && !str_contains($core, 'wait'))));
        $falseWired = OracleCores::family('false-wired-shapes');
        // the sandbox of the oracle has a writable parent, so the one of these scripts that writes there is a core like the others
        $left = array_values(array_diff(array_filter($falseWired, static fn(string $s): bool => preg_match('~(?<![&>|<])&(?![&>])|<\(|>\(~', $s) !== 1), $cores));
        expect($racy)->toBe([])
            ->and(count($falseWired))->toBeGreaterThan(90)
            ->and($left)->toBe([])
            ->and(implode("\n", $cores))->toContain('cd ..; { vendor/bin/phpstan analyse | tee log; }')
            ->and(count(OracleCores::family('grammar-productions')))->toBeGreaterThan(600);
    });
});

describe('the vocabularies of the grammar in the oracle', function () {
    $cores = OracleCores::family('grammar-vocabularies');
    $text = implode("\n", $cores);

    test('has a shape for each builtin of bash, dash and ash, allowed or not', function () use ($text) {
        $missing = [];
        foreach (explode(' ', 'echo printf true false pwd cd export unset type test command mapfile readarray jobs hash enable coproc select disown bind complete compgen fc history help let read declare typeset readonly local shift getopts umask ulimit wait trap exec eval source alias unalias shopt builtin kill logout suspend return break continue time times dirs pushd popd caller chdir set') as $word) {
            preg_match('~(?:^|\n|; |&& |\( )' . preg_quote($word, '~') . '(?= |\n|$)~', $text) === 1 || $missing[] = $word;
        }
        expect($missing)->toBe([]);
    });

    test('has a shape for each special variable, each way to set a status, each cd target and each CI variable of the allow-lists', function () use ($text) {
        $missing = [];
        $names = 'PATH IFS CDPATH ENV BASH_ENV PROMPT_COMMAND SHELLOPTS BASHOPTS GLOBIGNORE PS4 POSIXLY_CORRECT BASH_CMDS OPTIND RANDOM SECONDS LINENO HOME TMOUT'
            . ' GITHUB_REF GITHUB_EVENT_NAME GITHUB_REF_NAME GITHUB_REPOSITORY_OWNER GITHUB_ACTIONS CI_COMMIT_REF_NAME CI_COMMIT_BRANCH CI_MERGE_REQUEST_ID CI_PIPELINE_SOURCE GITLAB_CI'
            . ' TRAVIS_PHP_VERSION TRAVIS_BRANCH BUILD_NUMBER JOB_NAME JENKINS_URL RUNNER_OS CIRCLE_BRANCH CIRCLECI BITBUCKET_BRANCH SEMAPHORE_GIT_BRANCH DRONE_BRANCH BUILDKITE_BRANCH'
            . ' TEAMCITY_VERSION APPVEYOR CONTINUOUS_INTEGRATION CI USER PWD SHELL HOSTNAME UID BASH_VERSION OSTYPE SKIP PHP_VERSION DB COVERAGE RUN_PHPSTAN MODE MATRIX_PHP LINT';
        // a name as a word of its own: `CI` in `CI_COMMIT_BRANCH` or `PATH` in `CDPATH` is no shape of it
        foreach (explode(' ', $names) as $name) {
            preg_match('~(?<![A-Za-z0-9_])' . preg_quote($name, '~') . '(?![A-Za-z0-9_])~', $text) === 1 || $missing[] = $name;
        }
        foreach (['cd src &&', 'cd "src"', "cd 'tests'", 'cd ./src', 'cd src/ ', 'cd -- src', 'cd .. &&', 'cd ../src', 'cd src/..', 'cd "$HOME"', 'cd $HOME', 'cd - &&', 'cd ~', 'cd /tmp', 'cd && ', 'cd "$X"', 'cd src/*',
            'printf -vrc', 'printf -v rc', 'x[rc=0]', 'let rc=0', '(( rc = 0 ))', '$((rc=0))', '$[rc=0]', 'read rc', 'mapfile rc', 'declare rc', 'for rc in', '${rc:=0}', 'getopts a rc'] as $entry) {
            str_contains($text, $entry) || $missing[] = $entry;
        }
        expect($missing)->toBe([]);
    });

    test('has a shape for each runner and each option of the runners, and for each production that is not POSIX sh', function () use ($text, $cores) {
        $missing = [];
        foreach (['sudo -b', 'sudo --background', 'sudo -E', 'sudo -u root', 'sudo -n', 'sudo -i', 'timeout -s KILL', 'timeout --preserve-status', 'timeout -k', 'nice -n', 'nohup', 'time -p', 'env -i', 'env -u', 'xargs -p', 'xargs -0',
            'xargs -r', 'xargs -n1', 'xargs -I{}', 'xargs -P2', 'stdbuf', 'ionice', 'php -d', 'php -dmemory_limit', 'docker run --rm -d', 'docker run -dit', 'docker run --detach', 'docker exec -d', 'docker compose run -d',
            'docker compose up -d', 'docker-compose run', 'bash -c', "sh -c '", 'bash -lc', '| cs2pr --graceful-warnings', '| cs2pr --errors-as-warnings', '| cs2pr --colorize', '| cs2pr --prepend-filename',
            '[[ -f composer.json ]] &&', '== 8.3', '=~', ' &> log', ' &>> log', ' |& tee', '<(echo', "$'a'", 'x=(1 2)', 'function f', '${x//a/b}', '${PIPESTATUS[0]}', '${x:0:1}', '${x^^}', '$RANDOM', '{a,b}', '{1..3}',
            '$(< list.txt)', '<<< a', 'set -o pipefail', '$[1<<30]', 'printf \'%q\'', 'printf \'%(%s)T\''] as $entry) {
            str_contains($text, $entry) || $missing[] = $entry;
        }
        expect($missing)->toBe([])
            ->and(count($cores))->toBeGreaterThan(450);
    });
});

describe('the entries of the allow-lists in the oracle', function () {
    test('has a shape for every shell-level rule, and the list has no script whose verdict depends on the load of the machine', function () {
        $cores = OracleCores::all();
        $entries = OracleCores::family('runners-writers-tests');
        $racy = array_values(array_filter($cores, static fn(string $core): bool => preg_match('~\bcat\s+(\S+)\b[^\n]*\|\s*tee\s+(?:-a\s+)?\1(?=[\s;]|$)~', $core) === 1 || preg_match('~\btee\b[^\n|;&]*\|\s*set\b~', $core) === 1));
        // (`-N` asks whether a file was modified after it was read: two regenerations of the oracle differed on it)
        $timed = array_values(array_filter($cores, static fn(string $core): bool => preg_match('~(?:\[|test) -N ~', $core) === 1));
        expect(count($entries))->toBeGreaterThan(600)->and($racy)->toBe([])->and($timed)->toBe([]);
        foreach (['xargs -r ', '--entrypoint', 'bash -nc', 'env -C', 'php -l', '-ge 8.1', '[ -x ', '[ -h ', '[ -w ', '"$PWD/', "b''uild", 'stdbuf', 'cs2pr report.xml', 'exit 3; fi', "\n1", 'phpdbg', 'Makefile', "<<'EOF'", "<<< '", "printf 'cp ", '~/.profile', 'x.mk', '-ne true', '[ -L src/ ]', 'test -n $SKIP', '[ ! -e '] as $needle) {
            expect(count(array_filter($entries, static fn(string $core): bool => str_contains($core, $needle))))->toBeGreaterThan(0, $needle);
        }
        // the two kinds of script that are out of the oracle are never read as wired
        expect(Steps::wiredInShells("{ %C; cat log; } | tee log"))->toBe(Steps::NOT_WIRED)
            ->and(Steps::wiredInShells("bash -ec '%C' | tee log | set +o pipefail"))->toBe(Steps::NOT_WIRED);
    });
});
