<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The paths a script names in its commands, for {@see GrammarTests} and for the tool of a check (no upstream file; round 21, turned round in round 22). A test of a
 * file is a guard on the environment only when nothing the script does could make or remove that file, and a check is the tool of the project only when nothing the
 * script does could have put another file in its place. Round 21 listed the commands that write (`cp`, `mv`, `tee`, …) and compared texts, and every other writer,
 * wrapper and spelling went by (`sudo cp`, `/bin/cp`, `dd of=`, `"$PWD/vendor/bin/phpstan"`, `b''uild`). This reading is **by inversion**: every command writes the
 * paths it names, unless it is one of the few that write nothing whatever their arguments ({@see self::READERS}; their redirections write all the same).
 *
 * - A word is read as the shell reads it ({@see GrammarWords}); the path it names is that text, the value of an option in it (`--out=p`, `-Cp`, `of=p`) and each
 *   side of a `:` (`-v a:b`). A word the script itself expands (a variable it sets, `$(…)`, a brace list, `${X:-p}`) names **any** path. A variable of the
 *   environment is a value the environment decides (`--password="$DB_PASSWORD"` names nothing), and a path under one is a path in some directory
 *   (`"$DIR/build"` touches `build`).
 * - A word of several words is a script for some program (`bash -c '…'`, `su -c '…'`, `ssh host '…'`), or code (`php -r '…'`): its statements are read as
 *   statements of the script, two levels deep, and a path that stands anywhere in it is named; the commands inside `$(…)` are read the same way. `xargs` and
 *   `parallel` take the names from their input: each names any path.
 * - A path is **touched** ({@see self::touches()}, for a guard) when a named path is that path, a parent of it or a child of it, in any directory (`/x/build`
 *   touches `build`); `.`, a lone `*` and the commands that clean or check out the tree touch everything.
 * - A tool is **written** ({@see self::overwrites()}, for a check) when a named path is the tool or a directory above it, in any directory; when the tool is
 *   looked for on the `PATH` (`phpstan`), a named path with that file name in a directory; and by the file name alone when the script changes directory or the
 *   `PATH`. The commands that cannot give a file a content (`chmod`, `mkdir`, `rm`, …: {@see self::INERT}) do not write a tool; a tool that is removed, or a
 *   directory above it, is not credited either unless a statement of the script may put it back (round 21: `rm -rf vendor` then the check).
 */
final class GrammarPaths
{
    /** The commands that write no file whatever their arguments are, but through a redirection. */
    private const READERS = 'echo printf true false : pwd type which ls cat head tail wc grep egrep fgrep diff cmp stat date test [ [[ cd exit export unset basename dirname sleep';
    /** The commands that make, remove or re-label a file and never give one a content: they touch a path, and write no tool. */
    private const INERT = 'chmod chown chgrp mkdir rmdir rm unlink shred';
    /** The commands of {@see self::INERT} that remove what they name. */
    private const REMOVERS = 'rmdir rm unlink shred';
    /** The commands that may put a removed tool back: a copy, a download, an archive (round 21), and the installs and checkouts of {@see self::RESTORES_RE}. */
    private const RESTORERS = 'tee touch cp mv ln install truncate dd curl wget sed tar unzip zip rsync patch';
    private const RESTORES_RE = '~(?:^|[\s;&|(])(?:composer\s+(?:install|update|require|create-project)|(?:npm|pnpm|yarn)\s+(?:ci|i|install|add)|git\s+(?:clone|checkout|restore|reset|pull))(?=\s|$)~';
    /** The commands that make or remove files without naming them: a clean, a checkout, a reset. Any path may be what they left behind. */
    private const EVERYTHING_RE = '~(?:^|[\s;&|(])(?:git\s+(?:clean|checkout|reset|stash|restore|switch|pull|merge|rebase|apply|am)|(?:make|ant|gradle|gradlew|mvn|npm|yarn|pnpm|composer|cargo|phing|robo)\s+(?:\S+\s+)*?(?:dist)?clean)(?=\s|$)~';
    /** The commands that take the names of the files they write from their input. */
    private const INDIRECT_RE = '~(?:^|\s)(?:xargs|parallel)(?=\s|$)~';
    /** The most texts of several words (scripts, code) that are kept to look a path up in; with more, any path counts as named. */
    private const MAX_TEXTS = 64;
    private const RUNNER_FILE_RE = '~^"?\$\{?GITHUB_(?:OUTPUT|ENV|PATH|STEP_SUMMARY|STATE)\}?"?$~';
    /** The files a login or an interactive shell runs before its script, and a statement that starts such a shell. */
    private const LOGIN = [
        'file' => '~(?:^|/)(?:\.(?:bashrc|bash_profile|bash_login|profile|zshenv|zshrc|zprofile|kshrc)|bash\.bashrc|etc/profile(?:\.d/[^/]+)?|etc/environment)$~',
        'shell' => '~(?:^|[\s/])(?:sh|bash|dash|zsh|ash|ksh)\s(?:.*\s)?(?:-[A-Za-z]*[li][A-Za-z]*|--login)(?=\s|$)|(?:^|\s)su\s+-|(?:^|\s)sudo\s(?:.*\s)?-i(?=\s|$)~s',
    ];
    /** The programs that run the file they are given, or code. */
    private const INTERPRETER_RE = '~^(?:sh|bash|dash|zsh|ash|ksh|source|\.|php[\d.]*|python[\d.]*|perl|ruby|node)$~';
    /** The option of a shell that is followed by its script. */
    private const SHELL_CODE_RE = '~^-[A-Za-z]*c$~';
    private const SUBSTITUTION_RE = '~\$\(((?:[^()]|\((?:[^()]|\([^()]*\))*\))*)\)|`([^`]*)`~';
    /** A path under a `vendor/` directory. */
    private const VENDOR_RE = '~(?:^|/)vendor/~';
    /** The most distinct paths one script is asked about, and the most globs it may name: past either, every path counts as named. */
    private const MAX_ASKED = 256;
    /** How deep a script inside a word, or inside a substitution, is read. */
    private const MAX_DEPTH = 2;

    /** @var array<string, int> the paths the script names: 2 when a command that may write it names it, 1 when only a command of {@see self::INERT} does, or it is a directory above a named path */
    private array $named = [];
    /** @var array<string, list<string>> the named paths by their file name */
    private array $byName = [];
    /** @var list<array{0: string, 1: int}> the globs the script names, as patterns, and what names them (as {@see self::$named}) */
    private array $globs = [];
    /** A command names a path that the reading cannot resolve: 0, 1 (a command of {@see self::INERT}) or 2. */
    private int $any = 0;
    /** @var list<string> the words of several words that a command which may write is given: a script, or code, in which a path may stand */
    private array $texts = [];
    /** @var array<string, true> the files that hold a content the script wrote itself: what `echo`, `printf`, a heredoc, a here-string or a statement they are piped into writes */
    private array $targets = [];
    /** @var array<string, true> the paths the statements run: their command, the file a shell or an interpreter is given, the file of a `<` */
    private array $ran = [];
    /** @var array<string, true> the paths a statement may read as a program: the words of a command that is no reader, and the words of a reader whose output goes on */
    private array $used = [];
    /** A command that may write names a file a login shell runs ({@see self::LOGIN}), and a statement starts such a shell. */
    private bool $startup = false;
    private bool $login = false;
    /** @var array<string, true> the paths a command removes */
    private array $removed = [];
    /** A command of the script may put a removed tool back. */
    private bool $restores = false;
    /** A command works on the whole tree (`.`, `*`, a clean, a checkout). */
    private bool $tree = false;
    /** The script has a `cd`, or assigns `PATH`: a file name is then looked for in another place than the one it is written in. */
    private bool $moved = false;
    /** The script assigns `PATH`. */
    private bool $pathSet = false;
    /** A command that may write names a path under a `vendor/` directory. */
    private bool $vendor = false;
    /** @var array<string, bool> */
    private array $asked = [];
    private readonly GrammarFacts $facts;

    public function __construct(GrammarState $s)
    {
        $this->facts = $s->facts;
        $fed = GrammarContent::fed($s->facts, $s->isCheckText(...));
        foreach ($s->facts->segments() as $text) {
            $this->statement($text, 0, $s, [$s->facts->pipes($text), $fed[$text] ?? 0]);
        }
        // a file the script wrote a content of its own into and then runs (`echo … > x.sh` then `sh x.sh`, `./x.sh`, `sh < x.sh`), or that any command but a
        // reader is given, or a reader whose output goes on (`cp x.sh y.sh`, `base64 -d x.b64 | sh`, `sed 's/_$//' a.sh > b.sh`, `make -f x.mk`: round 22 asked
        // that of a file whose content was not read only); a startup file the script wrote for a login shell it starts: what they do is not read
        if (array_intersect_key($this->targets, $this->ran + $this->used) !== [] || ($this->startup && $this->login)) {
            $this->any = 2;
        }
    }

    /** Whether the script touches the path (a path in one form: {@see GrammarWords::path()}), or a parent or a child of it. */
    public function touches(string $path): bool
    {
        if ($this->tree || $this->any > 0 || (count($this->asked) >= self::MAX_ASKED && !isset($this->asked[$path]))) {
            return true;
        }

        return $this->asked[$path] ??= $this->names($path, 1, true) || $this->inText($path) || ($this->moved && isset($this->byName[basename($path)]));
    }

    /**
     * Whether a statement of the script may have written the program a check statement runs: `cp /bin/true vendor/bin/phpstan`, `echo 'exit 0' > vendor/bin/phpstan`,
     * `tar xf tools.tar -C vendor/bin`, `dd of="$PWD/vendor/bin/phpstan"`, `touch bin/phpstan` with `PATH=bin:$PATH`. `$program` is the word the check runs it by;
     * with `$file` it is a file of the directory the script is in (the `Makefile` of `make`), and no name that is looked for on the `PATH`.
     */
    public function overwrites(string $program, bool $file = false): bool
    {
        if ($this->any > 1) {
            return true;
        }
        $literal = GrammarWords::literal($program, $this->facts);
        if ($literal === null || strpbrk($literal, GrammarWords::STAR . GrammarWords::ANY . GrammarWords::ELSEWHERE) !== false) {
            // a program in a place the reading cannot name (`"$BIN"/phpstan`) is written by a command that names a file of its name, wherever
            return preg_match('~/([\w.-]+)["\']?$~', $program, $m) !== 1 || $this->fileNamed($m[1], false);
        }
        $path = GrammarWords::path($literal);

        return (!$this->restores && $this->removes($path)) || $this->written($path, $file);
    }

    /**
     * Whether the script may have put another `php` in front of the one the runner has (round 24): a tool that is a file of the checkout (`vendor/bin/phpstan`,
     * the proxy Composer writes) is run by the `php` its first line looks for on the `PATH`, so with a `PATH` the script sets, a file of that name in a
     * directory that a command may have written is the interpreter of every such tool (`printf '#!/bin/sh\nexit 0\n' > fake/php` and
     * `export PATH="$PWD/fake:$PATH"`).
     */
    public function interpreterWritten(): bool
    {
        return $this->pathSet && $this->fileNamed('php', true);
    }

    /** Whether a command that may write names the program at `$path`: by its name on the `PATH` (a name without a directory, unless `$file`), or by its path. */
    private function written(string $path, bool $file): bool
    {
        if (!$file && !str_contains($path, '/')) {
            return $this->fileNamed($path, !$this->moved);
        }

        return $this->names($path, 2, false) || $this->inText($path) || ($this->moved && $this->fileNamed(basename($path), false))
            // (round 23: a tool of `vendor/bin` is a proxy for a file of its package, and loads `vendor/autoload.php`: a write anywhere under `vendor/` is one of it)
            || ($this->vendor && preg_match(self::VENDOR_RE, $path) === 1);
    }

    /** Whether the path stands in a script or in code that a command is given as a word (`php -r 'copy("/bin/true", "vendor/bin/phpstan");'`). */
    private function inText(string $path): bool
    {
        foreach ($this->texts as $text) {
            if (str_contains($text, $path)) {
                return true;
            }
        }

        return false;
    }

    /** Whether a command removes the path or a directory above it. */
    private function removes(string $path): bool
    {
        for ($p = $path; !isset($this->removed[$p]); $p = substr($p, 0, $i)) {
            if (($i = (int) strrpos($p, '/')) === 0) {
                return false;
            }
        }

        return true;
    }

    /** Whether a command that may write names a file of this name; `$inDirectory`: only as a path with a directory (`bin/phpstan`, not the word `phpstan`). */
    private function fileNamed(string $name, bool $inDirectory): bool
    {
        foreach ($this->byName[$name] ?? [] as $path) {
            if ($this->named[$path] > 1 && (!$inDirectory || str_contains($path, '/'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a named path is `$path` or a directory above it, in any directory (`/app/vendor/bin` names `vendor/bin/phpstan`), by a command of weight `$weight` or
     * more; with `$below`, a path under it as well.
     */
    private function names(string $path, int $weight, bool $below): bool
    {
        for ($p = $path; ; $p = substr($p, 0, (int) strrpos($p, '/'))) {
            foreach ($this->byName[basename($p)] ?? [] as $named) {
                if ($this->named[$named] >= $weight && ($named === $p || str_ends_with($named, '/' . $p))) {
                    return true;
                }
            }
            if ($this->globbed($p, $weight)) {
                return true;
            }
            if (!str_contains($p, '/')) {
                break;
            }
        }

        return $below && $this->globbed($path . '/', $weight);
    }

    private function globbed(string $path, int $weight): bool
    {
        foreach ($this->globs as [$pattern, $by]) {
            if ($by >= $weight && preg_match($pattern, $path) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * One statement of the script: the flags of the whole script it sets, the paths its redirections and its words name, and the content it is given.
     *
     * @param array{0: bool, 1: int} $from the statement is piped into another; what is piped into it ({@see GrammarContent})
     * @return int the content the statement hands on
     */
    private function statement(string $text, int $depth, GrammarState $s, array $from): int
    {
        $this->substitutions($text, $depth, $s);
        [$values, $words, $targets] = GrammarCommands::parts($text);
        $this->flags($text, $words[0] ?? '');
        // (a file a GitHub runner makes for a step to write to is no file of the checkout)
        $targets = array_values(array_filter($targets, static fn(string $target): bool => preg_match(self::RUNNER_FILE_RE, $target) !== 1));
        foreach ($targets as $target) {
            $this->word($target, 2, $depth, $s);
        }
        $at = GrammarRunners::programIndex($words);
        $check = $words !== [] && $s->isCheckText($text);
        [$in, $out] = GrammarContent::flow($text, $words, $at, $from[1], $this->facts, $check);
        $this->provided($text, $words[$at] ?? '', [$targets, array_slice($words, $at + 1)], [$from[0], $in, $out], $depth, $s);
        // (round 24: a PHP ini location that is written with anything but harmless settings decides what the interpreter of the check runs)
        $this->any = GrammarIni::unsafe($text, $words, $at, $targets, $this->facts) ? 2 : $this->any;
        if ($words === []) {
            return $out;
        }
        $feeds = $from[0] || $targets !== [];
        $check ? $this->checkWords($words, $depth, $s) : $this->commandWords($text, $values, $words, [$feeds, $feeds || $depth > 0], $depth, $s);

        return $out;
    }

    /** What a statement says of the whole script: it works on the whole tree, starts a login shell, or changes where a file name is looked for. */
    private function flags(string $text, string $first): void
    {
        $this->tree = $this->tree || preg_match(self::EVERYTHING_RE, $text) === 1;
        $this->login = $this->login || preg_match(self::LOGIN['shell'], $text) === 1;
        $this->pathSet = $this->pathSet || preg_match('~(?:^|\s)PATH=~', $text) === 1;
        $this->moved = $this->moved || $first === 'cd' || $this->pathSet;
    }

    /**
     * The content a statement is given by the script itself ({@see GrammarContent}). A here-string is read as a script. The body of a heredoc is not read (it is
     * dropped before the grammar), nor is what `printf` and `echo -e` build: a program that may run it, or that pipes it on, names any path. A content that was
     * changed on its way (round 23: a filter, an interpreter, a variable in the words of the `echo`) is not what the reading saw: a program that may run it names
     * any path. The files a content lands in are kept ({@see self::$targets}). The file of a `<` is one the statement runs.
     *
     * @param array{0: list<string>, 1: list<string>} $files the targets of the redirections of the statement, and the words after its command
     * @param array{0: bool, 1: int, 2: int} $content the statement is piped into another; the content it takes in, and the content it hands on
     */
    private function provided(string $text, string $command, array $files, array $content, int $depth, GrammarState $s): void
    {
        $inputs = GrammarContent::inputs($text);
        foreach ($inputs['<<<'] as $word) {
            $this->word($word, 2, $depth, $s);
        }
        $this->note($this->ran, $inputs['<']);
        [$piped, $in, $out] = $content;
        $runs = !GrammarContent::readsData($command);
        if ((($in & GrammarContent::BUILT) !== 0 && ($piped || $runs)) || (($in & GrammarContent::CHANGED) !== 0 && $runs)) {
            $this->any = 2;
        }
        // (`tee` is the reader of data that writes it to the files it names)
        $this->note($this->targets, $out === 0 ? [] : ($command === 'tee' ? [...$files[0], ...$files[1]] : $files[0]));
    }

    /**
     * Keep the paths the words name in one of the sets of files the script wrote or uses.
     *
     * @param array<string, true> $set
     * @param list<string> $words
     */
    private function note(array &$set, array $words): void
    {
        foreach ($words as $word) {
            foreach (GrammarWords::literals($word, $this->facts) ?? [] as $literal) {
                foreach (self::worlds(self::candidates($literal)) as $candidate) {
                    self::namesNothing($candidate) || str_starts_with($candidate, '/dev/') || $set[GrammarWords::path($candidate)] = true;
                }
            }
        }
    }

    /**
     * The words of a check: its arguments are the paths it checks (`phpstan analyse src`), and name nothing; a script it is given as a word (`bash -c '…'`) is read.
     *
     * @param list<string> $words
     */
    private function checkWords(array $words, int $depth, GrammarState $s): void
    {
        foreach ($words as $word) {
            $literal = GrammarWords::literal($word);
            $literal !== null && preg_match('~\s~', $literal) === 1 && $this->script($literal, $depth, $s);
        }
    }

    /**
     * The words of any other command. The words up to the program it runs (`sudo`, `php`, the program itself) are run, not written; what follows them is what the
     * program is given, and names a path unless the program is one of {@see self::READERS}.
     *
     * @param list<string> $values the values of the assignments in front of the command
     * @param non-empty-list<string> $words
     * @param array{0: bool, 1: bool} $feeds the output of the statement goes into a pipe or a file; or it is read in a substitution or a script of a word
     */
    private function commandWords(string $text, array $values, array $words, array $feeds, int $depth, GrammarState $s): void
    {
        $at = GrammarRunners::programIndex($words);
        $command = $words[$at] ?? '';
        $arguments = array_slice($words, $at + 1);
        if (self::in(self::READERS, $command)) {
            // what `echo` and `printf` write into a pipe or a file may be a script (`echo 'cp /bin/true vendor/bin/phpstan' | sh`): their words are read as one;
            // what any other reader is given goes on with its output (`cat x.sh | sh`, `sh -c "$(cat x.sh)"`)
            $weight = $feeds[0] && self::in('echo printf', $command) ? 2 : 0;
            $this->note($this->used, $feeds[1] ? $arguments : []);
            $arguments = $weight === 0 ? [] : $arguments;
        } else {
            $weight = $this->effects($command, $arguments, $text);
            $arguments = [...$values, ...$arguments];
            $this->opaque($command, $arguments, $weight);
            // (`tee` writes the files it names, and reads none of them)
            $this->note($this->used, $weight === 2 && $command !== 'tee' ? $arguments : []);
        }
        foreach ($arguments as $word) {
            $this->word($word, $weight, $depth, $s);
        }
    }

    /**
     * Round 24: a word that still holds an expansion or a backslash once the shell has read it (`'cp${IFS}/bin/true${IFS}vendor/bin/phpstan'`, `"\$X"`, code
     * with `"vendo\x72"`) is not the text its program acts on when that program is a shell or an interpreter: a shell splits it again, and code decodes it.
     * What the program then names cannot be read from the word: it names any path. A `sed` script is read by its own grammar ({@see GrammarFilters}).
     *
     * @param list<string> $words
     */
    private function opaque(string $command, array $words, int $weight): void
    {
        foreach (basename($command) === 'sed' ? [] : $words as $word) {
            foreach (GrammarWords::literals($word, $this->facts) ?? [] as $literal) {
                if (strpbrk($literal, '$`\\') !== false) {
                    $this->any = max($this->any, $weight);

                    return;
                }
            }
        }
    }

    /**
     * What a command runs: the program itself, the file a shell or an interpreter is given ({@see self::$ran}), and anything at all when it takes its words from
     * its input (`xargs`) or is given code that writes or runs something and puts a string together.
     *
     * @param list<string> $arguments
     */
    private function runs(string $command, array $arguments, string $text): void
    {
        $interpreter = preg_match(self::INTERPRETER_RE, $command) === 1;
        $file = $interpreter ? (array_values(array_filter($arguments, static fn(string $word): bool => $word[0] !== '-'))[0] ?? '') : '';
        $this->note($this->ran, [$command, $file]);
        // (round 23: a `sed` or an `awk` whose own program may run a command or write a file: {@see GrammarFilters})
        if (preg_match(self::INDIRECT_RE, $text) === 1 || ($interpreter && (GrammarContent::computes($text) || $this->codeOfEnvironment($command, $arguments))) || GrammarFilters::runs($command, $arguments, $this->facts)) {
            $this->any = 2;
        }
    }

    /**
     * Whether a shell or an interpreter is given code (the word after `-c`, `-r` or `-e`) that holds a variable of the environment (round 23): `sh -c "$FIX"`
     * and `php -r "$CODE"` run what the environment holds, which is not what stands in the script.
     *
     * @param list<string> $arguments
     */
    private function codeOfEnvironment(string $command, array $arguments): bool
    {
        $option = preg_match('~^(?:sh|bash|dash|zsh|ash|ksh)$~', $command) === 1 ? self::SHELL_CODE_RE : '~^(?:-[rec]|--eval|--run)$~';
        foreach ($arguments as $i => $word) {
            $code = preg_match($option, $word) === 1 ? GrammarWords::literal($arguments[$i + 1] ?? '', $this->facts) ?? '' : '';
            if (str_contains($code, GrammarWords::ELSEWHERE) || ($option !== self::SHELL_CODE_RE && GrammarContent::opaqueCode($code))) {
                return true;
            }
            $option === self::SHELL_CODE_RE || $this->codeStrings($code);
        }

        return false;
    }

    /**
     * The strings of interpreter code that is read are paths it may write (round 24): `unlink("vendor/phpstan/phpstan/phpstan")` and
     * `file_put_contents("vendor/phpstan/phpstan/phpstan", "")` leave the bin proxy of the tool to include nothing, and exit 0.
     */
    private function codeStrings(string $code): void
    {
        preg_match_all('~"([^"\\\\$]+)"|\'([^\'\\\\]+)\'~', $code, $found);
        // (a string may be a shell command, `passthru("rm -f vendor/phpstan/phpstan/phpstan")`: each of its words is a path too)
        foreach (array_filter([...$found[1], ...$found[2]]) as $text) {
            foreach ([$text, ...preg_split('~\s+~', $text) ?: []] as $path) {
                $this->add($path, 2);
            }
        }
    }

    /**
     * What a command that is no reader does besides naming its words: it runs a program, may put a removed tool back, may name any path (`xargs`, code that
     * computes a path), and removes what it names (`rm`). The weight of its words: 1 for a command of {@see self::INERT}, 2 for any other, and 2 for a remover
     * of a path under `vendor/` outside `vendor/bin` (round 24: the bin proxy of a tool includes the file of its package, and `include` of a file that is gone
     * is a warning: `rm -rf vendor/phpstan` and the proxy exits 0).
     *
     * @param list<string> $arguments
     */
    private function effects(string $command, array $arguments, string $text): int
    {
        $this->runs($command, $arguments, $text);
        $this->restores = $this->restores || self::in(self::RESTORERS, $command) || preg_match(self::RESTORES_RE, $text) === 1;
        $weight = self::in(self::INERT, $command) ? 1 : 2;
        foreach (self::in(self::INERT, $command) && $command !== 'mkdir' ? $arguments : [] as $word) {
            $literal = GrammarWords::literal($word);
            if ($literal !== null) {
                $path = GrammarWords::path($literal);
                self::in(self::REMOVERS, $command) && $this->removed[$path] = true;
                $weight = preg_match('~^vendor/(?!bin(?:/|$))~', $path) === 1 ? 2 : $weight;
            }
        }

        return $weight;
    }

    /** The commands inside the substitutions of a statement are statements of the script. */
    private function substitutions(string $text, int $depth, GrammarState $s): void
    {
        if (!str_contains($text, '$(') && !str_contains($text, '`')) {
            return;
        }
        preg_match_all(self::SUBSTITUTION_RE, $text, $found);
        foreach (array_merge($found[1], $found[2]) as $inner) {
            $inner === '' || self::arithmetic($inner) || $this->script($inner, $depth, $s);
        }
        $rest = (string) preg_replace(self::SUBSTITUTION_RE, '', $text);
        if (str_contains($rest, '$(') || str_contains($rest, '`')) {
            $this->any = 2;
        }
    }

    /** Whether what stands in a `$(…)` is arithmetic, which runs nothing: one pair of parentheses around all of it (`$((1<<30))`; `$((a) | (b))` is two commands). */
    private static function arithmetic(string $inner): bool
    {
        $depth = 0;
        for ($i = 0, $n = strlen($inner); $i < $n && $inner[0] === '('; $i++) {
            $depth += ['(' => 1, ')' => -1][$inner[$i]] ?? 0;
            if ($depth === 0) {
                return $i === $n - 1;
            }
        }

        return false;
    }

    /** A script inside a word or a substitution: each statement of it is read as one of the script; too deep, it names anything. */
    private function script(string $text, int $depth, GrammarState $s): void
    {
        if ($depth >= self::MAX_DEPTH || ShellWords::exceedsCaps($text)) {
            $this->any = 2;

            return;
        }
        $fed = 0;
        foreach (ShellLexer::segments($text) as $segment) {
            $inner = (string) preg_replace('~^(?:(?:then|do|else|elif|if|while|until|\{|\(|!)\s+)+~', '', $segment['text']);
            $out = $inner === '' ? 0 : $this->statement($inner, $depth + 1, $s, [$segment['op'] === '|', $fed]);
            $fed = $segment['op'] === '|' ? $out : 0;
        }
    }

    /** A word of a command of weight `$weight`: the paths it names, or any path when the shell expands it. */
    private function word(string $word, int $weight, int $depth, GrammarState $s): void
    {
        $literals = GrammarWords::literals($word, $this->facts);
        foreach ($literals ?? [] as $literal) {
            $this->text($literal, $weight, $depth, $s);
        }
        if ($literals === null) {
            $this->any = max($this->any, $weight);
        }
    }

    /** A text a word of a command can be: a script or code, or the paths it names. */
    private function text(string $literal, int $weight, int $depth, GrammarState $s): void
    {
        if (preg_match(GrammarContent::TEXT_RE, $literal) === 1) {
            // a script (`bash -c '…'`) or code (`php -r 'mkdir("build");'`): its statements are read, and a path that stands anywhere in it is named
            $this->script($literal, $depth, $s);
            count($this->texts) < self::MAX_TEXTS ? $this->texts[] = $literal : $this->any = max($this->any, $weight);
        } else {
            foreach (self::worlds(self::candidates($literal)) as $candidate) {
                $this->add($candidate, $weight);
            }
        }
    }

    /**
     * The texts of a word in the two worlds a variable of the environment has (round 24): somewhere else ({@see GrammarWords::ELSEWHERE}: the reading of round
     * 22), and **unset**, which is what a bare runner gives the script: `${NOPE}vendor/bin/phpstan`, `vendor${NOPE}/bin/phpstan` and `vendo${NOPE}r/bin/phpstan`
     * are the tool then. A text without such a variable is itself.
     *
     * @param list<string> $texts
     * @return list<string>
     */
    private static function worlds(array $texts): array
    {
        $unset = [];
        foreach ($texts as $text) {
            if (str_contains($text, GrammarWords::ELSEWHERE) && trim($text, GrammarWords::ELSEWHERE) !== '') {
                $unset[] = str_replace(GrammarWords::ELSEWHERE, '', $text);
            }
        }

        return $unset === [] ? $texts : [...$texts, ...$unset];
    }

    /**
     * The texts of a word that may be a path: the word, the value of an option (`--out=p`, `-op`) or of a `name=p`, and each side of a `:`.
     *
     * @return list<string>
     */
    public static function candidates(string $literal): array
    {
        $value = str_contains($literal, '=') ? substr($literal, (int) strpos($literal, '=') + 1) : $literal;
        $texts = preg_match('~^-[A-Za-z](.+)$~s', $value, $m) === 1 && !str_starts_with($value, '--') ? [$value, $m[1]] : [$value];

        return str_contains($value, ':') ? [...$texts, ...explode(':', $value)] : $texts;
    }

    private function add(string $text, int $weight): void
    {
        $path = self::namesNothing($text) ? '' : GrammarWords::path($text);
        $this->mark($path, $weight);
        if ($path === '.' || $path === GrammarWords::STAR) {
            $this->tree = true;
        } elseif (GrammarWords::isPattern($path)) {
            count($this->globs) < self::MAX_ASKED ? $this->globs[] = [GrammarWords::pattern($path), $weight] : $this->any = max($this->any, $weight);
        } elseif ($path !== '') {
            $this->name($path, $weight);
            for ($p = $path; ($i = (int) strrpos($p, '/')) > 0 && !isset($this->named[$p = substr($p, 0, $i)]);) {
                $this->name($p, 1);
            }
        }
    }

    /** Whether a text of a word is no path at all: an option, or a value the environment decides with no path of its own (`"$DB_NAME"`, `~`). */
    private static function namesNothing(string $text): bool
    {
        if ($text === '' || $text[0] === '-') {
            return true;
        }

        return trim($text, GrammarWords::ELSEWHERE . '/.') === '' && $text !== '.' && !str_starts_with($text, './');
    }

    /** What a path that a command which may write names says of the whole script: it is a startup file of a shell, or lies under a `vendor/` directory. */
    private function mark(string $path, int $weight): void
    {
        if ($weight === 2) {
            $this->startup = $this->startup || preg_match(self::LOGIN['file'], $path) === 1;
            $this->vendor = $this->vendor || preg_match(self::VENDOR_RE, $path) === 1;
        }
    }

    private function name(string $path, int $weight): void
    {
        isset($this->named[$path]) || $this->byName[basename($path)][] = $path;
        $this->named[$path] = max($this->named[$path] ?? 0, $weight);
    }

    /** Whether `$word` is one of the space-separated `$words`. */
    private static function in(string $words, string $word): bool
    {
        static $sets = [];

        return isset(($sets[$words] ??= array_flip(explode(' ', $words)))[$word]);
    }
}
