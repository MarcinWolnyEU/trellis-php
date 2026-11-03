<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The programs a statement runs, for {@see CreditGrammar} (no upstream file; round 22). Three questions, each answered by inversion (what is not known to be
 * harmless counts):
 *
 * - {@see self::read()}: whether a statement that runs a check is one the grammar accepts ({@see GrammarCommands::checkStatement()}), and the words of it that
 *   name a program it runs (`sudo`, `php`, `vendor/bin/phpunit`). The script of a `sh -c '…'` is read by the grammar as a script of its own, with the options of
 *   its shell, and is accepted only when every check in it is credited there;
 * - {@see self::written()}: whether the script may have put another file in the place of one of those programs ({@see GrammarPaths::overwrites()}), or the check
 *   statement itself names its tool in an argument (`docker run -v "$PWD/stub":/app/vendor/bin/phpstan`, `php -d error_log=vendor/bin/phpunit`);
 * - {@see self::hidden()}: the kinds of check that a statement runs without the recognizer seeing it: a command that is not known to leave its arguments alone
 *   ({@see self::NOT_RUNNERS}) and has a check among them (`stdbuf -oL C`, `ionice -c3 C`, `flock lock C`, `setsid C`, `script -c 'C'`, `bash vendor/bin/phpstan`).
 *   Such a copy of the check may be masked in a way the grammar does not read (`stdbuf -oL C || true`), so its kind is not credited anywhere in the script.
 */
final class GrammarTools
{
    /**
     * The commands that never run one of their arguments as a program. Round 23 took `sed` (its `e` command runs one), `mysql` and `psql` (`system`, `\!`) off the
     * list; `tar`, `zip`, `install`, `apt-get`, `apt` and `wget` are on it only without an option that names a command ({@see GrammarFilters::execOption()}).
     */
    private const NOT_RUNNERS = 'echo printf true false : pwd type which ls cat head tail wc grep egrep fgrep diff cmp stat date test [ [[ cd exit export unset basename dirname sleep '
        . 'chmod chown chgrp mkdir rmdir rm cp mv ln touch tee install curl wget tar unzip zip gzip gunzip apt-get apt apk yum dnf brew pecl pip pip3 gem phive phpenv '
        . 'mysqladmin createdb docker-php-ext-install docker-php-ext-enable update-alternatives';
    /** The subcommands of a package manager and of `git` that are given names of packages, files and branches, and run none of them. */
    private const NAMING_RE = '~^(?:(?:composer|npm|yarn|pnpm)(?:\s+-\S+)*(?:\s+global)?\s+(?:require|remove|update|upgrade|install|i|add|ci|show|info|why|why-not|depends|prohibits|outdated|config|dump-autoload|dumpautoload|validate|self-update|selfupdate|clear-cache|clearcache|diagnose|licenses|audit|create-project|search|suggests|status|check-platform-reqs|bump|reinstall)'
        . '|git\s+(?:clone|add|commit|fetch|pull|push|checkout|status|log|diff|init|remote|tag|branch|merge|reset|describe|show|clean|stash|rev-parse|ls-files|mv|rm))(?=\s|$)~';
    /** The most words of one statement that are read as the start of a command. */
    private const MAX_STARTS = 8;

    /** The reason a check statement is not accepted, or `''` (read once for a text). */
    public static function verdict(GrammarState $s, string $text): string
    {
        return ($s->verdicts[$text] ??= self::read($s, $text))[0];
    }

    /** Whether a statement of the script may have written a program that an accepted check statement runs, or a file it reads what it runs from ({@see self::written()}). */
    public static function toolWritten(GrammarState $s, string $check): bool
    {
        [$why, $programs, $files] = $s->verdicts[$check] ??= self::read($s, $check);

        return $why === '' && self::written($s->paths(), $check, $programs, $files);
    }

    /**
     * The kinds of check a statement runs that the recognizer does not read in it ({@see self::hidden()}, read once for a text): they are not credited anywhere in
     * the script. A statement with more words that may start a command than are read puts the script outside the grammar.
     *
     * @return array<string, true>
     */
    public static function hiddenKinds(GrammarState $s, string $text): array
    {
        $kinds = $s->hidden[$text] ??= self::hidden($text) ?? ['' => true];
        isset($kinds['']) && $s->fail('starts:' . $text);

        return $kinds;
    }

    /**
     * The reason a check statement is not accepted, or `''`, the words of it that name a program it runs, and the files its runners read what they run from.
     *
     * @return array{0: string, 1: list<string>, 2: list<string>}
     */
    private static function read(GrammarState $s, string $text): array
    {
        return self::valueDrops($s->facts, $text) ? ['value', [], []] : self::accepted($s, $text);
    }

    /**
     * {@see self::read()} for a statement that no known value of a variable takes the check out of.
     *
     * @return array{0: string, 1: list<string>, 2: list<string>}
     */
    private static function accepted(GrammarState $s, string $text): array
    {
        $read = GrammarCommands::checkStatement($text, $s->facts);
        if (is_string($read)) {
            return [$read, [], []];
        }
        // the programs after the runners are read by the table; behind a command the environment names (`$PHP vendor/bin/phpunit`), behind a script runner
        // (`composer exec phpstan`) and inside the script of a `sh -c`, every word that may be a program counts as one
        $words = isset($read['script']) || str_starts_with($read['programs'][0] ?? '', '$') ? array_slice(GrammarCommands::words($text), 1) : [];
        if ($read['body'] !== null) {
            $script = GrammarWords::literal($read['body'][0]) ?? '';
            if ($s->script === null || !($s->script)($script, $read['body'][1])) {
                return ['body', [], []];
            }
            $words = preg_split('~[\s;&|()]+~', $script, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        $more = array_filter($words, static fn(string $word): bool => $word[0] !== '-' && (ShellWords::startsWithTool($word) || GrammarRunners::isRunner($word)));

        return ['', array_values(array_unique([...$read['programs'], ...$more])), $read['files']];
    }

    /**
     * Whether the words of a check statement, as the shell gives them to the tool, are no check (round 23): `vendor/bin/phpstan analyse $ARGS` under
     * `ARGS: --version`, or with `${{ matrix.args }}` and `args: ['--version']`, prints a version and checks nothing, and so does `phpstan analyse "--version"`,
     * where the recognizer reads the words as they are written. The statement is read again with its quotes removed, and with one variable at a time
     * replaced by each value the CI file or the script is known to give it.
     */
    private static function valueDrops(GrammarFacts $facts, string $text): bool
    {
        if (strpbrk($text, '$"\'') === false) {
            return false;
        }
        $kinds = Shell::recognizeChecks($text);
        foreach (self::spellings($facts, $text) as $spelling) {
            if (array_diff($kinds, Shell::recognizeChecks($spelling)) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * A check statement as the tool gets it: with the quotes of its words removed (a word that holds a blank keeps them), and with each variable or
     * expression replaced, one at a time, by each value that is known for it ({@see GrammarFacts::argumentsOf()}).
     *
     * @return list<string>
     */
    private static function spellings(GrammarFacts $facts, string $text): array
    {
        $words = [];
        foreach (ShellLexer::tokens($text) as $token) {
            $literal = GrammarWords::literal($token['text']);
            $words[] = $literal === null || preg_match('~\s~', $literal) === 1 ? $token['text'] : $literal;
        }
        $spellings = [implode(' ', $words)];
        preg_match_all('~"?(?:\$\{\{\s*([\w.-]+)\s*\}\}|\$\{?([A-Za-z_]\w*)\}?)"?~', $text, $found, PREG_SET_ORDER);
        foreach ($found as $m) {
            foreach ($facts->argumentsOf(($m[2] ?? '') === '' ? '{{' . ($m[1] ?? '') . '}}' : $m[2]) as $value) {
                $spellings[] = str_replace($m[0], $value, $text);
            }
        }

        return $spellings;
    }

    /**
     * Whether the script may have written one of the programs of a check statement, or the statement names one of them in another of its words.
     *
     * @param list<string> $programs
     * @param list<string> $files the manifest of a script runner (`Makefile`, `composer.json`): a file of the directory the statement runs in
     */
    public static function written(GrammarPaths $paths, string $check, array $programs, array $files): bool
    {
        foreach ($files as $file) {
            if ($paths->overwrites($file, true)) {
                return true;
            }
        }
        // (a command the environment names, `$PHP`, is not a file of the script)
        $programs = array_values(array_filter($programs, static fn(string $program): bool => preg_match('~^"?\$\{?\w+\}?"?$~', $program) !== 1));
        $tools = [];
        foreach ($programs as $program) {
            if ($paths->overwrites($program)) {
                return true;
            }
            $path = GrammarWords::path(GrammarWords::literal($program) ?? '');
            !str_contains($path, '/') || $tools[$path] = dirname($path);
        }

        $words = GrammarCommands::words($check);

        return $tools !== [] && ($paths->interpreterWritten() || self::namesOwnTool(array_diff($words, $programs), $tools) || self::mountsVendor($words));
    }

    /**
     * Whether a container of a check statement is given a mount at or under a `vendor` directory (round 24): `docker run -v "$PWD/stub":/app/vendor …`
     * and `--mount type=bind,source=stub,target=/app/vendor/phpstan` put other files where the tool, its package and the autoloader are looked for.
     * Round 22 refused a mount at the tool or at its directory only.
     *
     * @param list<string> $words
     */
    private static function mountsVendor(array $words): bool
    {
        foreach ($words as $i => $word) {
            $value = match (true) {
                preg_match('~^(?:-v|--volume|--mount)$~', $word) === 1 => $words[$i + 1] ?? '',
                preg_match('~^(?:--volume=|--mount=|-v(?=.))(.*)$~s', $word, $m) === 1 => $m[1],
                default => '',
            };
            if (preg_match('~(?:^|[/:=,"\x27])vendor(?:[/:,"\x27]|$)~', GrammarWords::literal($value) ?? $value) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a word of a check statement that is no program of it names one of its tools (`docker run -v "$PWD/stub":/app/vendor/bin/phpstan …`).
     *
     * @param array<array-key, string> $words
     * @param array<string, string> $tools path => directory
     */
    private static function namesOwnTool(array $words, array $tools): bool
    {
        foreach ($words as $word) {
            if (self::names(GrammarWords::literal($word), $tools)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a word names one of the tools or the directory it is in, in any directory.
     *
     * @param array<string, string> $tools path => directory
     */
    private static function names(?string $literal, array $tools): bool
    {
        foreach ($literal === null ? [] : GrammarPaths::candidates($literal) as $candidate) {
            $path = GrammarWords::path($candidate);
            foreach ($tools as $tool => $directory) {
                foreach ([$tool, $directory] as $target) {
                    if ($path === $target || str_ends_with($path, '/' . $target)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * The kinds of check a statement runs although the recognizer reads none in it: a check among the arguments of a command that may run them.
     *
     * @return array<string, true>|null `null` when the statement has more words that may start a command than are read
     */
    public static function hidden(string $text): ?array
    {
        $words = GrammarCommands::parts($text)[1];
        $words = array_slice($words, GrammarRunners::programIndex($words));
        if (count($words) < 2 || (isset(self::notRunners()[$words[0]]) && !GrammarFilters::execOption($words)) || preg_match(self::NAMING_RE, implode(' ', $words)) === 1) {
            return [];
        }
        $kinds = [];
        $starts = 0;
        foreach (array_slice($words, 1, null, true) as $i => $word) {
            $command = self::commandAt($words, $i);
            if ($command === null) {
                continue;
            }
            if (++$starts > self::MAX_STARTS) {
                return null;
            }
            $kinds += array_fill_keys(GrammarState::invoked($command), true);
        }

        return $kinds;
    }

    /**
     * The command a word of a statement may start: the script in it when it is several words (`script -c 'phpstan analyse'`), or the words from it on when it
     * names a tool (`stdbuf -oL phpstan analyse`); `null` for any other word, and for a URL.
     *
     * @param array<int, string> $words
     */
    private static function commandAt(array $words, int $i): ?string
    {
        $literal = GrammarWords::literal($words[$i]) ?? trim($words[$i], '"\'');
        if (str_contains($literal, '://')) {
            return null;
        }
        if (preg_match('~\s~', $literal) === 1) {
            return $literal;
        }

        return ShellWords::startsWithTool($literal) ? implode(' ', array_slice($words, $i)) : null;
    }

    /** @return array<string, int> */
    private static function notRunners(): array
    {
        static $set = null;

        return $set ??= array_flip(explode(' ', self::NOT_RUNNERS));
    }
}
