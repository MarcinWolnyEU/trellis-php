<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * A PHP configuration the script writes for the interpreter of its own check (no upstream file; round 24). A tool of `vendor/bin` is PHP: a line
 * `auto_prepend_file=…` in an ini file the interpreter reads runs another file in front of it, and `printf 'auto_prepend_file=p.php\ninclude_path=/tmp\n'
 * | sudo tee /etc/php/8.3/cli/conf.d/99-ci.ini` in front of the check read `structurally-wired` (round 23 read the `-d` settings of a `php` runner, and the
 * file of `php -c`, and not a write to the directory the interpreter scans).
 *
 * {@see self::unsafe()} says whether a statement writes a PHP ini location (`php.ini`, an `.ini` under a `conf.d` directory, or one with `php` in its
 * path) without showing a content that is harmless: the words of an `echo` or a `printf`, written out, each line a setting of the list `php -d` is read
 * with ({@see GrammarRunners::PHP_INI}), an `extension=` or `zend_extension=` of a plain name, a comment or a section. So `echo 'memory_limit=-1' | sudo
 * tee …/conf.d/x.ini` and `echo "xdebug.mode=coverage" >> …/php.ini` keep their credit, and a `cp`, a `sed -i`, a heredoc or a setting outside the list
 * costs it: the script then names any path ({@see GrammarPaths}).
 */
final class GrammarIni
{
    /** An ini file of PHP, or (round 24) a `conf.d` directory with `php` in its path, which a copy, a move or a link puts a file into. */
    private const LOCATION_RE = '~(?:^|/)php[^/]*\.ini$|/conf\.d/[^/]+\.ini$|php[^\n]*\.ini$|php[^\n]*/conf\.d/?$~i';
    private const EXTENSION_RE = '~^(?:zend_)?extension=[\w.-]+$~';
    /** The programs that only read or list the files they are given (`ls /usr/local/etc/php/conf.d`, `cat php.ini`). */
    private const READERS = ['ls', 'cat', 'head', 'tail', 'grep', 'egrep', 'fgrep', 'wc', 'stat', 'file', 'diff', 'cmp', 'test', '['];

    /**
     * Whether a statement writes a PHP ini location with a content that is not shown to be harmless.
     *
     * @param list<string> $words the words of the statement
     * @param int $at the index of the program it runs after its runners
     * @param list<string> $targets the targets of its redirections
     */
    public static function unsafe(string $text, array $words, int $at, array $targets, GrammarFacts $facts): bool
    {
        $command = $words[$at] ?? '';
        $arguments = array_slice($words, $at + 1);
        $printer = in_array(basename($command), ['echo', 'printf'], true);
        if (self::location($targets, $facts)) {
            return !($printer && self::harmless($arguments));
        }
        if ($printer || $command === '' || in_array(basename($command), self::READERS, true) || !self::location($arguments, $facts)) {
            return false;
        }

        return $command !== 'tee' || !self::fedHarmless($text, $facts);
    }

    /**
     * Whether one of the words names a PHP ini location.
     *
     * @param list<string> $words
     */
    private static function location(array $words, GrammarFacts $facts): bool
    {
        foreach ($words as $word) {
            // (a word that is not read may name one: its command is then a writer of anything already; round 24: a path inside code, between quotes,
            // counts, `php -r 'file_put_contents("/usr/local/etc/php/conf.d/zz.ini", …);'`)
            foreach (GrammarWords::literals($word, $facts) ?? [] as $literal) {
                if (preg_grep(self::LOCATION_RE, [$literal, ...preg_split('~[\s"\'(),;]+~', $literal) ?: []]) !== []) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Whether everything that is piped into a `tee` is the harmless content of an `echo` or a `printf`. */
    private static function fedHarmless(string $text, GrammarFacts $facts): bool
    {
        $feeders = $facts->feeders($text);
        foreach ($feeders as $feeder) {
            $words = GrammarCommands::parts($feeder)[1];
            $at = GrammarRunners::programIndex($words);
            if (!in_array(basename($words[$at] ?? ''), ['echo', 'printf'], true) || !self::harmless(array_slice($words, $at + 1))) {
                return false;
            }
        }

        return $feeders !== [];
    }

    /**
     * Whether the words of an `echo` or a `printf` are written out and make lines that are harmless settings.
     *
     * @param list<string> $arguments
     */
    private static function harmless(array $arguments): bool
    {
        $texts = [];
        foreach ($arguments as $word) {
            $literal = GrammarWords::literal($word);
            if ($literal === null || str_contains($literal, '%')) {
                return false;
            }
            $texts[] = $literal;
        }
        // (an option of `echo` is no setting: `-e`, `-n`)
        $lines = preg_split('~\\\\[nr]|\R~', implode(' ', array_filter($texts, static fn(string $text): bool => preg_match('~^-[neE]+$~', $text) !== 1))) ?: [];
        foreach ($lines as $line) {
            $setting = (string) preg_replace('~\s*=\s*~', '=', trim($line), 1);
            if ($setting !== '' && preg_match('~^[;\[]~', $setting) !== 1 && preg_match(GrammarRunners::PHP_INI, $setting) !== 1 && preg_match(self::EXTENSION_RE, $setting) !== 1) {
                return false;
            }
        }

        return true;
    }
}
