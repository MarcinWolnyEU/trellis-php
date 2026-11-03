<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The `set` statements at the top of a script, for {@see CreditGrammar} (no upstream file; round 20). The options the grammar follows are `e u x v`
 * and `-o` of `pipefail errexit nounset xtrace verbose`, with either sign: `errexit` and `pipefail` change what a later check is credited for,
 * the others change nothing. Any other option (`-n`, `-f`, `-o posix`), or no option at all, puts the script outside the grammar.
 */
final class GrammarSets
{
    /** The letter of the options that matter: `e` for `errexit`, `p` for `pipefail`, none for the rest. */
    private const NAMES = ['pipefail' => 'p', 'errexit' => 'e', 'nounset' => '', 'xtrace' => '', 'verbose' => ''];

    /**
     * Whether the list is a lone `set` statement.
     *
     * @param array<string, mixed> $n
     */
    public static function isSet(array $n): bool
    {
        $text = $n['bg'] ? null : GrammarState::loneText($n);

        return $text !== null && preg_match('~^set(?:\s|$)~', $text) === 1;
    }

    /** Apply the options of `set` (the text after the word). */
    public static function apply(GrammarState $s, string $options): void
    {
        $words = array_column(ShellLexer::tokens($options), 'text');
        $words === [] && $s->fail('set');
        for ($i = 0; $i < count($words); $i++) {
            $i = self::option($s, $words, $i, $options);
        }
    }

    /** Whether `-o NAME` is an option the grammar follows; an older dash stops at `set -o pipefail` (the dash 0.5.12 of Debian and busybox ash 1.37 accept it), so a /bin/sh script that sets it is not one that runs everywhere. */
    private static function known(GrammarState $s, string $name): bool
    {
        return isset(self::NAMES[$name]) && !($s->posix && $name === 'pipefail');
    }

    /**
     * Apply the option at `$i` (and the name after `-o`); the index of the last word it read.
     *
     * @param list<string> $words
     */
    private static function option(GrammarState $s, array $words, int $i, string $text): int
    {
        if (preg_match('~^([-+])([euxv]*)(o?)$~', $words[$i], $m) !== 1 || strlen($words[$i]) < 2) {
            $s->fail('set:' . $text);

            return PHP_INT_MAX;
        }
        $letters = $m[2];
        if ($m[3] === 'o') {
            $name = $words[++$i] ?? '';
            self::known($s, $name) || $s->fail('set:' . $text);
            $letters .= self::NAMES[$name] ?? '';
        }
        str_contains($letters, 'e') && $s->errexit = $m[1] === '-';
        str_contains($letters, 'p') && $s->pipefail = $m[1] === '-';

        return $i;
    }
}
