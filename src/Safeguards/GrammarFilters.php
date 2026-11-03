<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The programs that are given a program of their own, or an option that names a command (no upstream file; round 23). {@see GrammarPaths} reads a word of
 * such a program as a text in which a path may stand, and that is all it reads: `awk 'BEGIN{system("cp /bin/true vendor/bin/php" "stan")}'` puts the path
 * together inside `awk`, and `sed 's/$/an/e'` runs what it has made of its input. {@see GrammarTools::NOT_RUNNERS} listed `sed`, `tar`, `zip`, `install`,
 * `apt-get` and `wget` as programs that never run one of their arguments, which holds only without the options below.
 *
 * - {@see self::runs()}: a `sed` whose script is not made of the plain commands alone (`s` with the flags `g`, `p`, `i`, `I` and a number, `y`, `d`, `p`,
 *   `q`, `=`, `n`, `N`, `D`, `P`, `h`, `H`, `g`, `G`, `x`, and `a`, `i`, `c` with their text; each with an address) may run a command (`e`, the flag `e`) or
 *   write a file (`w`, the flag `w`); an `awk` whose program has `system(`, `getline`, a `|` or a `>` may too. Such a statement names any path.
 * - {@see self::execOption()}: an option of `tar`, `zip`, `install`, `apt-get`, `apt` or `wget` that names a command to run.
 */
final class GrammarFilters
{
    private const AWK_RE = '~^(?:[gmn]?awk|busybox\s+awk)$~';
    /** What an `awk` program runs a command or writes a file with. */
    private const AWK_RUNS_RE = '~\bsystem\s*\(|\bgetline\b|\||>(?!=)~';
    /** An address of a `sed` command, with the `!` and the blanks after it. */
    private const SED_ADDRESS = '(?:(?:\d+|\$|/(?:[^/\\\\\n]|\\\\.)*/I?)(?:,(?:\+?\d+|\$|/(?:[^/\\\\\n]|\\\\.)*/I?))?)?\s*!?\s*';
    /** One plain `sed` command: it runs nothing and writes no file. */
    private const SED_COMMAND = '(?:[dpqDPnNhHgGx=]|[aic]\\\\?[^\n]*|[sy]([^\s\w\\\\\n])(?:(?!\1)[^\\\\\n]|\\\\.)*\1(?:(?!\1)[^\\\\\n]|\\\\.)*\1[gpiI0-9]*)';
    /** The options of a program that name a command for it to run. */
    private const EXEC_OPTIONS = [
        'tar' => '~^(?:--to-command|--checkpoint-action|--use-compress-program|--rsh-command|--info-script|--new-volume-script)(?:=|$)|^-[A-Za-z]*[IF]~',
        'zip' => '~^(?:-TT|--unzip-command)(?:=|$)~',
        'install' => '~^--strip-program(?:=|$)~',
        'apt-get' => '~^-o|Invoke~',
        'apt' => '~^-o|Invoke~',
        'wget' => '~^--use-askpass(?:=|$)~',
    ];
    /** The longest `sed` script read. */
    private const MAX_BYTES = 4096;

    /**
     * Whether a statement of `sed` or `awk` may run a command or write a file by a name that is no word of the script.
     *
     * @param list<string> $arguments the words after the program
     */
    public static function runs(string $command, array $arguments, GrammarFacts $facts): bool
    {
        $name = basename($command);
        if ($name !== 'sed' && preg_match(self::AWK_RE, $name) !== 1) {
            return false;
        }
        foreach (self::programs($arguments, $name === 'sed' ? '~^(?:-e|--expression)$~' : '~^(?:-e|--source)$~') as $word) {
            foreach (GrammarWords::literals($word, $facts) ?? [null] as $text) {
                if ($text === null || !($name === 'sed' ? self::plainSed($text) : preg_match(self::AWK_RUNS_RE, $text) !== 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the words of a statement hold an option that names a command for its program to run (`tar --to-command=…`, `tar -I prog`,
     * `apt-get -o DPkg::Pre-Invoke::=…`, `zip -TT …`, `install --strip-program=…`, `wget --use-askpass=…`).
     *
     * @param list<string> $words the program and its arguments
     */
    public static function execOption(array $words): bool
    {
        $options = self::EXEC_OPTIONS[$words[0] ?? ''] ?? null;

        return $options !== null && preg_grep($options, array_slice($words, 1)) !== [];
    }

    /**
     * The words of a `sed` or an `awk` statement that are its program: the ones an option of `$option` takes, else the first word that is no option (and
     * that no option before it takes: `-F :`, `-v x=1`, `-f file` and `-l lib` are followed by their value). `-i` takes no value here (GNU `sed` takes a
     * suffix only glued to it, `-i.bak`): in `sed -i .bak 's/a/b/' f` the word `.bak` is taken for the program, which is not plain, so the statement names
     * any path (the side that costs credit).
     *
     * @param list<string> $arguments
     * @return list<string>
     */
    private static function programs(array $arguments, string $option): array
    {
        $given = [];
        $plain = [];
        $file = false;
        for ($i = 0, $n = count($arguments); $i < $n; $i++) {
            $word = $arguments[$i];
            if (preg_match($option, $word) === 1) {
                $given[] = $arguments[++$i] ?? '';
            } elseif (str_starts_with($word, '--expression=')) {
                $given[] = substr($word, 13);
            } elseif (preg_match('~^-[Fvfl]$~', $word) === 1) {
                // (the option takes the next word; with `-f` the program is a file, and no word of the statement is one)
                $i++;
                $file = $file || $word === '-f';
            } elseif (!str_starts_with($word, '-')) {
                $plain[] = $word;
            }
        }

        return $given !== [] || $file ? $given : array_slice($plain, 0, 1);
    }

    /** Whether a `sed` script is made of plain commands alone, one after the other. */
    private static function plainSed(string $script): bool
    {
        if (strlen($script) > self::MAX_BYTES) {
            return false;
        }
        for ($i = 0, $n = strlen($script); $i < $n; $i += strlen($m[0])) {
            if (preg_match('~[\s;{}]+|' . self::SED_ADDRESS . self::SED_COMMAND . '~A', $script, $m, 0, $i) !== 1) {
                return false;
            }
        }

        return true;
    }
}
