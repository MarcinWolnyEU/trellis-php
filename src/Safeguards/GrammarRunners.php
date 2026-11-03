<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The runners a check statement may start with, and the exact arguments each of them may have (no upstream file; round 21, made exact in round 22): `timeout 60 C`,
 * `sudo -E C`, `docker run --rm -v "$PWD":/app image C`, `composer run-script lint`. A runner passes on the status of the command it runs, but only in the forms
 * of {@see self::TABLE}. Round 21 listed the options and let their values and the other words be anything, and the holes were inside the entries: `xargs -r`
 * and `xargs -I{}` run nothing when the input is empty, `docker run --entrypoint=X` never runs the command, `bash -n -c` and `bash -o noexec -c` only parse it,
 * `env -C dir` runs it elsewhere, `make MAKEFLAGS=-n` and `make SHELL=/bin/true` run nothing. So every entry is now a grammar: the options by name and arity, the
 * values that are checked ({@see self::VALUES}), the words a runner may have of its own (one duration for `timeout`, assignments of ordinary variables for
 * `env` and `sudo`), and nothing else. A statement in any other form is not a check statement of the grammar (the check is masked, and reads `configured`).
 *
 * A row of the table is `names|options with a value|options without one|kind`: `prefix` runners are followed by the command they run, `script` runners by a script
 * name and plain arguments, `docker` by `run`/`exec` (and `compose`), an image or a container, and then the command. `sh`, `bash` or `dash` with `-c` after a
 * runner runs the script in the next word, which must be the last one; the options are `-e`, `-u`, `-x`, `-l` (and `-o` of `errexit`, `pipefail`, `nounset`,
 * `xtrace`), and the script is given back for the grammar to read ({@see self::read()}).
 *
 * Round 23 ran the script runners in the real tools (`tests/Safeguards/Fixtures/real-tools/runner-tools.tsv`). Gone from the table: `npx` and `npm` (`npx
 * <path>` and `npm exec <path>` take the word for a package of the registry and never run the program of the checkout), `ddev` and `lando` (not verified:
 * they were not run in the real tools, the oracle has no stub of them, so its seven cores of `ddev` and `lando` in `tests/Safeguards/Fixtures/bash-oracle/cores/filtered-content.txt` only pin that the reading
 * does not credit them, and no corpus repository uses them). `yarn` is a runner of a command only as `yarn exec`. `composer exec`, `pnpm exec` and `pnpm <command>` run the command and
 * pass its status on; `pnpm --filter <name>` with a name that matches no package runs nothing and passes, and stays because a named repository needs it.
 */
final class GrammarRunners
{
    /** The runners, one row each. */
    private const TABLE = <<<'TABLE'
        sudo|-u -g|-E -H -n --preserve-env|prefix
        env|-u|-i|prefix
        timeout|-s -k --signal --kill-after|--preserve-status --foreground -v --verbose|prefix
        nice|-n --adjustment||prefix
        nohup|||prefix
        time||-p|prefix
        xargs|-n -P --max-args --max-procs|-0 --null -t --verbose|prefix
        php|-d -c|-n -q -f -l --syntax-check|prefix
        docker podman docker-compose|||docker
        composer|--timeout|-n --no-interaction --ansi --no-ansi -q --quiet -v -vv -vvv --no-dev --no-plugins|script
        yarn||--silent -s|script
        pnpm|--filter|--silent|script
        make|-j|-k -s -B --no-print-directory|script
        TABLE;
    private const FLAGS_DOCKER = '--rm -i -t -it -ti -T --init --privileged --no-deps --service-ports -q --quiet --interactive --tty --no-TTY';
    private const ARGS_DOCKER = '-v --volume -w --workdir -e --env -u --user --name --network --net --platform --env-file -p --publish -h --hostname --label -l --add-host -m --memory --cpus --tmpfs --mount --volumes-from --pull';
    /** The options of `docker`, `podman` and `docker-compose` that come before the subcommand (`docker compose -f file run`). */
    private const GLOBAL_ARGS = '-f --file -p --project-name --project-directory --profile --env-file --context -H --host';
    private const SHELLS = ['sh' => 1, 'bash' => 1, 'dash' => 1];
    /** The names `-o` takes in front of a `-c` script: `pipefail` is bash's (an older dash stops at it and runs nothing). */
    private const SHELL_O = ['sh' => ['errexit', 'nounset', 'xtrace'], 'bash' => ['errexit', 'pipefail', 'nounset', 'xtrace'], 'dash' => ['errexit', 'nounset', 'xtrace']];
    private const INTEGER = '~^\d{1,6}$~';
    /** The settings `php -d` may change: none of them makes PHP run another file, or none. */
    public const PHP_INI = '#^(?:memory_limit|max_execution_time|error_reporting|display_errors|display_startup_errors|log_errors|date\.timezone|zend\.assertions|zend\.enable_gc|assert\.exception|short_open_tag|phar\.readonly|apc\.enable_cli|xdebug\.mode|xdebug\.start_with_request|pcov\.enabled|pcov\.directory|opcache\.enable_cli|opcache\.jit|opcache\.jit_buffer_size)(?:=[\w.,:|&~^ /-]*)?$#';
    /** The values that are checked, by runner kind or name and option. */
    private const VALUES = [
        'timeout' => ['-s' => '~^[A-Z0-9]{1,8}$~', '--signal' => '~^[A-Z0-9]{1,8}$~', '-k' => self::DURATION, '--kill-after' => self::DURATION],
        'nice' => ['-n' => '~^-?\d{1,2}$~', '--adjustment' => '~^-?\d{1,2}$~'],
        'xargs' => ['-n' => self::INTEGER, '-P' => self::INTEGER, '--max-args' => self::INTEGER, '--max-procs' => self::INTEGER],
        'php' => ['-d' => self::PHP_INI, '-c' => self::FILE],
        'make' => ['-j' => self::INTEGER],
        // one package by its name: a pattern (`*`, `...`, `!`, `{dir}`, `[since]`) may select none, and `pnpm` then runs nothing and passes
        'pnpm' => ['--filter' => '~^@?[\w.-]+(?:/[\w.-]+)?$~'],
        'docker' => ['-e' => self::ASSIGNMENT, '--env' => self::ASSIGNMENT],
    ];
    private const DURATION = '~^\d{1,6}(?:\.\d{1,3})?[smhd]?$~';
    /** A marker: the value is a file of the checkout that the runner reads its settings from (`php -c tests/php.ini`): a script that writes it decides what runs. */
    private const FILE = 'file';
    /** A marker: the value is `NAME` or `NAME=value` of a variable that does not change how a shell or a tool runs ({@see GrammarNames::ordinaryAssignment()}). */
    private const ASSIGNMENT = 'assignment';
    /** The file a script runner takes its scripts from, in the directory it runs in: a script that writes it decides what the runner runs. */
    private const MANIFESTS = ['make' => ['Makefile', 'makefile', 'GNUmakefile'], 'composer' => ['composer.json'], 'yarn' => ['package.json'], 'pnpm' => ['package.json']];
    /**
     * The word a script runner must have in front of the command it is given (round 23, from the real tools: `yarn <word>` and `yarn run <word>` look for a
     * script of `package.json` or a program of `node_modules/.bin` of that name, and fail on a path of the checkout; `yarn exec` runs the command).
     */
    private const SUBCOMMANDS = ['yarn' => 'exec'];
    /** A word a script runner is given besides its options: the name of a script or a target, or an argument of the script; no `NAME=value` (`make MAKEFLAGS=-n`, `make SHELL=/bin/true`). */
    private const SCRIPT_WORD = '~^[\w.@:/+-][\w.@:/+,-]*$~';

    /**
     * The runners by name.
     *
     * @return array<string, array{0: array<string, int>, 1: array<string, int>, 2: string}> the options with a value, the options without one, the kind
     */
    private static function specs(): array
    {
        static $specs = null;
        if ($specs === null) {
            $specs = [];
            foreach (explode("\n", self::TABLE) as $row) {
                [$names, $args, $flags, $kind] = explode('|', trim($row));
                foreach (explode(' ', $names) as $name) {
                    $specs[$name] = [self::set($args), self::set($flags), $kind];
                }
            }
        }

        return $specs;
    }

    /** @return array<string, int> the words of a space-separated list as a set */
    private static function set(string $words): array
    {
        return array_flip(array_filter(explode(' ', $words)));
    }

    /**
     * Read the words of a check statement: runners in their exact forms and then a tool. `null` when they are not that.
     *
     * @param list<string> $words the command word and its arguments
     * @param bool $environment the command word is a variable the environment names (`$PHP`), which runs what follows it
     * @return array{programs: list<string>, body: array{0: string, 1: list<string>}|null, files: list<string>, script?: bool}|null the words that name a program
     *         the statement runs, the script of a `sh -c` with the options of its shell, the files a runner reads what it runs from (the manifest of a script
     *         runner, the `-c` of `php`), and whether the statement ends in a script runner
     */
    public static function read(array $words, bool $environment): ?array
    {
        $specs = self::specs();
        $programs = [];
        $files = [];
        for ($i = 0, $n = count($words); $i < $n; $i++) {
            $name = self::name($words[$i]);
            $programs[] = $words[$i];
            if (!isset($specs[$name])) {
                return self::lastWord($name, $words, $i, $environment, $programs, $files);
            }
            $next = self::skip($name, $specs[$name], $words, $i + 1, $files);
            if ($next < 0) {
                return null;
            }
            if (self::ends($specs[$name][2], $name, $words, $next)) {
                return ['programs' => $programs, 'body' => null, 'files' => [...$files, ...(self::MANIFESTS[$name] ?? [])], 'script' => $specs[$name][2] === 'script'];
            }
            $i = $next - 1;
        }

        return null;
    }

    /**
     * The word after the runners: a shell with `-c` (after a runner: `docker run img bash -c '…'` and `sudo bash -c '…'` pass on the status of the script; a
     * statement that starts with the shell is not a runner of a check), a tool, or a command the environment names in front of the statement.
     *
     * @param list<string> $words
     * @param list<string> $programs
     * @param list<string> $files
     * @return array{programs: list<string>, body: array{0: string, 1: list<string>}|null, files: list<string>}|null
     */
    private static function lastWord(string $name, array $words, int $i, bool $environment, array $programs, array $files): ?array
    {
        if (isset(self::SHELLS[$name])) {
            $body = $i > 0 ? self::shellScript($name, $words, $i + 1) : null;

            return $body === null ? null : ['programs' => $programs, 'body' => [$body[0], [$name, ...$body[1]]], 'files' => $files];
        }

        return ShellWords::startsWithTool($words[$i]) || ($i === 0 && $environment) ? ['programs' => $programs, 'body' => null, 'files' => $files] : null;
    }

    /**
     * The index of the program a statement runs after its runners (`sudo cp a b`: 1; `php vendor/bin/phpunit --version`: 1; `cp a b`: 0), for {@see GrammarPaths}:
     * the words up to it run, and the words after it are what that program is given. A runner in a form that is not listed ends the walk where it stands.
     *
     * @param list<string> $words
     */
    public static function programIndex(array $words): int
    {
        $specs = self::specs();
        for ($i = 0, $n = count($words); $i < $n; $i++) {
            $name = self::name($words[$i]);
            if (!isset($specs[$name]) || $specs[$name][2] !== 'prefix' || $name === 'xargs') {
                return $i;
            }
            $files = [];
            $next = self::skip($name, $specs[$name], $words, $i + 1, $files);
            if ($next < 0 || $next >= $n) {
                return $i;
            }
            $i = $next - 1;
        }

        return 0;
    }

    /**
     * Whether the walk ends at this runner: a script runner is followed by the name of a script and its arguments, and `php -l file` lints the file (`php` is the tool).
     *
     * @param list<string> $words
     */
    private static function ends(string $kind, string $name, array $words, int $next): bool
    {
        return $kind === 'script' || ($name === 'php' && array_intersect(['-l', '--syntax-check'], array_slice($words, 0, $next)) !== []);
    }

    /** Whether the word names a runner (`php`, `composer`, `timeout`, …) and not a tool. */
    public static function isRunner(string $word): bool
    {
        return isset(self::specs()[self::name($word)]);
    }

    /**
     * `bash -c 'script'` (in a container, under `sudo`, …): the shell exits with the status of the script, which the grammar reads as a script of its own. The
     * options are the few that run it as it is written (`-e`, `-u`, `-x`, `-l` and `-c` in any bundle; `-o` of `errexit`, `nounset`, `xtrace`, and of `pipefail` for bash;
     * `--login`, `--norc`, `--noprofile`): `-n` and `-o noexec` only parse it, and any other letter is not read. The script is the word after them, and the last word.
     * The long options are bash's, in front of every short one: dash stops at any of them, busybox ash at two of the three, and bash at one that follows a short
     * option, each without running the script (round 23).
     *
     * @param list<string> $words
     * @return array{0: string, 1: list<string>}|null the script as it is written (a word, with its quotes) and the options of the shell
     */
    private static function shellScript(string $name, array $words, int $i): ?array
    {
        $c = false;
        $options = [];
        for ($i = self::afterLongOptions($name, $words, $i), $n = count($words); $i < $n; $i++) {
            $word = $words[$i];
            if ($word === '-o' && in_array($words[$i + 1] ?? '', self::SHELL_O[$name], true)) {
                $options[] = $words[++$i];
            } elseif (preg_match('~^-[euxlc]+$~', $word) === 1) {
                $c = $c || str_contains($word, 'c');
                $options[] = $word;
            } else {
                return $c && $i === $n - 1 ? [$word, $options] : null;
            }
        }

        return null;
    }

    /**
     * The index after the long options a shell is given in front of the others: none but for bash.
     *
     * @param list<string> $words
     */
    private static function afterLongOptions(string $name, array $words, int $i): int
    {
        while ($name === 'bash' && preg_match('~^--(?:login|norc|noprofile)$~', $words[$i] ?? '') === 1) {
            $i++;
        }

        return $i;
    }

    /** The name of a command word: lower case, without its directory and extension, `php8.3` as `php`. */
    private static function name(string $word): string
    {
        return (string) preg_replace(['~^.*[/\\\\]~', '~\.(?:phar|exe|bat|cmd)$~', '~^(php)[\d.]+$~'], ['', '', '$1'], strtolower($word));
    }

    /**
     * Read the arguments of a runner from `$i` on and give the index of the command that follows them (the end of the words for a script runner, whose arguments
     * are all its own), or -1 for a word that is not in its grammar.
     *
     * @param array{0: array<string, int>, 1: array<string, int>, 2: string} $spec
     * @param list<string> $words
     * @param list<string> $files the files the options name ({@see self::FILE}) are added
     */
    private static function skip(string $name, array $spec, array $words, int $i, array &$files): int
    {
        return match ($spec[2]) {
            'docker' => self::docker($words, $i),
            'script' => self::scriptWords($name, $spec, $words, $i, $files),
            default => self::prefixWords($name, $spec, $words, $i, $files),
        };
    }

    /**
     * The words of a script runner: its options, a script name and plain arguments; what follows a `--` is given to the script. The end of the words, or -1.
     *
     * @param array{0: array<string, int>, 1: array<string, int>, 2: string} $spec
     * @param list<string> $words
     * @param list<string> $files
     */
    private static function scriptWords(string $name, array $spec, array $words, int $i, array &$files): int
    {
        if (isset(self::SUBCOMMANDS[$name]) && self::firstPlain($words, $i) !== self::SUBCOMMANDS[$name]) {
            return -1;
        }
        for ($n = count($words); $i < $n && $words[$i] !== '--'; $i++) {
            $i = self::isOption($words[$i]) ? self::optionAt($name, $spec, $words, $i, $files) : (preg_match(self::SCRIPT_WORD, $words[$i]) === 1 ? $i : -1);
            if ($i < 0) {
                return -1;
            }
        }

        return $n;
    }

    /**
     * The first word from `$i` on that is no option, or `null`.
     *
     * @param list<string> $words
     */
    private static function firstPlain(array $words, int $i): ?string
    {
        for ($n = count($words); $i < $n; $i++) {
            if (!self::isOption($words[$i])) {
                return $words[$i];
            }
        }

        return null;
    }

    /**
     * The words of a prefix runner: its options and the words of its own ({@see self::own()}), then the command. The index of the command, or -1: a word that is
     * not in the grammar, a `--`, `timeout` without its duration, or no command at all (but `xargs php -l`: the files to lint are what `xargs` adds).
     *
     * @param array{0: array<string, int>, 1: array<string, int>, 2: string} $spec
     * @param list<string> $words
     * @param list<string> $files
     */
    private static function prefixWords(string $name, array $spec, array $words, int $i, array &$files): int
    {
        $own = 0;
        for ($n = count($words); $i < $n && $words[$i] !== '--'; $i++) {
            if (!self::isOption($words[$i])) {
                if (self::own($name, $words[$i], $own++)) {
                    continue;
                }

                return $name === 'timeout' && $own === 1 ? -1 : $i;
            }
            $i = self::optionAt($name, $spec, $words, $i, $files);
            if ($i < 0) {
                return -1;
            }
        }

        return $i >= $n && self::ends('prefix', $name, $words, $n) ? $n : -1;
    }

    /**
     * The option of a runner at `$i` ({@see self::option()}, with the options and the value rules of its row).
     *
     * @param array{0: array<string, int>, 1: array<string, int>, 2: string} $spec
     * @param list<string> $words
     * @param list<string> $files
     */
    private static function optionAt(string $name, array $spec, array $words, int $i, array &$files): int
    {
        return self::option($words[$i], $words[$i + 1] ?? null, $spec[0], $spec[1], $i, self::VALUES[$name] ?? [], $files);
    }

    private static function isOption(string $word): bool
    {
        return str_starts_with($word, '-') && $word !== '-';
    }

    /**
     * Whether a word of a prefix runner is its own argument and not the command: the one duration of `timeout`, which comes first, or an assignment of an ordinary
     * variable for `env` and `sudo` (`env A=1 C`).
     *
     * @param int $seen how many such words came before
     */
    private static function own(string $name, string $word, int $seen): bool
    {
        if ($name === 'timeout') {
            return $seen === 0 && preg_match(self::DURATION, $word) === 1;
        }

        return ($name === 'env' || $name === 'sudo') && GrammarNames::ordinaryAssignment($word);
    }

    /**
     * The index of the last word the option at `$i` takes (its value is the next word unless it is attached), or -1 when the option is not listed, has no value, or
     * has one that is not allowed.
     *
     * @param array<string, int> $args
     * @param array<string, int> $flags
     * @param array<string, string> $values the values that are checked, by option
     * @param list<string> $files the value of an option that names a file ({@see self::FILE}) is added
     */
    private static function option(string $word, ?string $next, array $args, array $flags, int $i, array $values, array &$files = []): int
    {
        if (isset($flags[$word])) {
            return $i;
        }
        [$head, $value, $last] = self::optionParts($word, $next, $args, $i);
        if (!isset($args[$head]) || $value === null) {
            return -1;
        }
        $value = trim($value, '"\'');
        $rule = $values[$head] ?? null;
        if ($rule === self::FILE) {
            $files[] = $value;
        }

        return self::valueAllowed($rule, $value) ? $last : -1;
    }

    /**
     * An option as its name, its value and the index of the last word it takes: `--name=value` and `-nvalue` hold the value, any other form takes the next word.
     *
     * @param array<string, int> $args
     * @return array{0: string, 1: string|null, 2: int}
     */
    private static function optionParts(string $word, ?string $next, array $args, int $i): array
    {
        if (str_starts_with($word, '--')) {
            $at = strpos($word, '=');

            return $at === false ? [$word, $next, $i + 1] : [substr($word, 0, $at), substr($word, $at + 1), $i];
        }

        return !isset($args[$word]) && preg_match('~^(-[A-Za-z])(.+)$~s', $word, $m) === 1 ? [$m[1], $m[2], $i] : [$word, $next, $i + 1];
    }

    /** Whether the value of an option is one its rule allows ({@see self::VALUES}): a file of the checkout, an ordinary assignment, or a match of the pattern. */
    private static function valueAllowed(?string $rule, string $value): bool
    {
        return match ($rule) {
            null => true,
            self::FILE => preg_match('~^[\w./-]+$~', $value) === 1,
            self::ASSIGNMENT => GrammarNames::ordinaryAssignment($value, true),
            default => preg_match($rule, $value) === 1,
        };
    }

    /**
     * `docker [options] [compose] run|exec [options] IMAGE command`: the index of the command, or -1 when an option is not listed or the subcommand is not
     * `run` or `exec` (`docker run -d` and `docker compose up` do not pass the status on; `--entrypoint` runs another program than the command).
     *
     * @param list<string> $words
     */
    private static function docker(array $words, int $i): int
    {
        $global = self::set(self::GLOBAL_ARGS);
        for ($pass = 0; $pass < 2; $pass++) {
            while (self::isOption($words[$i] ?? '')) {
                $i = self::option($words[$i], $words[$i + 1] ?? null, $global, [], $i, []) + 1;
                if ($i <= 0) {
                    return -1;
                }
            }
            if (($words[$i] ?? '') !== 'compose') {
                break;
            }
            $i++;
        }

        return in_array($words[$i] ?? '', ['run', 'exec'], true) ? self::dockerImage($words, $i + 1) : -1;
    }

    /**
     * The options of `run` or `exec` from `$i` on, and the image or container after them; the index of the command that follows it.
     *
     * @param list<string> $words
     */
    private static function dockerImage(array $words, int $i): int
    {
        $args = self::set(self::ARGS_DOCKER);
        $flags = self::set(self::FLAGS_DOCKER);
        for ($n = count($words); $i < $n; $i++) {
            if (!str_starts_with($words[$i], '-')) {
                return $i + 1 < $n ? $i + 1 : -1;
            }
            $i = self::option($words[$i], $words[$i + 1] ?? null, $args, $flags, $i, self::VALUES['docker']);
            if ($i < 0) {
                return -1;
            }
        }

        return -1;
    }
}
