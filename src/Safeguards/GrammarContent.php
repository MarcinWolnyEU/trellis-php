<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Where a content the script provides itself goes, for {@see GrammarPaths} (no upstream file; round 23). Round 22 read the words of an `echo` and a here-string
 * as a script wherever they went, and asked only the statement right in front of a pipe what it provides: `echo 'cp /bin/true vendor/bin/PHPSTAN' | tr A-Z a-z |
 * sh` was read as the words the `echo` was given, and the shell ran other words. The rule of this round: **a content is read only when it reaches the program
 * that runs it unchanged**, straight from an `echo` whose words are all written out, a here-string, or through `cat` without options and `tee`; any other
 * stage on the way (a filter, an interpreter, a second shell) makes it a content nothing is known about, and a program that may run such a content names any path.
 *
 * A content is a set of bits that flows down a pipeline, one stage after the other ({@see self::flow()}, and {@see self::fed()} for the pipelines of a script):
 *
 * - {@see self::READ}: the words of an `echo` or a here-string, unchanged (they are read as a script where they stand);
 * - {@see self::BUILT}: what `printf` or `echo -e` build, and the body of a heredoc (round 22: never read);
 * - {@see self::CHANGED}: a content of the script that is not what stands in it: the words of an `echo` that are not all written out (`echo "$FIX"`), or that
 *   are code which writes or runs something and puts a string together; what any other program prints that is given a text of several words or a word the
 *   script expands (`php -r 'echo "cp …";'`, `sh -c '…'`, `date '+cp …'`, `awk 'BEGIN{print …}'`: the output is made from the words of the script; a
 *   reader of data prints what it reads, whatever its words are); and a
 *   {@see self::READ} content that went through a stage that is no pass-through (`tr`, `sed`, `base64 -d`, `rev`, `sort`, `cut`, `sh`).
 *
 * What a command prints from the files and the network it reads (`cat install.sh | sh`, `curl -sS https://getcomposer.org/installer | php`) is the content of the
 * repository or of the world, which the inspection never reads as code: it is no content of the script, and no bit.
 */
final class GrammarContent
{
    public const READ = 1;
    public const BUILT = 2;
    public const CHANGED = 4;
    /**
     * The programs that read their input as data and run none of it. `mysql`, `mysqladmin` and `psql` were here in round 22: their input is a script of their
     * own that can start a shell (`\!`, `system`), so they are programs that may run what they are given.
     */
    private const DATA_READERS = 'cat tee grep egrep fgrep head tail wc sort uniq tr cut base64';
    private const ECHO_RE = '~(?:^|[\s/])echo(?=\s|$)~';
    /** What `printf` builds from its words is not read. */
    private const BUILT_RE = '~(?:^|[\s/])printf(?=\s|$)~';
    /** A word that is a text of several words, or code: the same words {@see GrammarPaths} reads as a script. */
    public const TEXT_RE = '~[\s();,"\x27<>|&]~';
    /** Code that writes or runs something, and code that puts a string together: both in one statement, the path it writes is not in the text. */
    public const CODE = [
        'writes' => '~\b(?:copy|rename|file_put_contents|fopen|fwrite|touch|symlink|link|system|exec|shell_exec|passthru|popen|proc_open|eval|include|require|open|write)\b|`~',
        'computes' => '~["\x27]\s*[.+]|[.+]\s*["\x27]|\$\w|%s|\b(?:join|implode|sprintf|chr|base64_decode|str_replace|substr)\b~',
    ];
    /** Code that is nothing but calls of functions on strings and numbers that are written out (`copy('https://getcomposer.org/installer', 'composer-setup.php');`). */
    private const PLAIN_CALLS_RE = '~^(?:\s*[A-Za-z_][\w.]*\s*\(\s*(?:(?:\x27[^\x27\\\\$]*\x27|"[^"\\\\$]*"|\d+)\s*(?:,\s*)?)*\)\s*;?)*\s*$~';
    /** The most passes over the pipelines of a script; a script whose stages still change after them is taken for one that changes every content. */
    private const MAX_PASSES = 4;

    /** Whether the program reads its input as data and runs none of it. */
    public static function readsData(string $command): bool
    {
        static $set = null;

        return isset(($set ??= array_flip(explode(' ', self::DATA_READERS)))[$command]);
    }

    /** Whether a text is code that both writes or runs something and puts a string together. */
    public static function computes(string $text): bool
    {
        return preg_match(self::CODE['writes'], $text) === 1 && preg_match(self::CODE['computes'], $text) === 1;
    }

    /**
     * Whether code that writes or runs something says what it writes in so many words (round 24, by inversion: round 23 listed the functions that put a
     * string together, and `strrev`, `strtolower`, `lc` and every other one went by): it is read only when it is made of calls on literals alone.
     */
    public static function opaqueCode(string $code): bool
    {
        return preg_match(self::CODE['writes'], $code) === 1 && preg_match(self::PLAIN_CALLS_RE, $code) !== 1;
    }

    /**
     * What every statement of the script that stands behind a pipe is fed, by its text: the contents its feeders hand on, followed down each pipeline until
     * nothing changes (a text may stand in several pipelines, and a feeder may be read after the statement it feeds).
     *
     * @param callable(string): bool $isCheck whether a statement runs a check (it prints the report of its tool, and nothing of the script)
     * @return array<string, int>
     */
    public static function fed(GrammarFacts $facts, callable $isCheck): array
    {
        $stages = [];
        foreach ($facts->segments() as $text) {
            if ($facts->pipes($text) || $facts->feeders($text) !== []) {
                $words = GrammarCommands::parts($text)[1];
                $stages[$text] = [$words, GrammarRunners::programIndex($words), $isCheck($text)];
            }
        }
        $flows = [];
        for ($pass = 0, $moved = true; $moved && $pass < self::MAX_PASSES; $pass++) {
            $before = $flows;
            foreach ($stages as $text => [$words, $at, $check]) {
                $in = 0;
                foreach ($facts->feeders((string) $text) as $feeder) {
                    $in |= $flows[$feeder][1] ?? 0;
                }
                $flows[$text] = self::flow((string) $text, $words, $at, $in, $facts, $check);
            }
            $moved = $flows !== $before;
        }

        // (what a statement takes in holds what it is fed: {@see self::flow()} adds its own heredoc and here-string again, which changes nothing)
        return array_map(static fn(array $flow): int => $moved ? self::BUILT | self::CHANGED : $flow[0], $flows);
    }

    /**
     * The content a statement takes in and the content it hands on to the stage after it, or to the file it writes.
     *
     * @param list<string> $words the words of the statement
     * @param int $at the index of the program it runs after its runners ({@see GrammarRunners::programIndex()})
     * @param int $fed what is piped into it
     * @param bool $check the statement runs a check: what it prints is the report of the tool
     * @return array{0: int, 1: int}
     */
    public static function flow(string $text, array $words, int $at, int $fed, GrammarFacts $facts, bool $check = false): array
    {
        $in = $fed | self::given($text);
        $command = $words[$at] ?? '';
        $pass = $command === 'tee' || ($command === 'cat' && preg_grep('~^-.~', array_slice($words, $at + 1)) === []);
        // (a stage that is no pass-through hands on something else than it was given)
        $through = $pass || ($in & self::READ) === 0 ? $in : ($in & ~self::READ) | self::CHANGED;

        return [$in, $through | ($check ? 0 : self::emits($text, self::readsData($command) ? [] : array_slice($words, 1), $facts))];
    }

    /**
     * What a statement reads besides its words and its heredocs: the words of its here-strings (`<<<`), the files of its `<`.
     *
     * @return array{'<<<': list<string>, '<': list<string>}
     */
    public static function inputs(string $text): array
    {
        $found = ['<<<' => [], '<' => []];
        $open = null;
        foreach (str_contains($text, '<') ? ShellLexer::tokens($text) : [] as $token) {
            if ($open !== null) {
                $found[$open][] = $token['text'];
                $open = null;
            } elseif (preg_match('~^\d*(<<<|<)(?![&>(<])(.*)$~s', $token['text'], $m) === 1) {
                $m[2] === '' ? $open = $m[1] : $found[$m[1]][] = $m[2];
            }
        }

        return $found;
    }

    /** What a statement is given besides a pipe: a heredoc (not read), a here-string (read where its words are written out). */
    private static function given(string $text): int
    {
        if (!str_contains($text, '<<')) {
            return 0;
        }
        $bits = CiHeredocs::opensIn($text) ? self::BUILT : 0;
        if (str_contains($text, '<<<')) {
            $bits |= self::READ | (self::exact(self::inputs($text)['<<<']) ? 0 : self::CHANGED);
        }

        return $bits;
    }

    /**
     * What a statement prints of the script's own: the words of an `echo` (read, when all of them are written out and they are no code that computes what it
     * writes), what `printf` and `echo -e` build, and for any other program the words it was given when one of them is a text or is expanded by the script
     * (a reader of data is given none here: it prints what it reads, whatever its words are).
     *
     * @param list<string> $arguments
     */
    private static function emits(string $text, array $arguments, GrammarFacts $facts): int
    {
        if (preg_match(self::BUILT_RE, $text) === 1) {
            return self::BUILT;
        }
        if (preg_match(self::ECHO_RE, $text) === 1) {
            return self::echoed($arguments) ?? (self::READ | (self::exact($arguments) && !self::computes($text) ? 0 : self::CHANGED));
        }
        foreach ($arguments as $word) {
            $literals = GrammarWords::literals($word, $facts);
            if ($literals === null || preg_grep(self::TEXT_RE, $literals) !== []) {
                return self::CHANGED;
            }
        }

        return 0;
    }

    /**
     * {@see self::BUILT} when the words of an `echo` are not the bytes it prints (round 24), `null` when they are: an option other than one `-n` in front
     * (`-e`, `-ne`, `-n -e`, `"-e"`: bash, busybox and the `echo` of coreutils decode escapes then), and a backslash in a word (the `echo` of dash decodes
     * `\0162` without any option, and the shell that runs an `echo` inside a `sh -c '…'` is not the shell of the CI).
     *
     * @param list<string> $arguments the words of the statement after its first
     */
    private static function echoed(array $arguments): ?int
    {
        $texts = array_map(static fn(string $word): string => GrammarWords::literal($word) ?? '', $arguments);
        // (the `echo` may stand behind a runner: `sudo echo …`, `/bin/echo …`)
        $at = array_key_last(preg_grep('~(?:^|/)echo$~', $texts) ?: [-1 => '']);
        $second = $texts[$at + (($texts[$at + 1] ?? '') === '-n' ? 2 : 1)] ?? '';

        return str_starts_with($second, '-') || str_contains(implode(' ', $arguments), '\\') ? self::BUILT : null;
    }

    /**
     * Whether every word is written out, and is what the program that takes it for a script will read: no variable, no substitution, no glob, and (round 24)
     * no `$` or backtick left in it once the shell has removed the quotes (`'cp${IFS}/bin/true'` is one word here and three for the shell that runs it).
     *
     * @param list<string> $words
     */
    private static function exact(array $words): bool
    {
        foreach ($words as $word) {
            $literal = GrammarWords::literal($word);
            if ($literal === null || GrammarWords::isPattern($literal) || strpbrk($literal, '$`\\') !== false) {
                return false;
            }
        }

        return true;
    }
}
